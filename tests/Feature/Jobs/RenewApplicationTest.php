<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\PowerState;
use App\Exceptions\ProcessDidNotStart;
use App\Exceptions\SettingsTurnedDown;
use App\Jobs\RenewApplication;
use App\Models\Application;
use App\Services\Deployment\AppSettings;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function renewApp(array $attributes = []): Application
{
    return Application::factory()->create(['name' => 'shop', 'slug' => 'shop', 'type' => ApplicationType::Js, 'framework' => 'express', 'domain' => 'shop.test', 'power_state' => PowerState::Active, 'current_release' => '20261216-090000', 'env_variables' => "API_URL=https://new.test\n", 'settings_hash' => 'older', 'renewing_at' => now(), ...$attributes]);
}

function renewRun(Application $application, FakeSSHTransport $transport, bool $fallBack): ?Throwable
{
    Sleep::fake();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $job = new RenewApplication($application, $fallBack);

    try {
        app()->call([$job, 'handle']);

        return null;
    } catch (Throwable $e) {
        $job->failed($e);

        return $e;
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

function renewAt(FakeSSHTransport $transport, string $needle, int $which = 0): int
{
    return collect($transport->commands())->keys()->filter(fn(int $at): bool => str_contains($transport->commands()[$at], $needle))->values()->get($which, -1);
}

test('new settings are written, the app restarts, and nothing is left of the old ones', function () {
    $app = renewApp();
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active', "active\n")->respondTo('%{http_code}', '200');

    expect(renewRun($app, $transport, fallBack: true))->toBeNull()
        ->and(implode("\n", $transport->uploads()))->toContain('https://new.test')
        ->and(renewAt($transport, 'cp -p'))->toBeLessThan(renewAt($transport, 'systemctl restart'))
        ->and(renewAt($transport, 'systemctl restart', 1))->toBe(-1)
        ->and(renewAt($transport, 'rm -f'))->toBeGreaterThan(renewAt($transport, 'systemctl restart'))
        ->and($app->refresh()->renewing_at)->toBeNull()
        ->and($app->settings_error)->toBeNull()
        ->and($app->settings_at)->not->toBeNull()
        ->and($app->settings_hash)->toBe(app(AppSettings::class)->fingerprint($app))
        ->and(app(AppSettings::class)->state($app))->toBeNull();
});

test('an app that does not start with its new settings goes back to the older ones', function () {
    $app = renewApp();
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active', "failed\n")->respondTo('journalctl', 'Error: API_TOKEN is missing')->respondTo('%{http_code}', '200');

    expect(renewRun($app, $transport, fallBack: true))->toBeInstanceOf(SettingsTurnedDown::class)
        ->and(renewAt($transport, 'mv -f'))->toBeGreaterThan(renewAt($transport, 'systemctl restart'))
        ->and(renewAt($transport, 'systemctl restart', 1))->toBeGreaterThan(renewAt($transport, 'mv -f'))
        ->and($app->refresh()->settings_at)->toBeNull()
        ->and($app->renewing_at)->toBeNull()
        ->and(app(AppSettings::class)->state($app))->toMatchArray(['state' => 'failed'])
        ->and($app->settings_error)->toContain("didn't start")->toEndWith('It runs with its older settings again.')
        ->and(Activity::query()->where('description', 'application_not_renewed')->sole()->getProperty('kept'))->toBeTrue();
});

test('an app that answered and now fails goes back to its older settings, with what it logged', function () {
    $app = renewApp(['type' => ApplicationType::Php, 'framework' => 'laravel', 'php_version' => '8.5']);
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active', "active\n")
        ->respondToSequence('%{http_code}', [['200'], ['500'], ['500']])
        ->respondTo('.(ERROR|CRITICAL', '[2026-12-17 11:00:00] production.ERROR: SQLSTATE[08006] could not connect to server {"exception":"…"}');

    $failure = renewRun($app, $transport, fallBack: true);

    expect($failure)->toBeInstanceOf(SettingsTurnedDown::class)
        ->and(renewAt($transport, 'mv -f'))->toBeGreaterThan(0)
        ->and(renewAt($transport, 'config:cache', 1))->toBeGreaterThan(renewAt($transport, 'mv -f'))
        ->and($app->refresh()->settings_error)->toContain('error 500')->toContain('SQLSTATE[08006]');
});

test('an app that takes a while to start is given a minute', function () {
    $app = renewApp();
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active', "active\n")->respondToSequence('%{http_code}', [['200'], ['502'], ['502'], ['502'], ['502'], ['200']]);

    expect(renewRun($app, $transport, fallBack: true))->toBeNull()
        ->and(renewAt($transport, 'mv -f'))->toBe(-1);
});

test('an app that already failed before the change keeps the new settings', function () {
    $app = renewApp();
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active', "active\n")->respondTo('%{http_code}', '500');

    expect(renewRun($app, $transport, fallBack: true))->toBeNull()
        ->and(renewAt($transport, 'mv -f'))->toBe(-1)
        ->and($app->refresh()->settings_at)->not->toBeNull();
});

test('settings that stopped working never come back', function () {
    $app = renewApp();
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active', "failed\n");

    expect(renewRun($app, $transport, fallBack: false))->toBeInstanceOf(ProcessDidNotStart::class)
        ->and(renewAt($transport, 'cp -p'))->toBe(-1)
        ->and(renewAt($transport, 'mv -f'))->toBe(-1)
        ->and(Activity::query()->where('description', 'application_not_renewed')->sole()->getProperty('kept'))->toBeFalse()
        ->and($app->refresh()->settings_error)->toContain("didn't start")->not->toContain('older settings');
});

test('a stopped app gets its new settings and stays stopped', function () {
    $app = renewApp(['power_state' => PowerState::Stopped]);
    $transport = new FakeSSHTransport;

    expect(renewRun($app, $transport, fallBack: true))->toBeNull()
        ->and(implode("\n", $transport->uploads()))->toContain('https://new.test')
        ->and(renewAt($transport, 'systemctl restart'))->toBe(-1)
        ->and($app->refresh()->settings_at)->not->toBeNull();
});

test('an app runs with older settings until it restarts with the new ones, or gets the old ones back', function () {
    $settings = app(AppSettings::class);
    $app = renewApp(['renewing_at' => null, 'settings_hash' => null]);
    expect($settings->state($app))->toBeNull();

    $settings->change($app, "API_URL=https://newer.test\n");
    expect($settings->state($app->refresh()))->toBe(['state' => 'older', 'error' => null]);

    $app->forceFill(['renewing_at' => now()])->save();
    expect($settings->state($app))->toBe(['state' => 'restarting', 'error' => null]);

    $app->forceFill(['renewing_at' => now()->subHour()])->save();
    expect($settings->state($app)['state'])->toBe('older');

    $settings->change($app, "# back as it was\nAPI_URL=https://new.test\n");
    expect($settings->state($app->refresh()))->toBeNull();
});

test('an app that was never deployed, or has no processes, has nothing to restart', function (array $attributes) {
    $app = renewApp(['renewing_at' => null, ...$attributes]);
    Queue::fake();

    expect(app(AppSettings::class)->state($app))->toBeNull()
        ->and(app(AppSettings::class)->renew($app))->toBeFalse()
        ->and($app->refresh()->renewing_at)->toBeNull();

    Queue::assertNothingPushed();
})->with([
    'not deployed yet' => [['current_release' => null]],
    'a static site' => [['type' => ApplicationType::Static, 'framework' => null]],
]);

test('only a change to what a variable says counts as new settings', function (string $next, array $changed) {
    $app = renewApp(['env_variables' => "API_URL=https://shop.test\nDEBUG=0\n", 'settings_hash' => null]);

    expect(app(AppSettings::class)->change($app, $next))->toBe($changed)
        ->and($app->refresh()->env_variables)->toBe($next)
        ->and($app->settings_hash !== null)->toBe($changed !== []);
})->with([
    'a comment and another order' => ["# shop\nDEBUG=0\nAPI_URL=\"https://shop.test\"\n", []],
    'one value' => ["API_URL=https://shop.test\nDEBUG=1\n", ['DEBUG']],
    'one gone, one new' => ["API_URL=https://shop.test\nMODE=fast\n", ['MODE', 'DEBUG']],
]);
