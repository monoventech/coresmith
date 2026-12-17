<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Enums\PowerState;
use App\Jobs\DeployApplication;
use App\Jobs\InstallRuntimes;
use App\Models\Application;
use App\Models\Deployment;
use App\Services\Deployment\AppSettings;
use App\Services\Deployment\DeploymentCommands;
use App\Services\Runtime\RepositoryProbe;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSSHTransport;
use Tests\Support\ProbeOutput;

const DEPLOY_SETTINGS_RELEASE = '20261217120000';

const DEPLOY_SETTINGS_FILE = '/etc/coresmith/env/shop.env';

const DEPLOY_SETTINGS_OLD = "API_URL=https://old.test\n";

const DEPLOY_SETTINGS_NEW = "API_URL=https://new.test\n";

function deploySettingsApp(array $attributes = []): Application
{
    $app = Application::factory()->create(['slug' => 'shop', 'type' => ApplicationType::Php, 'framework' => null, 'php_version' => null, 'repository_url' => 'https://github.com/monoven/shop.git', 'run_migrations' => false, 'base_port' => 8000, 'power_state' => PowerState::Active, 'current_release' => '20261216090000', 'env_variables' => DEPLOY_SETTINGS_OLD, ...$attributes]);
    app(AppSettings::class)->change($app, DEPLOY_SETTINGS_NEW);

    return $app->fresh();
}

/**
 * @param  list<string>  $php
 */
function deploySettingsTransport(array $php = ['8.4.20']): FakeSSHTransport
{
    return (new FakeSSHTransport)
        ->respondTo('df /', "40\n")
        ->respondTo(RepositoryProbe::DIRECTORY_VARIABLE, ProbeOutput::for(['composer.json' => '{"require":{"php":"^8.4"}}', 'index.php' => '<?php'], []))
        ->respondTo("ls -1 '/opt/asdf-data/installs/php'", implode("\n", $php) . "\n");
}

function deploySettingsRun(Deployment $deployment, FakeSSHTransport $transport, ?string $owner = null): ?Throwable
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        (new DeployApplication($deployment, DEPLOY_SETTINGS_RELEASE, $owner))->handle(app(SSHConnectionManager::class), app(DeploymentCommands::class));

        return null;
    } catch (Throwable $e) {
        return $e;
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
});

test('an app runs with what its deploy wrote, and values saved meanwhile wait', function () {
    $app = deploySettingsApp();
    $deployment = Deployment::factory()->for($app)->create();
    $transport = deploySettingsTransport()->onCommand('composer install', fn() => app(AppSettings::class)->change($app->fresh(), "API_URL=https://newest.test\n"));

    expect(deploySettingsRun($deployment, $transport))->toBeNull()
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($transport->uploads()[DEPLOY_SETTINGS_FILE])->toContain('https://new.test')
        ->and($app->refresh()->running_env)->toBe(DEPLOY_SETTINGS_NEW)
        ->and(app(AppSettings::class)->state($app))->toBe(['state' => 'older', 'error' => null]);
});

test('a deploy that fails before it goes live leaves the app the settings it runs with', function () {
    $app = deploySettingsApp();
    $transport = deploySettingsTransport()->respondTo('composer install', 'Your requirements could not be resolved', 1);

    expect(deploySettingsRun(Deployment::factory()->for($app)->create(), $transport))->not->toBeNull()
        ->and($transport->uploads()[DEPLOY_SETTINGS_FILE])->toContain('https://old.test')
        ->and($app->refresh()->running_env)->toBe(DEPLOY_SETTINGS_OLD)
        ->and($app->env_variables)->toBe(DEPLOY_SETTINGS_NEW);
});

test('so does one that is killed', function () {
    $app = deploySettingsApp();
    $deployment = Deployment::factory()->for($app)->create(['status' => DeploymentStatus::Running, 'started_at' => now()->subMinutes(13), 'release' => DEPLOY_SETTINGS_RELEASE]);
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    (new DeployApplication($deployment, DEPLOY_SETTINGS_RELEASE))->failed(new TimeoutExceededException('timed out'));
    SSHConnectionManager::createTransportUsing(null);

    expect($transport->uploads()[DEPLOY_SETTINGS_FILE])->toContain('https://old.test');
});

test('a deploy that fails after it went live says what runs is not certain, unless the settings never changed', function (string $next, ?string $state) {
    $app = deploySettingsApp();
    app(AppSettings::class)->change($app, $next);
    $transport = deploySettingsTransport()->respondTo("systemctl is-active 'coresmith-app-shop", "failed\n");
    deploySettingsRun(Deployment::factory()->for($app)->create(), $transport);
    app(AppSettings::class)->change($app->fresh(), DEPLOY_SETTINGS_OLD);

    expect($transport->uploads()[DEPLOY_SETTINGS_FILE])->toContain($next === DEPLOY_SETTINGS_OLD ? 'old.test' : 'new.test')
        ->and($app->refresh()->running_env)->toBe(DEPLOY_SETTINGS_OLD)
        ->and(app(AppSettings::class)->state($app)['state'] ?? null)->toBe($state);
})->with([
    'they changed' => [DEPLOY_SETTINGS_NEW, 'unsure'],
    'they did not' => [DEPLOY_SETTINGS_OLD, null],
]);

test('an app with no older settings to go back to keeps what a failed deploy wrote', function (array $attributes) {
    $app = deploySettingsApp();
    $app->forceFill($attributes)->save();
    $transport = deploySettingsTransport()->respondTo('composer install', 'nope', 1);
    deploySettingsRun(Deployment::factory()->for($app)->create(), $transport);

    expect($transport->uploads()[DEPLOY_SETTINGS_FILE])->toContain('https://new.test');
})->with([
    'its first deploy' => [['current_release' => null, 'running_env' => null]],
    'nothing changed since' => [['running_env' => DEPLOY_SETTINGS_NEW]],
    'not known' => [['running_env' => null]],
]);

test('a deploy that waited for a runtime goes on with the newest settings, and knows it', function () {
    $app = deploySettingsApp();
    $deployment = Deployment::factory()->for($app)->create();
    deploySettingsRun($deployment, deploySettingsTransport(php: []));
    $owner = null;
    Queue::assertPushed(InstallRuntimes::class, function (InstallRuntimes $job) use (&$owner): bool {
        $owner = (fn(): string => $this->lockOwner)->call($job);

        return true;
    });
    $settings = app(AppSettings::class);
    $settings->give($app->fresh(), ['DB_PASSWORD' => 'rotated'], dead: true);
    $transport = deploySettingsTransport()->respondTo("test -d '/opt/asdf-data/installs/php/", "yes\n");

    expect(deploySettingsRun($deployment->fresh(), $transport, $owner))->toBeNull()
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded)
        ->and($transport->uploads()[DEPLOY_SETTINGS_FILE])->toContain('rotated')->toContain('https://new.test')
        ->and($app->refresh()->running_env)->toContain('rotated')
        ->and($app->dead_settings)->toBeNull()
        ->and($settings->state($app))->toBeNull();
});

test('a deploy waits for a restart with new settings, and only for that', function (bool $restarting, DeploymentStatus $status) {
    $app = deploySettingsApp();
    $deployment = Deployment::factory()->for($app)->create();
    $held = Cache::lock("deploy:{$app->id}", 600);
    $held->get();
    $restarting && Cache::put("renewing:{$app->id}", ['token' => 'x', 'owner' => $held->owner()], 600);
    Sleep::whenFakingSleep(fn() => $held->release());
    deploySettingsRun($deployment, deploySettingsTransport());

    expect($deployment->fresh()->status)->toBe($status);
})->with([
    'a restart' => [true, DeploymentStatus::Succeeded],
    'another deploy' => [false, DeploymentStatus::Cancelled],
]);
