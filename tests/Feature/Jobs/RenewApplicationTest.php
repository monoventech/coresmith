<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Exceptions\SettingsTurnedDown;
use App\Jobs\LinkServers;
use App\Jobs\RenewApplication;
use App\Jobs\StopApplication;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Services\Deployment\AppSettings;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const RENEW_OLD = "API_URL=https://old.test\n";

const RENEW_NEW = "API_URL=https://new.test\n";

function renewApp(array $attributes = []): Application
{
    return Application::factory()->create(['name' => 'shop', 'slug' => 'shop', 'type' => ApplicationType::Js, 'framework' => 'express', 'domain' => 'shop.test', 'power_state' => PowerState::Active, 'current_release' => '20261216-090000', 'running_env' => RENEW_OLD, 'env_variables' => RENEW_NEW, 'settings_at' => now()->subDay(), 'renewing_at' => now(), ...$attributes]);
}

function renewTransport(array $answers = ['200']): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo('systemctl is-active', "active\n")->respondTo('NRestarts', "0\n")->respondToSequence('%{http_code}', array_map(fn(string $answer): array => [$answer], $answers));
}

/**
 * @param  list<string>|null  $names
 */
function renewRun(Application $application, FakeSSHTransport $transport, ?array $names = null): ?Throwable
{
    Sleep::fake();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $job = new RenewApplication($application, $names);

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

/**
 * @return ArrayObject<int, string>
 */
function renewRestarts(FakeSSHTransport $transport): ArrayObject
{
    $restarts = new ArrayObject;
    $note = function () use ($transport, $restarts, &$note): void {
        $file = collect($transport->uploads())->first(fn(string $content): bool => str_contains($content, 'API_URL='));
        $restarts[] = preg_match('/API_URL="([^"]*)"/', (string) $file, $url) === 1 ? $url[1] : 'nothing';
        $transport->onCommand('systemctl restart', $note);
    };
    $transport->onCommand('systemctl restart', $note);

    return $restarts;
}

function renewRan(FakeSSHTransport $transport, string $needle): int
{
    return count(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, $needle)));
}

test('an app restarts once, with its new settings, and remembers them as the ones it runs with', function () {
    $app = renewApp();
    $transport = renewTransport();
    $restarts = renewRestarts($transport);

    expect(renewRun($app, $transport))->toBeNull()
        ->and($restarts->getArrayCopy())->toBe(['https://new.test'])
        ->and($app->refresh()->running_env)->toBe(RENEW_NEW)
        ->and($app->renewing_at)->toBeNull()
        ->and($app->settings_error)->toBeNull()
        ->and($app->settings_at->isToday())->toBeTrue()
        ->and(app(AppSettings::class)->state($app))->toBeNull()
        ->and(Activity::query()->where('description', 'application_renewed')->sole()->getProperty('started'))->toBeTrue();
});

test('an app that does not start goes back to the settings it ran with, and the reason is its own error', function () {
    $app = renewApp();
    $transport = renewTransport()->respondToSequence('systemctl is-active', [["failed\n"], ["active\n"]])->respondTo('journalctl', "Dec 17 11:00:00 forge systemd[1]: coresmith-app-shop-web.service: Failed with result 'exit-code'.")->respondTo('tail -n', "Started GET \"/\"\nError: API_TOKEN is missing\n    at boot (/app/index.js:4)\n");
    $restarts = renewRestarts($transport);

    expect(renewRun($app, $transport))->toBeInstanceOf(SettingsTurnedDown::class)
        ->and($restarts->getArrayCopy())->toBe(['https://new.test', 'https://old.test'])
        ->and($app->refresh()->running_env)->toBe(RENEW_OLD)
        ->and($app->env_variables)->toBe(RENEW_NEW)
        ->and(app(AppSettings::class)->state($app))->toBe(['state' => 'failed', 'error' => "The web process didn't start. It logged: Error: API_TOKEN is missing. It runs with its older settings again."])
        ->and(Activity::query()->where('description', 'application_not_renewed')->sole()->getProperty('kept'))->toBeTrue();
});

test('a link only the older settings used goes once the app runs without them', function (array $answers, int $links) {
    Queue::fake();
    $app = renewApp(['running_env' => "API_URL=https://old.test\nDATABASE_URL=postgresql://shop:sekret@10.206.0.9:5432/shop"]);
    $databases = Server::factory()->for($app->team)->active()->create(['link_address' => '10.206.0.9']);
    ManagedDatabase::factory()->for($databases)->for($app->team)->create(['type' => DatabaseType::Postgresql, 'port' => 5432]);
    ServerLink::query()->create(['database_server_id' => $databases->id, 'app_server_id' => $app->server_id, 'state' => ServerLink::LINKED]);

    renewRun($app, renewTransport($answers));

    Queue::assertPushed(LinkServers::class, $links);
})->with(['it starts' => [['200'], 1], 'it goes back' => [['200', '500', '500'], 0]]);

test('an app that starts with neither says so', function () {
    $app = renewApp();
    $transport = renewTransport()->respondTo('systemctl is-active', "failed\n");

    expect(renewRun($app, $transport)->getMessage())->toBe("The web process didn't start. Its log says why. It doesn't start with the older ones either.")
        ->and(Activity::query()->where('description', 'application_not_renewed')->sole()->getProperty('kept'))->toBeFalse();
});

test('going back uses what the app ran with, whatever a failed deploy left in the file', function () {
    $app = renewApp();
    $transport = renewTransport()->respondToSequence('systemctl is-active', [["failed\n"], ["active\n"]])->serveFile('/etc/coresmith/env', RENEW_NEW);
    $restarts = renewRestarts($transport);
    renewRun($app, $transport);

    expect($restarts->getArrayCopy())->toBe(['https://new.test', 'https://old.test'])
        ->and(renewRan($transport, 'cp -p'))->toBe(0);
});

test('an app that answered and now fails, or stops answering, goes back', function (array $answers, string $reason) {
    $app = renewApp(['type' => ApplicationType::Php, 'framework' => 'laravel', 'php_version' => '8.5']);
    $transport = renewTransport($answers)->respondTo('.(ERROR|CRITICAL', '[2026-12-17 11:00:00] production.ERROR: SQLSTATE[08006] could not connect to server {"exception":"…"}');
    $restarts = renewRestarts($transport);

    expect(renewRun($app, $transport)->getMessage())->toBe("{$reason} It runs with its older settings again.")
        ->and($restarts->getArrayCopy())->toBe(['https://new.test', 'https://old.test'])
        ->and(renewRan($transport, 'config:cache'))->toBe(2)
        ->and(renewRan($transport, 'route:cache'))->toBe(2);
})->with([
    'it fails' => [['200', '500'], 'It answered with error 500 after the restart. It logged: SQLSTATE[08006] could not connect to server.'],
    'it keeps starting' => [['200', '503'], 'It answered with error 503 after the restart. It logged: SQLSTATE[08006] could not connect to server.'],
    'it hangs' => [['200', '000'], 'It stopped answering after the restart.'],
]);

test('an app that takes a while to start is given a minute', function () {
    $app = renewApp();
    $transport = renewTransport(['200', '502', '502', '502', '502', '200']);
    $restarts = renewRestarts($transport);

    expect(renewRun($app, $transport))->toBeNull()->and($restarts)->toHaveCount(1);
});

test('a process that stops again seconds later counts, one that always restarts itself does not', function (array $restartCounts, int $restarts) {
    $app = renewApp(['processes' => [['name' => 'queue', 'command' => 'node worker.js']]]);
    $transport = renewTransport()->respondToSequence("NRestarts --value 'coresmith-app-shop-queue'", array_map(fn(int $count): array => ["{$count}\n"], $restartCounts))->respondTo('tail -n 20', "Error: connect ECONNREFUSED 10.0.0.9:6379\n");
    $seen = renewRestarts($transport);
    $failure = renewRun($app, $transport);

    expect(array_unique($seen->getArrayCopy()))->toHaveCount($restarts)
        ->and($failure?->getMessage())->toBe($restarts === 1 ? null : 'The queue process stopped again right after the restart. It logged: Error: connect ECONNREFUSED 10.0.0.9:6379. It runs with its older settings again.');
})->with([
    'it crashes after five seconds' => [[0, 0, 0, 1], 2],
    'it always did' => [[40, 0, 1, 2], 1],
]);

test('an app that already failed before the change keeps the new settings', function () {
    $app = renewApp();
    $transport = renewTransport(['500']);
    $restarts = renewRestarts($transport);

    expect(renewRun($app, $transport))->toBeNull()
        ->and($restarts->getArrayCopy())->toBe(['https://new.test'])
        ->and($app->refresh()->running_env)->toBe(RENEW_NEW);
});

test('a rotated password reaches the app alone, values saved for later keep waiting, and the old password never comes back', function (string $state, ?string $error) {
    $app = renewApp(['running_env' => null, 'env_variables' => "API_URL=https://old.test\nDB_PASSWORD=first\n", 'answered_at' => now(), 'failed_checks' => 0]);
    $settings = app(AppSettings::class);
    $settings->change($app, "API_URL=https://new.test\nDB_PASSWORD=first\n");
    $settings->give($app, ['DB_PASSWORD' => 'second'], dead: true);
    $transport = renewTransport()->respondTo('systemctl is-active', "{$state}\n");
    $written = [];
    $note = function () use ($transport, &$written, &$note): void {
        $written[] = collect($transport->uploads())->first(fn(string $content): bool => str_contains($content, 'DB_PASSWORD='));
        $transport->onCommand('systemctl restart', $note);
    };
    $transport->onCommand('systemctl restart', $note);
    $failure = renewRun($app, $transport, []);

    expect($written)->toHaveCount(1)
        ->and($written[0])->toContain('API_URL="https://old.test"')->toContain('DB_PASSWORD="second"')
        ->and($failure?->getMessage())->toBe($error)
        ->and($settings->state($app->refresh())['state'])->toBe($error === null ? 'older' : 'failed')
        ->and($settings->running($app))->toContain('second')->toContain('old.test');
})->with([
    'it starts' => ['active', null],
    'it does not' => ['failed', "The web process didn't start. Its log says why."],
]);

test('an app that answered before its password was rotated has to answer after it', function () {
    $app = renewApp(['running_env' => null, 'env_variables' => "DB_PASSWORD=first\nAPI_URL=x\n", 'answered_at' => now(), 'failed_checks' => 0]);
    app(AppSettings::class)->give($app, ['DB_PASSWORD' => 'second'], dead: true);

    expect(renewRun($app, renewTransport(['500']), [])->getMessage())->toBe('It answered with error 500 after the restart.')
        ->and(app(AppSettings::class)->state($app->refresh())['state'])->toBe('failed');
});

test('a password rotated during another restart is in the settings the app goes back to', function () {
    $app = renewApp(['running_env' => "DB_PASSWORD=first\nAPI_URL=https://old.test\n", 'env_variables' => "DB_PASSWORD=first\nAPI_URL=https://new.test\n"]);
    $transport = renewTransport(['200', '500']);
    $transport->onCommand('systemctl restart', fn() => app(AppSettings::class)->give($app->fresh(), ['DB_PASSWORD' => 'second'], dead: true));

    expect(renewRun($app, $transport))->toBeInstanceOf(SettingsTurnedDown::class)
        ->and(collect($transport->uploads())->first(fn(string $content): bool => str_contains($content, 'DB_PASSWORD=')))->toContain('DB_PASSWORD="second"')->toContain('https://old.test');
});

test('an app whose password was just rotated is restarted before anything asks it a question', function () {
    $app = renewApp(['running_env' => null, 'env_variables' => "DB_PASSWORD=first\nAPI_URL=x\n", 'answered_at' => now(), 'failed_checks' => 0]);
    app(AppSettings::class)->give($app, ['DB_PASSWORD' => 'second'], dead: true);
    $transport = renewTransport();
    $asked = null;
    $transport->onCommand('systemctl restart', function () use ($transport, &$asked): void {
        $asked = renewRan($transport, '%{http_code}');
    });
    renewRun($app, $transport, []);

    expect($asked)->toBe(0)->and(renewRan($transport, '%{http_code}'))->toBe(1);
});

test('a second change during a restart is not taken for done', function () {
    $app = renewApp(['running_env' => null, 'env_variables' => "DB_PASSWORD=first\nAPI_URL=x\n"]);
    $settings = app(AppSettings::class);
    $settings->give($app, ['DB_PASSWORD' => 'second'], dead: true);
    $transport = renewTransport()->onCommand('systemctl restart', fn() => $settings->give($app->fresh(), ['DB_PASSWORD' => 'third'], dead: true));
    renewRun($app, $transport, []);

    expect($app->refresh()->running_env)->toContain('second')
        ->and($app->dead_settings)->toBe(['DB_PASSWORD'])
        ->and($settings->outdated($app))->toBeTrue()
        ->and($settings->running($app))->toContain('third');
});

test('an app that already runs with the settings it should have is left alone', function () {
    $app = renewApp(['running_env' => "# same\n" . RENEW_NEW]);
    $transport = renewTransport();

    expect(renewRun($app, $transport))->toBeNull()
        ->and($transport->commands())->toBe([])
        ->and($app->refresh()->renewing_at)->toBeNull();
});

test('a restart that loses touch with the server leaves room for doubt, until one works', function () {
    $app = renewApp();
    $settings = app(AppSettings::class);
    $failure = renewRun($app, renewTransport()->dropConnectionOn('systemctl restart', 9));
    expect($failure->getMessage())->toContain("Coresmith couldn't give it the older ones back either.")
        ->and($settings->state($app->refresh())['state'])->toBe('failed');

    $settings->change($app, RENEW_OLD);
    expect($settings->state($app->refresh()))->toBe(['state' => 'unsure', 'error' => null]);

    $transport = renewTransport();
    $restarts = renewRestarts($transport);
    renewRun($app, $transport);
    expect($restarts->getArrayCopy())->toBe(['https://old.test'])->and($settings->state($app->refresh()))->toBeNull();
});

test('changing where jobs wait gives the app the worker that reads them, and going back gives it the old one', function (string $state, string $worker) {
    $app = renewApp(['type' => ApplicationType::Php, 'framework' => 'laravel', 'php_version' => '8.5', 'stack' => ['packages' => ['horizon' => true]], 'processes' => [['name' => 'queue', 'command' => 'php artisan horizon']], 'running_env' => "QUEUE_CONNECTION=redis\nAPI_URL=x\n", 'env_variables' => "QUEUE_CONNECTION=database\nAPI_URL=x\n"]);
    $transport = renewTransport()->respondToSequence('systemctl is-active', [["{$state}\n"], ["active\n"]]);
    renewRun($app, $transport);

    expect(collect($app->refresh()->processes)->firstWhere('name', 'queue')['command'])->toStartWith($worker)
        ->and(collect($transport->uploads())->first(fn(string $unit, string $path): bool => str_ends_with($path, 'coresmith-app-shop-queue.service')))->toContain($worker);
})->with([
    'it works' => ['active', 'php artisan queue:work'],
    'it does not start' => ['failed', 'php artisan horizon'],
]);

test('a stopped app gets its new settings and stays stopped', function () {
    $app = renewApp(['power_state' => PowerState::Stopped]);
    $transport = renewTransport();

    expect(renewRun($app, $transport))->toBeNull()
        ->and(implode("\n", $transport->uploads()))->toContain('https://new.test')
        ->and(renewRan($transport, 'systemctl restart'))->toBe(0)
        ->and($app->refresh()->running_env)->toBe(RENEW_NEW)
        ->and(Activity::query()->where('description', 'application_renewed')->sole()->getProperty('started'))->toBeFalse();
});

test('a sleeping app gets its new settings, stays asleep and is armed again', function () {
    $app = renewApp(['power_state' => PowerState::Sleeping, 'base_port' => 8000]);
    $transport = renewTransport();

    expect(renewRun($app, $transport))->toBeNull()
        ->and(implode("\n", $transport->uploads()))->toContain('https://new.test')
        ->and(renewRan($transport, "systemctl restart 'coresmith-app-"))->toBe(0)
        ->and(renewRan($transport, "systemctl stop 'coresmith-app-shop-web'"))->toBeGreaterThan(0)
        ->and(collect($transport->commands())->last(fn(string $command): bool => str_contains($command, 'coresmith-wake') || str_starts_with($command, 'systemctl stop ')))->toContain('coresmith-wake')
        ->and($app->refresh()->running_env)->toBe(RENEW_NEW)
        ->and($app->power_state)->toBe(PowerState::Sleeping);
});

test('an app that is stopped during its restart stays stopped', function (string $when) {
    $app = renewApp();
    $transport = renewTransport()->respondToSequence('systemctl is-active', [["inactive\n"]]);
    $transport->onCommand($when, fn() => Application::query()->whereKey($app->id)->update(['power_state' => PowerState::Stopped->value]));
    $restarts = renewRestarts($transport);

    expect(renewRun($app, $transport))->toBeNull()
        ->and($restarts->getArrayCopy())->not->toContain('https://old.test')
        ->and(str_contains(collect($transport->commands())->last(fn(string $command): bool => str_contains($command, 'systemctl')), 'systemctl stop'))->toBeTrue()
        ->and($app->refresh()->power_state)->toBe(PowerState::Stopped)
        ->and($app->settings_error)->toBeNull();
})->with(['systemctl enable', 'systemctl is-active']);

test('stopping an app is known while it is under way', function () {
    $app = renewApp();
    $seen = null;
    $transport = renewTransport()->onCommand('systemctl stop', function () use ($app, &$seen): void {
        $seen = StopApplication::underWay($app);
    });
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    app()->call([new StopApplication($app), 'handle']);
    SSHConnectionManager::createTransportUsing(null);

    expect($seen)->toBeTrue()->and(StopApplication::underWay($app))->toBeFalse();
});

test('a restart waits for a deploy without holding up the others, and one that is killed lets deploys go on', function () {
    $app = renewApp();
    $deploy = Cache::lock("deploy:{$app->id}", 600);
    $deploy->get();
    $job = (new RenewApplication($app))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased(RenewApplication::WAIT_SECONDS);
    expect(RenewApplication::underWay($app))->toBeFalse()->and(app(AppSettings::class)->state($app->refresh())['state'])->toBe('restarting');

    $job->failed(new MaxAttemptsExceededException);
    expect($deploy->isOwnedByCurrentProcess())->toBeTrue()
        ->and($app->refresh()->settings_error)->toBe('A deploy took so long that Coresmith stopped waiting for it.');
    $deploy->release();

    $killed = new RenewApplication($app);
    $held = null;
    $transport = renewTransport()->onCommand('systemctl restart', function () use ($app, $killed, &$held): void {
        $held = [RenewApplication::underWay($app), Cache::lock("deploy:{$app->id}", 5)->get()];
        unserialize(serialize($killed))->failed(new TimeoutExceededException('App\Jobs\RenewApplication has timed out.'));
        $held[] = RenewApplication::underWay($app);
    });
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    Sleep::fake();
    app()->call([$killed, 'handle']);
    SSHConnectionManager::createTransportUsing(null);

    expect($held)->toBe([true, false, false])
        ->and(Activity::query()->where('description', 'application_not_renewed')->orderByDesc('id')->first()->getProperty('error'))->toBe('The restart stopped before it finished.');
});

test('a secret in what the app printed never shows, not even its first part', function () {
    $secret = 'sk_live_' . str_repeat('a1B2c3D4', 5);
    $app = renewApp(['running_env' => "API_URL=x\nSTRIPE_SECRET={$secret}\n", 'env_variables' => "API_URL=y\n"]);
    $transport = renewTransport()->respondTo('systemctl is-active', "failed\n")->respondTo('tail -n', 'Error: ' . str_repeat('x', 220) . " {$secret}\n");
    renewRun($app, $transport);

    expect($app->refresh()->settings_error)->not->toContain('sk_live_')->toContain('REDACTED');
});

test('an app runs with older settings until it restarts with the new ones, or gets the old ones back', function () {
    $settings = app(AppSettings::class);
    $app = renewApp(['renewing_at' => null, 'running_env' => null, 'env_variables' => RENEW_OLD]);
    expect($settings->state($app))->toBeNull();

    $settings->change($app, RENEW_NEW);
    expect($settings->state($app->refresh()))->toBe(['state' => 'older', 'error' => null])
        ->and($app->running_env)->toBe(RENEW_OLD);

    $app->forceFill(['renewing_at' => now()])->save();
    expect($settings->state($app))->toBe(['state' => 'restarting', 'error' => null]);

    $app->forceFill(['renewing_at' => now()->subHour()])->save();
    expect($settings->state($app)['state'])->toBe('older');

    $settings->change($app, "# back as it was\n" . RENEW_OLD);
    expect($settings->state($app->refresh()))->toBeNull();
});

test('an app that was never deployed has nothing to restart, one without processes only gets its settings', function (array $attributes, bool $asked) {
    $app = renewApp(['renewing_at' => null, 'running_env' => null, ...$attributes]);
    Queue::fake();

    expect(app(AppSettings::class)->state($app))->toBeNull()
        ->and(app(AppSettings::class)->renew($app))->toBeFalse();
    $asked ? Queue::assertPushed(RenewApplication::class, 1) : Queue::assertNothingPushed();
})->with([
    'not deployed yet' => [['current_release' => null], false],
    'a static site' => [['type' => ApplicationType::Static, 'framework' => null], true],
]);

test('only a change to what a running app reads counts as new settings', function (string $next, array $changed, bool $older) {
    $app = renewApp(['running_env' => null, 'renewing_at' => null, 'env_variables' => "API_URL=https://shop.test\nDEBUG=0\n"]);

    expect(app(AppSettings::class)->change($app, $next))->toBe($changed)
        ->and($app->refresh()->env_variables)->toBe($next)
        ->and(app(AppSettings::class)->outdated($app))->toBe($older);
})->with([
    'a comment and another order' => ["# shop\nDEBUG=0\nAPI_URL=\"https://shop.test\"\n", [], false],
    'one value' => ["API_URL=https://shop.test\nDEBUG=1\n", ['DEBUG'], true],
    'one gone, one new' => ["API_URL=https://shop.test\nMODE=fast\n", ['MODE', 'DEBUG'], true],
    'one that is part of the build' => ["API_URL=https://shop.test\nDEBUG=0\nVITE_TITLE=Shop\n", ['VITE_TITLE'], false],
]);

test('an Encore worker that stops again after the restart is named as encore.service.json names it', function () {
    $app = renewApp(['processes' => [['name' => 'orderreconciler', 'command' => 'bin/orderreconciler', 'encore_worker' => 'order-reconciler']]]);
    $transport = renewTransport()->respondToSequence("NRestarts --value 'coresmith-app-shop-orderreconciler'", [["0\n"], ["0\n"], ["0\n"], ["1\n"]])->respondTo('tail -n 20', "panic: no broker\n");
    renewRestarts($transport);

    expect(renewRun($app, $transport)?->getMessage())->toStartWith('The order-reconciler worker stopped again right after the restart.');
});
