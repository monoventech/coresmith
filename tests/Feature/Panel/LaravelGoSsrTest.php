<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Jobs\DeployApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Deployment\DeploymentCommands;
use App\Services\Deployment\ManagedEnvironment;
use App\Services\Panel\SmartToggles;
use App\Services\Panel\SsrServer;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Services\Runtime\StackResolver;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeSSHTransport;
use Tests\Support\ProbeOutput;

function goSsrStack(bool $inertia = true, bool $ssr = true, string $manager = 'npm'): array
{
    return [
        'runtimes' => [],
        'framework' => null,
        'tooling' => ['manager' => $manager, 'locked' => true, 'build' => true, 'start' => false, 'manager_version' => null, 'manifest' => true, 'ssr' => $ssr],
        'gems' => [],
        'packages' => ['inertia' => $inertia],
    ];
}

function goSsrApp(array $attributes = []): Application
{
    $team = Team::factory()->create();
    $server = Server::factory()->for($team)->create(['name' => 'web-1', 'host_key_fingerprint' => null]);

    return Application::factory()->for($team)->for($server)->create([
        'name' => 'Ledger',
        'slug' => 'ledger',
        'system_user' => 'coresmith-app-ledger',
        'domain' => 'ledger.example.com',
        'type' => ApplicationType::Go,
        'framework' => 'laravel-go',
        'php_version' => null,
        'go_version' => '1.27.4',
        'node_version' => '24.11.1',
        'repository_url' => 'https://github.com/monoven/ledger.git',
        'run_migrations' => false,
        'base_port' => 8300,
        'stack' => goSsrStack(),
        ...$attributes,
    ]);
}

function goSsrRow(Application $application): ?array
{
    return collect(app(SmartToggles::class)->describe($application->fresh()))->firstWhere('key', SmartToggles::INERTIA_SSR);
}

function goSsrPut(Application $application, bool $on): TestResponse
{
    $user = User::factory()->create();
    $application->team->members()->attach($user, ['role' => TeamRole::Admin->value]);
    $show = route('servers.applications.show', [$application->server, $application]);

    return test()->actingAs($user->fresh())
        ->from($show)
        ->put(route('servers.applications.toggles.update', [$application->server, $application, SmartToggles::INERTIA_SSR]), ['on' => $on]);
}

function goSsrProcess(Application $application): ?string
{
    return collect((array) $application->fresh()->processes)->firstWhere('name', 'ssr')['command'] ?? null;
}

function goSsrDeploy(Deployment $deployment): FakeSSHTransport
{
    $probe = ProbeOutput::for([
        'go.mod' => "module app\n\ngo 1.27\n\nrequire go.laravel.com v0.1.1\n",
        'bootstrap/app.go' => "\t\tMiddleware: func(m *laravel.Middleware, cfg *config.Config) {\n\t\t\tm.Proxies = []string{\"127.0.0.1\"}\n\t\t},\n",
        'package.json' => '{"scripts":{"build":"vp build","build:ssr":"vp build && vp build --ssr"},"dependencies":{"@inertiajs/react":"^3.8.0"}}',
    ], ['package-lock.json']) . ProbeOutput::go(['main.go' => "package main\n\nfunc main() {\n\tbootstrap.App().Run()\n}\n"]) . "@@done\n";
    $transport = (new FakeSSHTransport)
        ->respondTo('df /', "40\n")
        ->respondTo(RepositoryProbe::DIRECTORY_VARIABLE, $probe)
        ->respondTo("ls -1 '/opt/asdf-data/installs/go'", "1.27.4\n")
        ->respondTo("ls -1 '/opt/asdf-data/installs/nodejs'", "24.11.1\n");

    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        (new DeployApplication($deployment, '20261203120000'))->handle(app(SSHConnectionManager::class), app(DeploymentCommands::class));
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    return $transport;
}

function goSsrFacts(bool $adapter = true, bool $script = true): RepositoryFacts
{
    $scripts = $script ? ['build' => 'vp build', 'build:ssr' => 'vp build && vp build --ssr'] : ['build' => 'vp build'];
    $dependencies = $adapter ? ['@inertiajs/react' => '^3.8.0', 'react' => '^19.3.0'] : ['react' => '^19.3.0'];

    return new RepositoryFacts([
        'go.mod' => "module app\n\ngo 1.27\n\nrequire go.laravel.com v0.1.1\n",
        'package.json' => (string) json_encode(['scripts' => $scripts, 'dependencies' => $dependencies]),
    ], lockfiles: ['package-lock.json'], complete: true);
}

test('laravel go offers inertia ssr when package.json has an inertia adapter and a build:ssr script', function () {
    expect(app(SmartToggles::class)->available(goSsrApp()))->toContain(SmartToggles::INERTIA_SSR);
});

test('a laravel go app without build:ssr or without an adapter is not offered inertia ssr', function (array $stack) {
    expect(app(SmartToggles::class)->available(goSsrApp(['stack' => $stack])))->not->toContain(SmartToggles::INERTIA_SSR);
})->with([
    'no build:ssr script' => [goSsrStack(ssr: false)],
    'no inertia adapter' => [goSsrStack(inertia: false)],
]);

test('another go framework is never offered inertia ssr', function () {
    expect(app(SmartToggles::class)->available(goSsrApp(['framework' => 'gin'])))->not->toContain(SmartToggles::INERTIA_SSR);
});

test('the resolver reports inertia for laravel go from package.json alone', function (bool $adapter, array $packages) {
    $stack = app(StackResolver::class)->resolve(goSsrApp(), goSsrFacts(adapter: $adapter), fn(): array => []);

    expect($stack->packages)->toBe($packages)
        ->and($stack->tooling?->ssr)->toBeTrue();
})->with([
    'an inertia adapter' => [true, ['inertia' => true]],
    'no adapter' => [false, ['inertia' => false]],
]);

test('the resolver never reports inertia for other go frameworks', function () {
    $stack = app(StackResolver::class)->resolve(goSsrApp(['framework' => 'gin']), goSsrFacts(), fn(): array => []);

    expect($stack->packages)->toBe([]);
});

test('the laravel go toggle says what it runs and never asks the app to read a port', function (array $attributes, string $description) {
    expect(goSsrRow(goSsrApp($attributes))['description'])->toBe($description);
})->with([
    'off' => [[], 'Detected from package.json · turning it on gives it a port from the next deploy'],
    'waiting for a deploy' => [['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700], 'Starts with the next deploy, which builds the SSR bundle · port 13700'],
    'live on its own port' => [['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'processes' => [['name' => 'ssr', 'command' => 'INERTIA_SSR_PORT=13700 node bootstrap/ssr/app.js']]], 'node bootstrap/ssr/app.js · port 13700 auto-allocated'],
]);

test("turning ssr on for laravel go flips the app's own INERTIA_SSR line, and off flips it back", function () {
    Queue::fake();
    Notification::fake();
    $application = goSsrApp(['env_variables' => "APP_ENV=production\nINERTIA_SSR=false\n"]);

    goSsrPut($application, true)->assertSessionHas('success', 'Saved. Inertia SSR starts with the next deploy.');

    expect($application->fresh()->env_variables)->toBe("APP_ENV=production\nINERTIA_SSR=true\n");

    goSsrPut($application, false);

    expect($application->fresh()->env_variables)->toBe("APP_ENV=production\nINERTIA_SSR=false\n");
});

test('a laravel go app with ssr on gets INERTIA_SSR and the url of its own ssr server', function () {
    $values = app(ManagedEnvironment::class)->values(goSsrApp(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700]));

    expect($values)->toMatchArray(['INERTIA_SSR' => 'true', 'INERTIA_SSR_URL' => 'http://127.0.0.1:13700', 'INERTIA_SSR_PORT' => '13700'])
        ->not->toHaveKey('INERTIA_SSR_ENABLED');
});

test('with ssr off a laravel go app gets INERTIA_SSR=false', function (array $attributes) {
    expect(app(ManagedEnvironment::class)->values(goSsrApp($attributes)))->toMatchArray(['INERTIA_SSR' => 'false'])
        ->not->toHaveKey('INERTIA_SSR_URL')
        ->not->toHaveKey('INERTIA_SSR_ENABLED');
})->with([
    'never turned on' => [[]],
    'off with its port kept' => [['toggles' => ['inertia_ssr' => false], 'ssr_port' => 13700]],
    'on without a build:ssr script' => [['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'stack' => goSsrStack(ssr: false)]],
]);

test('a laravel go ssr process runs the bundle on its port through the preload', function (string $manager, string $command) {
    $application = goSsrApp(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'stack' => goSsrStack(manager: $manager)]);

    app(SmartToggles::class)->syncDeployTimeProcesses($application);

    expect(goSsrProcess($application))->toBe($command);
})->with([
    'npm' => ['npm', 'INERTIA_SSR_PORT=13700 node --require /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js'],
    'bun' => ['bun', 'INERTIA_SSR_PORT=13700 bun --preload /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js'],
]);

test('a laravel go ssr server is checked on its port alone, since the app reads its address', function () {
    $application = goSsrApp(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'processes' => [['name' => 'ssr', 'command' => 'INERTIA_SSR_PORT=13700 node --require /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js']]]);
    $transport = (new FakeSSHTransport)->respondTo("systemctl is-active 'coresmith-app-ledger-ssr'", "active\n");

    $answered = app(SsrServer::class)->confirm((new SSHConnection($application->server, $transport))->connect(), $application, 'coresmith-app-ledger-ssr');

    expect($answered)->toBeTrue()
        ->and($transport->commands())->toContain("curl -fsS --max-time 2 --retry 3 --retry-delay 1 --retry-connrefused -o /dev/null 'http://127.0.0.1:13700/health'")
        ->and(collect($transport->commands())->filter(fn(string $command): bool => str_starts_with($command, 'runuser')))->toBeEmpty();
});

test('a laravel go ssr server that does not answer is stopped with advice that fits laravel go', function () {
    $application = goSsrApp(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'processes' => [['name' => 'ssr', 'command' => 'INERTIA_SSR_PORT=13700 node --require /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js']]]);
    $transport = (new FakeSSHTransport)
        ->respondTo("systemctl is-active 'coresmith-app-ledger-ssr'", "active\n")
        ->respondTo('curl -fsS', "curl: (7) Failed to connect\n", 7);

    $answered = app(SsrServer::class)->confirm((new SSHConnection($application->server, $transport))->connect(), $application, 'coresmith-app-ledger-ssr');

    expect($answered)->toBeFalse()
        ->and(goSsrRow($application)['failure'])->toBe("The SSR server didn't start on port 13700. Check that build:ssr writes bootstrap/ssr/app.js, then deploy again.");
});

test('a laravel go web unit with an ssr port never loads the ssr routes', function () {
    expect(app(SystemdUnitBuilder::class)->build(goSsrApp(['ssr_port' => 13700]), 'web', '/bin/true'))->not->toContain('ssr-routes');
});

test('a laravel go deploy with ssr builds the bundle, installs the preload and points the app at its own ssr server without routes', function () {
    Queue::fake();
    $application = goSsrApp(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700]);
    $application->server->forceFill(['os_name' => 'ubuntu'])->save();
    $deployment = Deployment::factory()->for($application)->create();

    $transport = goSsrDeploy($deployment);
    $environment = $transport->uploads()['/etc/coresmith/env/ledger.env'] ?? '';

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and(implode("\n", $transport->commands()))->toContain('run build:ssr')
        ->and($transport->uploads())->toHaveKey(SsrServer::PRELOAD)
        ->and($environment)->toContain("INERTIA_SSR=\"true\"\n")
        ->and($environment)->toContain("INERTIA_SSR_URL=\"http://127.0.0.1:13700\"\n")
        ->and(collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'coresmith_ssr')))->toBeEmpty()
        ->and((string) $deployment->fresh()->log)->not->toContain("couldn't point this app at its SSR server")
        ->and(goSsrProcess($application))->toBe('INERTIA_SSR_PORT=13700 node --require /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js');
});

test('a laravel go deploy without ssr leaves the preload alone', function () {
    Queue::fake();
    $application = goSsrApp();
    $application->server->forceFill(['os_name' => 'ubuntu'])->save();
    $deployment = Deployment::factory()->for($application)->create();

    $transport = goSsrDeploy($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($transport->uploads())->not->toHaveKey(SsrServer::PRELOAD);
});
