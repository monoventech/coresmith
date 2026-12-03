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
use App\Services\Panel\SsrRoutes;
use App\Services\Panel\SsrServer;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\Runtime\RepositoryProbe;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\StackResolver;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Stacks\RustTooling;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeSSHTransport;
use Tests\Support\ProbeOutput;

function rustSsrStack(bool $inertia = true, bool $ssr = true, string $manager = 'npm'): array
{
    return [
        'runtimes' => [],
        'framework' => null,
        'tooling' => ['manager' => $manager, 'locked' => true, 'build' => true, 'start' => false, 'manager_version' => null, 'manifest' => true, 'ssr' => $ssr],
        'gems' => [],
        'packages' => ['inertia' => $inertia],
        'language_tooling' => (new RustTooling(['ledger' => 'ledger'], 'ledger', true, [], null, false))->toArray(),
    ];
}

function rustSsrApp(array $attributes = []): Application
{
    $team = Team::factory()->create();
    $server = Server::factory()->for($team)->create(['name' => 'web-1', 'host_key_fingerprint' => null]);

    return Application::factory()->for($team)->for($server)->create([
        'name' => 'Ledger',
        'slug' => 'ledger',
        'system_user' => 'coresmith-app-ledger',
        'domain' => 'ledger.example.com',
        'type' => ApplicationType::Rust,
        'framework' => 'laravel-rust',
        'php_version' => null,
        'rust_version' => '1.100.1',
        'node_version' => '24.11.1',
        'repository_url' => 'https://github.com/monoven/ledger.git',
        'run_migrations' => false,
        'base_port' => 8300,
        'stack' => rustSsrStack(),
        ...$attributes,
    ]);
}

function rustSsrRow(Application $application): ?array
{
    return collect(app(SmartToggles::class)->describe($application->fresh()))->firstWhere('key', SmartToggles::INERTIA_SSR);
}

function rustSsrPut(Application $application, bool $on): TestResponse
{
    $user = User::factory()->create();
    $application->team->members()->attach($user, ['role' => TeamRole::Admin->value]);
    $show = route('servers.applications.show', [$application->server, $application]);

    return test()->actingAs($user->fresh())
        ->from($show)
        ->put(route('servers.applications.toggles.update', [$application->server, $application, SmartToggles::INERTIA_SSR]), ['on' => $on]);
}

function rustSsrProcess(Application $application): ?string
{
    return collect((array) $application->fresh()->processes)->firstWhere('name', 'ssr')['command'] ?? null;
}

function rustSsrDeploy(Deployment $deployment, bool $routes = true): FakeSSHTransport
{
    $probe = ProbeOutput::for([
        'Cargo.toml' => "[package]\nname = \"ledger\"\nedition = \"2024\"\n\n[dependencies]\nlaravel-rust = \"0.1\"\n",
        'Cargo.lock' => "version = 4\n",
        'src/app.rs' => "middleware.trust_proxies([\"127.0.0.1\"]);\n",
        'package.json' => '{"scripts":{"build":"vp build","build:ssr":"vp build && vp build --ssr"},"dependencies":{"@inertiajs/react":"^3.8.0"}}',
    ], ['package-lock.json']) . ProbeOutput::rust(['src/main.rs' => "fn main() {\n    app::configure().run();\n}\n"]) . "@@done\n";
    $transport = (new FakeSSHTransport)
        ->respondTo('df /', "40\n")
        ->respondTo(RepositoryProbe::DIRECTORY_VARIABLE, $probe)
        ->respondTo("ls -1 '/opt/asdf-data/installs/rust'", "1.100.1\n")
        ->respondTo("ls -1 '/opt/asdf-data/installs/nodejs'", "24.11.1\n");

    if (!$routes) {
        $transport->respondTo('coresmith_ssr', "nft: command failed\n", 1);
    }

    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        (new DeployApplication($deployment, '20261203120000'))->handle(app(SSHConnectionManager::class), app(DeploymentCommands::class));
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    return $transport;
}

function rustSsrFacts(bool $adapter = true, bool $script = true): RepositoryFacts
{
    $scripts = $script ? ['build' => 'vp build', 'build:ssr' => 'vp build && vp build --ssr'] : ['build' => 'vp build'];
    $dependencies = $adapter ? ['@inertiajs/react' => '^3.8.0', 'react' => '^19.3.0'] : ['react' => '^19.3.0'];

    return new RepositoryFacts([
        'Cargo.toml' => "[package]\nname = \"ledger\"\nversion = \"0.1.0\"\nedition = \"2024\"\n\n[dependencies]\nlaravel-rust = \"0.1\"\n",
        'package.json' => (string) json_encode(['scripts' => $scripts, 'dependencies' => $dependencies]),
    ], lockfiles: ['package-lock.json'], complete: true);
}

test('laravel rust offers inertia ssr when package.json has an inertia adapter and a build:ssr script', function () {
    expect(app(SmartToggles::class)->available(rustSsrApp()))->toContain(SmartToggles::INERTIA_SSR);
});

test('without build:ssr or without an adapter it is not offered', function (array $stack) {
    expect(app(SmartToggles::class)->available(rustSsrApp(['stack' => $stack])))->not->toContain(SmartToggles::INERTIA_SSR);
})->with([
    'no build:ssr script' => [rustSsrStack(ssr: false)],
    'no inertia adapter' => [rustSsrStack(inertia: false)],
]);

test('the resolver reports inertia for laravel rust from package.json alone', function (bool $adapter, array $packages) {
    $stack = app(StackResolver::class)->resolve(rustSsrApp(), rustSsrFacts(adapter: $adapter), fn(): array => []);

    expect($stack->packages)->toBe($packages)
        ->and($stack->tooling?->ssr)->toBeTrue();
})->with([
    'an inertia adapter' => [true, ['inertia' => true]],
    'no adapter' => [false, ['inertia' => false]],
]);

test('other rust frameworks never get inertia', function () {
    $stack = app(StackResolver::class)->resolve(rustSsrApp(['framework' => 'axum']), rustSsrFacts(), fn(): array => []);

    expect($stack->packages)->toBe([]);
});

test('the toggle says what it runs and never asks the app to read a port', function (array $attributes, string $description) {
    expect(rustSsrRow(rustSsrApp($attributes))['description'])->toBe($description);
})->with([
    'off' => [[], 'Detected from package.json · turning it on gives it a port from the next deploy'],
    'waiting for a deploy' => [['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700], 'Starts with the next deploy, which builds the SSR bundle · port 13700'],
    'live on its own port' => [['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'processes' => [['name' => 'ssr', 'command' => 'INERTIA_SSR_PORT=13700 node bootstrap/ssr/app.js']]], 'node bootstrap/ssr/app.js · port 13700 auto-allocated'],
    'live on the default port' => [['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13714, 'processes' => [['name' => 'ssr', 'command' => 'INERTIA_SSR_PORT=13714 node bootstrap/ssr/app.js']]], 'node bootstrap/ssr/app.js · port 13714 auto-allocated'],
]);

test("turning ssr on for laravel rust flips the app's own INERTIA_SSR line, and off flips it back", function () {
    Queue::fake();
    Notification::fake();
    $application = rustSsrApp(['env_variables' => "APP_ENV=production\nINERTIA_SSR=false\n"]);

    rustSsrPut($application, true)->assertSessionHas('success', 'Saved. Inertia SSR starts with the next deploy.');

    expect($application->fresh()->env_variables)->toBe("APP_ENV=production\nINERTIA_SSR=true\n");

    rustSsrPut($application, false);

    expect($application->fresh()->env_variables)->toBe("APP_ENV=production\nINERTIA_SSR=false\n");
});

test('a laravel rust app without its own INERTIA_SSR line keeps its variables as they are', function () {
    Queue::fake();
    Notification::fake();
    $application = rustSsrApp(['env_variables' => "APP_ENV=production\n"]);

    rustSsrPut($application, true);

    expect($application->fresh()->env_variables)->toBe("APP_ENV=production\n");
});

test('a laravel rust app with ssr on gets INERTIA_SSR, its url and its port', function () {
    $values = app(ManagedEnvironment::class)->values(rustSsrApp(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700]));

    expect($values)->toMatchArray(['INERTIA_SSR' => 'true', 'INERTIA_SSR_URL' => 'http://127.0.0.1:13700', 'INERTIA_SSR_PORT' => '13700'])
        ->not->toHaveKey('INERTIA_SSR_ENABLED');
});

test('with ssr off a laravel rust app gets INERTIA_SSR=false', function (array $attributes) {
    expect(app(ManagedEnvironment::class)->values(rustSsrApp($attributes)))->toMatchArray(['INERTIA_SSR' => 'false'])
        ->not->toHaveKey('INERTIA_SSR_URL')
        ->not->toHaveKey('INERTIA_SSR_ENABLED');
})->with([
    'never turned on' => [[]],
    'off with its port kept' => [['toggles' => ['inertia_ssr' => false], 'ssr_port' => 13700]],
    'on without a build:ssr script' => [['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'stack' => rustSsrStack(ssr: false)]],
]);

test('a laravel rust ssr process runs the bundle on its port through the preload', function (string $manager, string $command) {
    $application = rustSsrApp(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'stack' => rustSsrStack(manager: $manager)]);

    app(SmartToggles::class)->syncDeployTimeProcesses($application);

    expect(rustSsrProcess($application))->toBe($command);
})->with([
    'npm' => ['npm', 'INERTIA_SSR_PORT=13700 node --require /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js'],
    'pnpm' => ['pnpm', 'INERTIA_SSR_PORT=13700 node --require /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js'],
    'bun' => ['bun', 'INERTIA_SSR_PORT=13700 bun --preload /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js'],
]);

test('installing the preload puts it where the ssr process reads it, readable by every app', function () {
    $server = Server::factory()->create(['host_key_fingerprint' => null]);
    $transport = new FakeSSHTransport;

    app(SsrServer::class)->install((new SSHConnection($server, $transport))->connect());

    expect($transport->uploads())->toBe([SsrServer::PRELOAD => file_get_contents(resource_path('server/inertia-ssr-port.cjs'))])
        ->and($transport->commands())->toBe([
            "mkdir -p '/usr/local/lib/coresmith' && chmod 755 '/usr/local/lib/coresmith'",
            "chmod 644 '/usr/local/lib/coresmith/inertia-ssr-port.cjs'",
        ]);
});

test('the preload moves an Inertia server on 13714 to its own port on 127.0.0.1, and leaves the default port alone', function (string $port, string $listens) {
    $script = 'const http = require("node:http"); const real = http.Server.prototype.listen; http.Server.prototype.listen = function (...args) { console.log(JSON.stringify(args.filter((arg) => typeof arg !== "function"))); }; '
        . 'require(' . json_encode(resource_path('server/inertia-ssr-port.cjs')) . '); '
        . 'http.createServer().listen({ port: 13714, host: "0.0.0.0" }, () => {}); http.createServer().listen(13714, () => {});';

    $result = Process::env(['INERTIA_SSR_PORT' => $port])->run(['node', '-e', $script]);

    expect($result->successful())->toBeTrue()
        ->and($result->output())->toBe($listens);
})->with([
    'its own port' => ['13700', "[{\"port\":13700,\"host\":\"127.0.0.1\"}]\n[13700,\"127.0.0.1\"]\n"],
    'the default port' => ['13714', "[{\"port\":13714,\"host\":\"0.0.0.0\"}]\n[13714]\n"],
]);

test('a laravel rust ssr server is checked on its port and through the route its app uses', function () {
    $application = rustSsrApp(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'processes' => [['name' => 'ssr', 'command' => 'INERTIA_SSR_PORT=13700 node --require /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js']]]);
    $transport = (new FakeSSHTransport)->respondTo("systemctl is-active 'coresmith-app-ledger-ssr'", "active\n");

    $answered = app(SsrServer::class)->confirm((new SSHConnection($application->server, $transport))->connect(), $application, 'coresmith-app-ledger-ssr');

    expect($answered)->toBeTrue()
        ->and($transport->commands())->toContain("curl -fsS --max-time 2 --retry 3 --retry-delay 1 --retry-connrefused -o /dev/null 'http://127.0.0.1:13700/health'")
        ->and($transport->commands())->toContain("runuser -u 'coresmith-app-ledger' -- curl -fsS --max-time 2 --retry 3 --retry-delay 1 --retry-connrefused -o /dev/null 'http://127.0.0.1:13714/health'");
});

test('a laravel rust ssr server its app cannot reach is stopped with advice that fits laravel rust', function () {
    $application = rustSsrApp(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'processes' => [['name' => 'ssr', 'command' => 'INERTIA_SSR_PORT=13700 node --require /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js']]]);
    $transport = (new FakeSSHTransport)
        ->respondTo("systemctl is-active 'coresmith-app-ledger-ssr'", "active\n")
        ->respondTo("runuser -u 'coresmith-app-ledger'", "curl: (7) Failed to connect\n", 7);

    $answered = app(SsrServer::class)->confirm((new SSHConnection($application->server, $transport))->connect(), $application, 'coresmith-app-ledger-ssr');

    expect($answered)->toBeFalse()
        ->and(rustSsrRow($application)['failure'])->toBe("The SSR server didn't start on port 13700, or the app couldn't reach it there. Check that build:ssr writes bootstrap/ssr/app.js, then deploy again.");
});

test('a php ssr server is still checked on its port alone', function () {
    $application = rustSsrApp(['type' => ApplicationType::Php, 'framework' => 'laravel', 'toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700, 'processes' => [['name' => 'ssr', 'command' => 'INERTIA_SSR_PORT=13700 php artisan inertia:start-ssr --runtime=node']]]);
    $transport = (new FakeSSHTransport)->respondTo("systemctl is-active 'coresmith-app-ledger-ssr'", "active\n");

    app(SsrServer::class)->confirm((new SSHConnection($application->server, $transport))->connect(), $application, 'coresmith-app-ledger-ssr');

    expect(collect($transport->commands())->filter(fn(string $command): bool => str_starts_with($command, 'runuser')))->toBeEmpty();
});

test('a laravel rust web unit with an ssr port loads the routes before it starts', function () {
    $unit = app(SystemdUnitBuilder::class)->build(rustSsrApp(['ssr_port' => 13700]), 'web', '/bin/true');

    expect($unit)->toContain("ExecStartPre=-+/usr/sbin/nft -f /etc/coresmith/ssr-routes.nft\nExecStart=/bin/true\n");
});

test('other units do not load the routes', function (array $attributes, string $process) {
    expect(app(SystemdUnitBuilder::class)->build(rustSsrApp($attributes), $process, '/bin/true'))->not->toContain('ssr-routes');
})->with([
    'laravel rust without an ssr port' => [['ssr_port' => null], 'web'],
    'the ssr server itself' => [['ssr_port' => 13700], 'ssr'],
    'a php app with an ssr port' => [['type' => ApplicationType::Php, 'framework' => 'laravel', 'ssr_port' => 13700], 'web'],
]);

test('a laravel rust deploy with ssr builds the bundle, installs the preload and syncs the routes before the processes start', function () {
    Queue::fake();
    $application = rustSsrApp(['main_package' => 'ledger', 'toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700]);
    $application->server->forceFill(['os_name' => 'ubuntu'])->save();
    $deployment = Deployment::factory()->for($application)->create();

    $transport = rustSsrDeploy($deployment);
    $commands = $transport->commands();
    $routes = collect($commands)->search(fn(string $command): bool => str_contains($command, 'coresmith_ssr'));
    $started = collect($commands)->search(fn(string $command): bool => str_contains($command, "'coresmith-app-ledger-web'") && str_contains($command, 'systemctl'));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and(implode("\n", $commands))->toContain('run build:ssr')
        ->and($transport->uploads())->toHaveKey(SsrServer::PRELOAD)
        ->and($transport->uploads()['/etc/coresmith/env/ledger.env'] ?? '')->toContain("INERTIA_SSR=\"true\"\n")
        ->and($routes)->not->toBeFalse()
        ->and($commands[$routes])->toContain("'coresmith-app-ledger:13700'")
        ->and($started)->not->toBeFalse()
        ->and($routes)->toBeLessThan($started)
        ->and(rustSsrProcess($application))->toBe('INERTIA_SSR_PORT=13700 node --require /usr/local/lib/coresmith/inertia-ssr-port.cjs bootstrap/ssr/app.js');
});

test('a laravel rust deploy without ssr leaves the routes and the preload alone', function () {
    Queue::fake();
    $application = rustSsrApp(['main_package' => 'ledger']);
    $application->server->forceFill(['os_name' => 'ubuntu'])->save();
    $deployment = Deployment::factory()->for($application)->create();

    $transport = rustSsrDeploy($deployment);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and(collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'coresmith_ssr')))->toBeEmpty()
        ->and($transport->uploads())->not->toHaveKey(SsrServer::PRELOAD);
});

test("a laravel rust deploy whose routes can't be set still succeeds, and says its pages render in the browser", function () {
    Queue::fake();
    $application = rustSsrApp(['main_package' => 'ledger', 'toggles' => ['inertia_ssr' => true], 'ssr_port' => 13700]);
    $application->server->forceFill(['os_name' => 'ubuntu'])->save();
    $deployment = Deployment::factory()->for($application)->create();

    rustSsrDeploy($deployment, routes: false);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and((string) $deployment->fresh()->log)->toContain("ssr: couldn't point this app at its SSR server on port 13700, so its pages render in the browser until the next deploy");
});
