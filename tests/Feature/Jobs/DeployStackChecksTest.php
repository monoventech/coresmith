<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Enums\PowerState;
use App\Jobs\CheckDomainReach;
use App\Jobs\DeployApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Services\Deployment\DeploymentCommands;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Runtime\AsdfManager;
use App\Services\Runtime\RepositoryProbe;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSSHTransport;

beforeEach(fn() => Bus::fake([CheckDomainReach::class]));

function stackDeployApp(array $attributes = []): Application
{
    return Application::factory()->create([
        'slug' => 'my-app',
        'domain' => 'app.example.com',
        'type' => ApplicationType::Php,
        'framework' => 'laravel',
        'php_version' => '8.5.5',
        'repository_url' => 'https://github.com/monoven/example.git',
        'repository_branch' => 'main',
        'run_migrations' => true,
        'base_port' => 8000,
        'env_variables' => '',
        ...$attributes,
    ]);
}

function stackDeployProbe(string $fixture, string $extra = ''): string
{
    $output = Process::env([RepositoryProbe::DIRECTORY_VARIABLE => base_path('tests/Fixtures/repositories/' . $fixture)])->input(app(RepositoryProbe::class)->script())->run('bash -s')->output();

    return $extra . $output;
}

function stackDeployTransport(string $probe): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo('df /', "40\n")->respondTo(RepositoryProbe::DIRECTORY_VARIABLE, $probe);
}

function stackDeployRun(Deployment $deployment, FakeSSHTransport $transport): void
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        (new DeployApplication($deployment, '20261113120000'))->handle(app(SSHConnectionManager::class), new DeploymentCommands(new AsdfManager));
    } catch (Throwable) {
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

test('a deploy stops in seconds when the stack cannot run the repository, before installing anything', function () {
    $deployment = Deployment::factory()->for(stackDeployApp(['type' => ApplicationType::Js, 'framework' => 'sveltekit', 'js_runtime' => 'node', 'php_version' => null, 'node_version' => '24.21.0']))->create();
    $transport = stackDeployTransport(stackDeployProbe('sveltekit-auto'));

    stackDeployRun($deployment, $transport);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_reason)->toContain('svelte.config.js uses @sveltejs/adapter-auto')
        ->and($deployment->fresh()->failure_reason)->toContain('Install @sveltejs/adapter-node')
        ->and(implode("\n", $transport->commands()))->not->toContain('npm ci');
});

test('an app with a custom blueprint is not refused by the stack checks, since the blueprint does the build', function () {
    $probe = "@@file README.md aHVnbw==\n@@done\n";
    $deployment = Deployment::factory()->for(stackDeployApp(['type' => ApplicationType::Static, 'framework' => null, 'php_version' => null, 'web_directory' => '/public', 'custom_blueprint' => "hugo --minify -d public\n"]))->create();
    $transport = stackDeployTransport($probe);

    stackDeployRun($deployment, $transport);

    expect((string) $deployment->fresh()->failure_reason)->not->toContain('public/index.html')
        ->and(implode("\n", $transport->commands()))->toContain('blueprint');
});

test('an app whose probe did not finish deploys exactly as before', function () {
    $deployment = Deployment::factory()->for(stackDeployApp())->create();
    $transport = (new FakeSSHTransport)->respondTo('df /', "40\n");

    stackDeployRun($deployment, $transport);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and(implode("\n", $transport->commands()))->toContain('composer install')
        ->and((string) $deployment->application->fresh()->env_variables)->toBe('');
});

test('a JavaScript app that starts server.js is not refused for having no start script', function () {
    $probe = '@@file package.json ' . base64_encode('{"dependencies":{"express":"^5.1.0"}}') . "\n@@lock package-lock.json\n@@has server.js\n@@done\n";
    $deployment = Deployment::factory()->for(stackDeployApp(['type' => ApplicationType::Js, 'framework' => null, 'js_runtime' => 'node', 'php_version' => null, 'node_version' => '24.21.0']))->create();

    stackDeployRun($deployment, stackDeployTransport($probe));

    expect((string) $deployment->fresh()->failure_reason)->not->toContain('start script');
});

test('a missing APP_KEY is generated once, saved in the environment and kept', function () {
    $application = stackDeployApp();
    $first = Deployment::factory()->for($application)->create();

    stackDeployRun($first, stackDeployTransport(stackDeployProbe('laravel-13')));

    $key = app(EnvironmentFile::class)->parse((string) $application->fresh()->env_variables)['APP_KEY'] ?? null;

    expect($key)->toMatch('~^base64:[A-Za-z0-9+/]{43}=$~')
        ->and($first->fresh()->log)->toContain("APP_KEY wasn't set, so Coresmith generated one and saved it in the app's environment.");

    stackDeployRun(Deployment::factory()->for($application)->create(), stackDeployTransport(stackDeployProbe('laravel-13')));

    expect(app(EnvironmentFile::class)->parse((string) $application->fresh()->env_variables)['APP_KEY'] ?? null)->toBe($key);
});

test('an APP_KEY the committed .env sets is left alone', function () {
    $application = stackDeployApp();

    stackDeployRun(Deployment::factory()->for($application)->create(), stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n")));

    expect((string) $application->fresh()->env_variables)->toBe('');
});

test('a deploy puts the app\'s domain in place of an APP_URL visitors can\'t open, and says so once', function (string $line, string $logged) {
    $application = stackDeployApp(['env_variables' => "APP_NAME=Shop\n{$line}\nMAIL_FROM=shop@example.com\n"]);
    $first = Deployment::factory()->for($application)->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"));

    stackDeployRun($first, $transport);

    expect((string) $application->fresh()->env_variables)->toBe("APP_NAME=Shop\nAPP_URL=https://app.example.com\nMAIL_FROM=shop@example.com\n")
        ->and($first->fresh()->log)->toContain($logged)
        ->and($transport->uploads()['/etc/coresmith/env/my-app.env'] ?? '')->toContain('APP_URL="https://app.example.com"');

    $second = Deployment::factory()->for($application)->create();

    stackDeployRun($second, stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n")));

    expect($second->fresh()->log)->not->toContain('APP_URL was');
})->with([
    'localhost' => ['APP_URL=http://localhost', "APP_URL was http://localhost, which only works on a developer's computer, so Coresmith set it to https://app.example.com, the app's domain, and saved it in the app's environment."],
    'empty' => ['APP_URL=', "APP_URL was empty, so Coresmith set it to https://app.example.com, the app's domain, and saved it in the app's environment."],
    'a wildcard' => ['APP_URL=https://*.app.example.com', "APP_URL was https://*.app.example.com, a wildcard no browser can open, so Coresmith set it to https://app.example.com, the app's domain, and saved it in the app's environment."],
]);

test('an empty APP_KEY line is filled where it stands', function () {
    $application = stackDeployApp(['env_variables' => "APP_NAME=Shop\nAPP_KEY=\nMAIL_FROM=shop@example.com\n"]);

    stackDeployRun(Deployment::factory()->for($application)->create(), stackDeployTransport(stackDeployProbe('laravel-13')));

    $env = (string) $application->fresh()->env_variables;

    expect(substr_count($env, 'APP_KEY='))->toBe(1)
        ->and(app(EnvironmentFile::class)->parse($env))->toMatchArray(['APP_NAME' => 'Shop', 'MAIL_FROM' => 'shop@example.com'])
        ->and(app(EnvironmentFile::class)->parse($env)['APP_KEY'])->toStartWith('base64:');
});

test('the app\'s answer once live is recorded and logged, with the newest error behind a 500', function () {
    $deployment = Deployment::factory()->for(stackDeployApp())->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"))
        ->respondTo('curl -sk', '500')
        ->respondTo('storage/logs', '[2026-11-13 12:00:01] production.ERROR: No application encryption key has been specified. {"exception":"[object] (Illuminate\\\\Encryption\\\\MissingAppKeyException(code: 0)"}');

    stackDeployRun($deployment, $transport);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->fresh()->live_status)->toBe(500)
        ->and($deployment->fresh()->live_detail)->toBe('No application encryption key has been specified.')
        ->and($deployment->fresh()->log)->toContain('check: https://app.example.com/ answered 500');
});

test('a 500 that never reached the app\'s own log is explained by the newest PHP fatal error it logged', function (array $attributes, string $probe) {
    $deployment = Deployment::factory()->for(stackDeployApp($attributes))->create();
    $transport = stackDeployTransport($probe)
        ->respondTo('curl -sk', '500')
        ->respondTo('storage/logs', '')
        ->respondTo("journalctl -t 'coresmith-app-my-app-php'", "PHP Fatal error:  Uncaught Error: Call to undefined function putenv() in /var/coresmith/apps/my-app/releases/20261113120000/public/index.php:12\n");

    stackDeployRun($deployment, $transport);

    expect($deployment->fresh()->live_status)->toBe(500)
        ->and($deployment->fresh()->live_detail)->toBe('Uncaught Error: Call to undefined function putenv() in /var/coresmith/apps/my-app/releases/20261113120000/public/index.php:12');
})->with([
    'laravel, before it boots' => [[], '@@file composer.json ' . base64_encode('{"require":{"laravel/framework":"^12.0"}}') . "\n@@has artisan\n@@has public/index.php\n@@envkey APP_KEY\n@@done\n"],
    'plain PHP' => [['framework' => null], '@@file composer.json ' . base64_encode('{"require":{"slim/slim":"^4.12","php":"^8.2"}}') . "\n@@has public/index.php\n@@done\n"],
]);

test('an app Coresmith could not ask records nothing, and the deploy still succeeds', function () {
    $deployment = Deployment::factory()->for(stackDeployApp())->create();

    stackDeployRun($deployment, stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"))->respondTo('curl -sk', '000', 35));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->fresh()->live_status)->toBeNull();
});

test("a deploy of an app that is asleep or stopped asks it nothing, since its address shows Coresmith's own page", function (PowerState $state) {
    $deployment = Deployment::factory()->for(stackDeployApp(['power_state' => $state]))->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"))->respondTo('curl -sk', '503');

    stackDeployRun($deployment, $transport);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->fresh()->live_status)->toBeNull()
        ->and(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, 'curl -sk')))->toBeFalse();
})->with([PowerState::Sleeping, PowerState::Stopped]);

test('a deploy starts and routes the app by the power state it has by then, when its owner starts or stops it during the build', function (PowerState $before, PowerState $during, bool $started, string $page) {
    $application = stackDeployApp(['power_state' => $before]);
    $deployment = Deployment::factory()->for($application)->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"))
        ->onCommand('composer install', fn() => Application::query()->whereKey($application->getKey())->update(['power_state' => $during->value]));

    stackDeployRun($deployment, $transport);

    $routes = collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'curl -fsS') && str_contains($command, 'app.example.com'));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and(str_contains((string) $deployment->fresh()->log, 'so the new release starts when the app does'))->toBe(!$started)
        ->and($routes)->not->toBeEmpty()
        ->and($routes->contains(fn(string $command): bool => str_contains($command, 'is starting') || str_contains($command, 'is unavailable')))->toBe($page !== 'app')
        ->and($page === 'app' || $routes->contains(fn(string $command): bool => str_contains($command, $page)))->toBeTrue();
})->with([
    'asleep, then started' => [PowerState::Sleeping, PowerState::Active, true, 'app'],
    'stopped, then started' => [PowerState::Stopped, PowerState::Active, true, 'app'],
    'running, then stopped' => [PowerState::Active, PowerState::Stopped, false, 'is unavailable'],
]);

test('a maintenance page turned on during the build stays up once the deploy writes the route', function () {
    $application = stackDeployApp();
    $deployment = Deployment::factory()->for($application)->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"))
        ->onCommand('composer install', fn() => Application::query()->whereKey($application->getKey())->update(['toggles' => json_encode(['maintenance_mode' => true])]));

    stackDeployRun($deployment, $transport);

    $routes = collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'curl -fsS') && str_contains($command, 'app.example.com'));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($routes)->not->toBeEmpty()
        ->and($routes->every(fn(string $command): bool => str_contains($command, 'is unavailable')))->toBeTrue();
});

test('a domain added during the build is routed by the deploy', function () {
    $application = stackDeployApp();
    $deployment = Deployment::factory()->for($application)->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"))
        ->onCommand('composer install', fn() => Application::query()->whereKey($application->getKey())->update(['additional_domains' => json_encode(['www.example.com'])]));

    stackDeployRun($deployment, $transport);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->fresh()->log)->toContain('caddy: route for app.example.com, www.example.com is in place');
});

test('an app removed during its build is not started or routed again, and its deploy ends as cancelled', function () {
    $application = stackDeployApp();
    $deployment = Deployment::factory()->for($application)->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"))
        ->onCommand('composer install', fn() => Application::query()->whereKey($application->getKey())->update(['deleted_at' => now()]));

    stackDeployRun($deployment, $transport);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($deployment->fresh()->log)->toContain('The app was removed while it deployed.')
        ->and($deployment->fresh()->log)->not->toContain('caddy: route for')
        ->and(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, 'curl -fsS') && str_contains($command, 'app.example.com')))->toBeFalse();
});

test('a worker switched off during the build is not installed again by the deploy', function () {
    $application = stackDeployApp(['processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']]]);
    $deployment = Deployment::factory()->for($application)->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"))
        ->onCommand('composer install', fn() => Application::query()->whereKey($application->getKey())->update(['processes' => json_encode([])]));

    stackDeployRun($deployment, $transport);

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and(collect(array_keys($transport->uploads()))->contains(fn(string $path): bool => str_contains($path, 'coresmith-app-my-app-queue')))->toBeFalse()
        ->and($application->fresh()->processes)->toBe([]);
});

test('a Laravel app installs its dependencies with the starter kit setup deferred, and the log shows the plain command', function () {
    $deployment = Deployment::factory()->for(stackDeployApp())->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"));

    stackDeployRun($deployment, $transport);

    $install = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'composer install'));

    expect($install)->toContain("-E 'LARAVEL_INSTALLER_DEFER_HOOKS=1'")
        ->and($deployment->fresh()->log)->toContain('$ composer install --no-dev')
        ->and($deployment->fresh()->log)->not->toContain('LARAVEL_INSTALLER_DEFER_HOOKS');
});

test('a 500 that only the first request after starting gets is a cold start, so the second answer is the one recorded', function () {
    $deployment = Deployment::factory()->for(stackDeployApp())->create();
    $transport = stackDeployTransport(stackDeployProbe('laravel-13', "@@envkey APP_KEY\n"))->respondToSequence('curl -sk', [['500', 0], ['200', 0]]);

    stackDeployRun($deployment, $transport);

    expect($deployment->fresh()->live_status)->toBe(200)
        ->and($deployment->fresh()->log)->toContain('check: https://app.example.com/ answered 200');
});

test('a deploy whose packages come through yarn or pnpm puts their commands on PATH, since build tools call them by name', function () {
    $deployment = Deployment::factory()->for(stackDeployApp(['type' => ApplicationType::Ruby, 'framework' => 'rails', 'php_version' => null, 'ruby_version' => '3.4.10', 'node_version' => '24.21.0']))->create();
    $transport = stackDeployTransport(stackDeployProbe('rails-jsbundling'));

    stackDeployRun($deployment, $transport);

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("'/opt/asdf-data/installs/nodejs/24.21.0/bin/corepack' enable --install-directory '/opt/asdf-data/installs/nodejs/24.21.0/bin'")
        ->and(strpos($commands, 'corepack\' enable'))->toBeLessThan(strpos($commands, 'corepack yarn install'));
});

test('a deploy script of your own still gets yarn and pnpm on PATH before it runs', function () {
    $deployment = Deployment::factory()->for(stackDeployApp(['type' => ApplicationType::Ruby, 'framework' => 'rails', 'php_version' => null, 'ruby_version' => '3.4.10', 'node_version' => '24.21.0', 'custom_blueprint' => "bundle install\nbin/rails assets:precompile\n"]))->create();
    $transport = stackDeployTransport(stackDeployProbe('rails-jsbundling'));

    stackDeployRun($deployment, $transport);

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("'/opt/asdf-data/installs/nodejs/24.21.0/bin/corepack' enable --install-directory '/opt/asdf-data/installs/nodejs/24.21.0/bin'")
        ->and(strpos($commands, "corepack' enable"))->toBeLessThan(strpos($commands, "/bin/bash -s < '/etc/coresmith/blueprints/"));
});

test('a deploy with Node puts yarn and pnpm on PATH even when npm installs, since a Rails bundling gem picks its tool from the lockfiles', function () {
    $probe = '@@file Gemfile ' . base64_encode("source 'https://rubygems.org'\ngem 'rails'\ngem 'puma'\ngem 'jsbundling-rails'\n") . "\n@@file Gemfile.lock " . base64_encode("GEM\n  specs:\n    jsbundling-rails (1.3.1)\n    puma (6.6.0)\n    railties (8.0.3)\n\nPLATFORMS\n  ruby\n\nBUNDLED WITH\n   2.6.9\n") . "\n@@file .ruby-version " . base64_encode("3.4.10\n") . "\n@@file package.json " . base64_encode('{"scripts":{"build":"esbuild app/javascript/*.* --bundle"}}') . "\n@@lock package-lock.json\n@@lock yarn.lock\n@@has bin/rails\n@@has config.ru\n@@done\n";
    $deployment = Deployment::factory()->for(stackDeployApp(['type' => ApplicationType::Ruby, 'framework' => 'rails', 'php_version' => null, 'ruby_version' => '3.4.10', 'node_version' => '24.21.0']))->create();
    $transport = stackDeployTransport($probe);

    stackDeployRun($deployment, $transport);

    expect(implode("\n", $transport->commands()))->toContain("'/opt/asdf-data/installs/nodejs/24.21.0/bin/corepack' enable --install-directory '/opt/asdf-data/installs/nodejs/24.21.0/bin'");
});
