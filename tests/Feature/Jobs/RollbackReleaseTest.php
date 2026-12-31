<?php

declare(strict_types=1);

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Enums\PowerState;
use App\Events\FleetChanged;
use App\Exceptions\NoPreviousReleaseException;
use App\Exceptions\ProcessDidNotStart;
use App\Jobs\RefreshEncoreCallers;
use App\Jobs\RollbackApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Services\Deployment\AppSettings;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function rollbackApp(array $attributes = []): Application
{
    return Application::factory()->create(array_merge([
        'slug' => 'my-app',
        'system_user' => 'coresmith-app-abcd',
        'type' => ApplicationType::Php,
        'php_version' => '8.5.5',
        'current_release' => '20260913-120000',
    ], $attributes));
}

function rollbackTransport(): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo('ls -1dt', implode("\n", [
        '/var/coresmith/apps/my-app/releases/20260913-120000/',
        '/var/coresmith/apps/my-app/releases/20260912-090000/',
        '/var/coresmith/apps/my-app/releases/20260911-100000/',
        '',
    ]));
}

function rollbackRun(Application $application, FakeSSHTransport $transport, ?string $release = null): void
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        (new RollbackApplication($application, $release))->handle(app(SSHConnectionManager::class));
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

test('rolling back a sleeping app stops anything a visit started and arms it for the release it went back to', function () {
    $application = rollbackApp(['power_state' => PowerState::Sleeping]);
    $transport = rollbackTransport();

    rollbackRun($application, $transport, '20260911-100000');
    $commands = collect($transport->commands());
    $swapped = $commands->search(fn(string $command): bool => str_starts_with($command, 'mv -Tf '));
    $stopped = $commands->search(fn(string $command): bool => $command === "systemctl stop 'coresmith-app-my-app-fpm'");
    $armed = $commands->keys()->last(fn(int $at): bool => str_starts_with($commands[$at], 'bash -c ') && str_contains($commands[$at], 'coresmith-wake'));

    expect($application->fresh()->current_release)->toBe('20260911-100000')
        ->and($stopped)->toBeGreaterThan($swapped)
        ->and($armed)->toBeGreaterThan($stopped)
        ->and($commands->contains(fn(string $command): bool => str_contains($command, "restart 'coresmith-app-")))->toBeFalse()
        ->and($application->fresh()->power_state)->toBe(PowerState::Sleeping);
});

test('a named release that is still on disk becomes the live release', function () {
    $application = rollbackApp();
    $transport = rollbackTransport();

    rollbackRun($application, $transport, '20260911-100000');

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain('ln -sfn /var/coresmith/apps/my-app/releases/20260911-100000 /var/coresmith/apps/my-app/current.tmp')
        ->and($commands)->toContain('mv -Tf /var/coresmith/apps/my-app/current.tmp /var/coresmith/apps/my-app/current')
        ->and($commands)->toContain("systemctl reload-or-restart 'coresmith-app-my-app-fpm'")
        ->and($application->fresh()->current_release)->toBe('20260911-100000');
});

test('without a named release it rolls back to the newest succeeded release other than the current one', function () {
    $application = rollbackApp();
    Deployment::factory()->for($application)->create(['release' => '20260912-090000', 'status' => DeploymentStatus::Succeeded]);
    $transport = rollbackTransport();

    rollbackRun($application, $transport);

    expect(implode("\n", $transport->commands()))->toContain('ln -sfn /var/coresmith/apps/my-app/releases/20260912-090000 /var/coresmith/apps/my-app/current.tmp')
        ->and($application->fresh()->current_release)->toBe('20260912-090000');
});

test('a default rollback skips a newer directory on the server that never became a succeeded release', function () {
    $application = rollbackApp();
    Deployment::factory()->for($application)->create(['release' => '20260912-090000', 'status' => DeploymentStatus::Succeeded]);
    Deployment::factory()->for($application)->create(['release' => '20260913-120000', 'status' => DeploymentStatus::Running]);
    $transport = (new FakeSSHTransport)->respondTo('ls -1dt', implode("\n", [
        '/var/coresmith/apps/my-app/releases/20260914-080000/',
        '/var/coresmith/apps/my-app/releases/20260913-120000/',
        '/var/coresmith/apps/my-app/releases/20260912-090000/',
        '/var/coresmith/apps/my-app/releases/20260911-100000/',
        '',
    ]));

    rollbackRun($application, $transport);

    expect(implode("\n", $transport->commands()))->toContain('ln -sfn /var/coresmith/apps/my-app/releases/20260912-090000 /var/coresmith/apps/my-app/current.tmp')
        ->and($application->fresh()->current_release)->toBe('20260912-090000');
});

test('a default rollback with no succeeded release to go back to is refused', function () {
    $application = rollbackApp();
    $transport = rollbackTransport();

    expect(fn() => rollbackRun($application, $transport))->toThrow(NoPreviousReleaseException::class);

    expect(implode("\n", $transport->commands()))->not->toContain('ln -sfn')
        ->and($application->fresh()->current_release)->toBe('20260913-120000');
});

test('a default rollback whose chosen release is no longer on the server fails with a clear message', function () {
    $application = rollbackApp();
    Deployment::factory()->for($application)->create(['release' => '20260910-070000', 'status' => DeploymentStatus::Succeeded]);
    $transport = rollbackTransport();

    expect(fn() => rollbackRun($application, $transport))->toThrow(NoPreviousReleaseException::class, 'Release 20260910-070000 is no longer on the server, so there is nothing to roll back to. Deploy again instead.');

    expect(implode("\n", $transport->commands()))->not->toContain('ln -sfn');
});

test('a rollback is logged with where it came from and where it went', function () {
    $application = rollbackApp(['current_release' => '20260913-120000']);

    rollbackRun($application, rollbackTransport(), '20260911-100000');

    $activity = Activity::query()->where('description', 'application_rolled_back')->sole();

    expect($activity->subject_id)->toBe($application->id)
        ->and($activity->properties->toArray())->toBeInAnyKeyOrder(['from' => '20260913-120000', 'to' => '20260911-100000', 'runtimes' => 'unchanged']);
});

test('a named release that is no longer on disk is refused and nothing is swapped', function () {
    $application = rollbackApp();
    $transport = rollbackTransport();

    expect(fn() => rollbackRun($application, $transport, '20260801-080000'))->toThrow(NoPreviousReleaseException::class);

    expect(implode("\n", $transport->commands()))->not->toContain('ln -sfn')
        ->and($application->fresh()->current_release)->toBe('20260913-120000')
        ->and(Activity::query()->where('description', 'application_rolled_back')->exists())->toBeFalse();
});

test('a release is matched by its full directory, not a prefix of it', function () {
    $application = rollbackApp();
    $transport = rollbackTransport();

    expect(fn() => rollbackRun($application, $transport, '20260911100000'))->toThrow(NoPreviousReleaseException::class);

    expect(implode("\n", $transport->commands()))->not->toContain('ln -sfn');
});

test('a release name that is not a release timestamp is refused before the job exists', function (string $release) {
    expect(fn() => new RollbackApplication(rollbackApp(), $release))->toThrow(InvalidArgumentException::class);
})->with([
    'a traversal' => '../../etc',
    'a partial stamp' => '2026',
    'an injection' => '20260913-120000; rm -rf /',
    'an underscore' => '20260913_120000',
    'empty' => '',
    'a trailing newline' => "20261019-120000\n",
]);

test('a release name carrying a trailing newline never reaches a shell command', function () {
    $application = rollbackApp();
    $transport = rollbackTransport();

    expect(fn() => rollbackRun($application, $transport, "20260911-100000\n"))->toThrow(InvalidArgumentException::class);

    expect($transport->commands())->toBe([]);
});

test('both release name formats are accepted', function (string $release) {
    expect(new RollbackApplication(rollbackApp(), $release))->toBeInstanceOf(RollbackApplication::class);
})->with(['20260913120000', '20260913-120000']);

test('the connection is released after a rollback, even a refused one', function () {
    $application = rollbackApp();
    Deployment::factory()->for($application)->create(['release' => '20260912-090000', 'status' => DeploymentStatus::Succeeded]);
    $transport = rollbackTransport();

    rollbackRun($application, $transport);

    expect($transport->connected())->toBeFalse();

    $refused = rollbackTransport();

    expect(fn() => rollbackRun(rollbackApp(['slug' => 'other-app', 'system_user' => 'coresmith-app-efgh']), $refused, '20260101-000000'))
        ->toThrow(NoPreviousReleaseException::class);

    expect($refused->connected())->toBeFalse();
});

test('a rollback that fails before it reaches the server still frees the deploy lock and says so', function () {
    Event::fake([FleetChanged::class]);
    $application = rollbackApp();
    $application->server->delete();

    expect(fn() => rollbackRun($application->fresh(), rollbackTransport()))->toThrow(TypeError::class);

    expect(Cache::lock('deploy:' . $application->getKey(), 10)->get())->toBeTrue();
    Event::assertDispatched(FleetChanged::class);
});

test('a restart failure after the swap still records the release that is now live', function () {
    $application = rollbackApp();
    $transport = rollbackTransport()
        ->respondTo('systemctl reload', 'Job for php-fpm failed', 1)
        ->respondTo("systemctl is-active 'coresmith-app-my-app-fpm'", "failed\n", 3)
        ->respondTo("journalctl -u 'coresmith-app-my-app-fpm'", 'ERROR: failed to open configuration file');

    expect(fn() => rollbackRun($application, $transport, '20260911-100000'))->toThrow(ProcessDidNotStart::class);

    expect(implode("\n", $transport->commands()))->toContain('mv -Tf')
        ->and($application->fresh()->current_release)->toBe('20260911-100000');
});

test('a rollback whose processes do not come back up is recorded, not silent', function () {
    $application = rollbackApp();
    $transport = rollbackTransport()
        ->respondTo('systemctl is-active', "failed\n")
        ->respondTo('journalctl -u', "bind: address already in use\n");

    expect(fn() => rollbackRun($application, $transport, '20260911-100000'))->toThrow(ProcessDidNotStart::class);

    $activity = Activity::query()->where('description', 'rollback_processes_failed')->sole();

    expect($activity->subject_id)->toBe($application->id)
        ->and($activity->properties['from'])->toBe('20260913-120000')
        ->and($activity->properties['to'])->toBe('20260911-100000')
        ->and($activity->properties['error'])->toContain("didn't start")
        ->and(Activity::query()->where('description', 'application_rolled_back')->exists())->toBeFalse();
});

test('a rollback whose processes do not start leaves the app failed', function () {
    $application = rollbackApp(['status' => ApplicationStatus::Active]);
    $transport = rollbackTransport()
        ->respondTo('systemctl is-active', "activating\n", 3)
        ->respondTo('journalctl -u', "coresmith-app-my-app-fpm.service: Main process exited, code=exited, status=78/CONFIG\n");

    expect(fn() => rollbackRun($application, $transport, '20260911-100000'))->toThrow(ProcessDidNotStart::class);

    expect($application->fresh()->status)->toBe(ApplicationStatus::Failed)
        ->and($application->fresh()->current_release)->toBe('20260911-100000');
});

test('a rollback where only a worker does not start keeps the app live and names the worker', function () {
    $application = rollbackApp(['status' => ApplicationStatus::Failed, 'processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']]]);
    $transport = rollbackTransport()
        ->respondTo("systemctl is-active 'coresmith-app-my-app-queue'", "activating\n", 3)
        ->respondTo("tail -n 200 '/var/coresmith/logs/my-app/queue.log'", "Could not open input file: artisan\nNo such file or directory\n");

    expect(fn() => rollbackRun($application, $transport, '20260911-100000'))->toThrow(ProcessDidNotStart::class);

    $activity = Activity::query()->where('description', 'rollback_worker_failed')->sole();

    expect($application->fresh()->status)->toBe(ApplicationStatus::Active)
        ->and($application->fresh()->current_release)->toBe('20260911-100000')
        ->and($activity->properties->toArray())->toBeInAnyKeyOrder([
            'from' => '20260913-120000',
            'to' => '20260911-100000',
            'worker' => 'Queue worker',
            'error' => 'The queue process didn\'t start (activating). The entry point was not found. Check the build produced the file the process starts, then deploy again.',
        ])
        ->and(Activity::query()->whereIn('description', ['rollback_processes_failed', 'application_rolled_back'])->exists())->toBeFalse();
});

test('a rollback whose processes start leaves a failed app live again', function () {
    $application = rollbackApp(['status' => ApplicationStatus::Failed]);

    rollbackRun($application, rollbackTransport(), '20260911-100000');

    expect($application->fresh()->status)->toBe(ApplicationStatus::Active);
});

test('a rollback never overwrites the status of a deploy that is running', function (bool $starts) {
    $application = rollbackApp(['status' => ApplicationStatus::Deploying]);
    $transport = $starts ? rollbackTransport() : rollbackTransport()->respondTo('systemctl is-active', "failed\n", 3);
    $run = fn() => rollbackRun($application, $transport, '20260911-100000');

    $starts ? $run() : expect($run)->toThrow(ProcessDidNotStart::class);

    expect($application->fresh()->status)->toBe(ApplicationStatus::Deploying);
})->with(['processes start' => true, 'processes do not start' => false]);

test('rolling back writes the current environment before the processes restart, so a fixed variable takes effect', function () {
    $application = rollbackApp(['env_variables' => "RAILS_ENV=production\nSECRET_KEY_BASE=abc\n"]);
    $transport = rollbackTransport();

    rollbackRun($application, $transport, '20260911-100000');

    $commands = $transport->commands();
    $written = array_search("chown root:root '/etc/coresmith/env/my-app.env' && chmod 600 '/etc/coresmith/env/my-app.env'", $commands, true);
    $restarted = array_search("systemctl reload-or-restart 'coresmith-app-my-app-fpm'", $commands, true);

    expect($transport->uploads()['/etc/coresmith/env/my-app.env'] ?? null)->toBe("RAILS_ENV=\"production\"\nSECRET_KEY_BASE=\"abc\"\n")
        ->and($written)->not->toBeFalse()
        ->and($restarted)->not->toBeFalse()
        ->and($written)->toBeLessThan($restarted);
});

test('a rollback keeps the settings the app works with, and values saved for later keep waiting', function () {
    $application = rollbackApp(['env_variables' => "API_URL=https://old.test\nDB_PASSWORD=first\n"]);
    $settings = app(AppSettings::class);
    $settings->change($application, "API_URL=https://new.test\nDB_PASSWORD=first\n");
    $settings->give($application, ['DB_PASSWORD' => 'second'], dead: true);
    $transport = rollbackTransport();

    rollbackRun($application, $transport, '20260911-100000');

    expect(implode("\n", $transport->commands()))->toContain("systemctl restart 'coresmith-app-my-app-fpm'")->not->toContain('reload-or-restart')
        ->and($transport->uploads()['/etc/coresmith/env/my-app.env'])->toContain('https://old.test')->toContain('second')
        ->and($settings->state($application->refresh()))->toBe(['state' => 'older', 'error' => null])
        ->and($application->env_variables)->toContain('https://new.test');
});

test('a rollback waits for a restart with new settings instead of doing nothing', function () {
    $application = rollbackApp();
    $restart = Cache::lock("deploy:{$application->id}", 60);
    $restart->get();
    Cache::put("renewing:{$application->id}", ['token' => 'x', 'owner' => 'y'], 60);
    Sleep::fake();
    Sleep::whenFakingSleep(fn() => $restart->release());

    rollbackRun($application, rollbackTransport(), '20260911-100000');

    expect($application->fresh()->current_release)->toBe('20260911-100000')
        ->and(Activity::query()->where('description', 'rollback_blocked')->exists())->toBeFalse();
});

test('a Laravel release that kept its settings in a cache gets the current ones before the processes restart', function (?string $framework, int $exit, bool $renews) {
    $application = rollbackApp(['framework' => $framework]);
    $transport = rollbackTransport()->respondTo('config:cache', "Your configuration files are not serializable.\n", $exit);

    rollbackRun($application, $transport, '20260911-100000');

    $commands = collect($transport->commands());
    $at = fn(string $needle): int|false => $commands->search(fn(string $command): bool => str_contains($command, $needle));

    expect($at('config:cache') !== false)->toBe($renews)
        ->and($application->fresh()->current_release)->toBe('20260911-100000')
        ->and($application->fresh()->settings_at !== null)->toBe($exit === 0);

    if ($renews) {
        expect($commands[$at('config:cache')])->toContain('WorkingDirectory=/var/coresmith/apps/my-app/releases/20260911-100000')->toContain('if [ -f bootstrap/cache/config.php ]; then php artisan config:cache || exit 1; fi')->toContain('php artisan route:cache')
            ->and($at('config:cache'))->toBeGreaterThan($at('/shared/.env'))
            ->and($at('config:cache'))->toBeLessThan($at('systemctl reload-or-restart'));
    }
})->with([
    'Laravel' => ['laravel', 0, true],
    'Laravel, when its settings can not be cached' => ['laravel', 1, true],
    'another PHP app' => ['symfony', 0, false],
]);

test('a stopped app rolled back still gets its current environment, so it starts with it', function () {
    $application = rollbackApp(['power_state' => PowerState::Stopped, 'env_variables' => "RAILS_ENV=production\n"]);
    $transport = rollbackTransport();

    rollbackRun($application, $transport, '20260911-100000');

    expect($transport->uploads()['/etc/coresmith/env/my-app.env'] ?? null)->toBe("RAILS_ENV=\"production\"\n")
        ->and(implode("\n", $transport->commands()))->not->toContain('systemctl restart')
        ->and(implode("\n", $transport->commands()))->not->toContain('systemctl reload-or-restart');
});

test('rollbacks run on the deployments queue', function () {
    expect((new RollbackApplication(rollbackApp()))->queue)->toBe('deployments');
});

function rollbackStack(string $php): array
{
    return [
        'runtimes' => ['php' => ['runtime' => 'php', 'version' => $php, 'source' => 'composer.json', 'detail' => '^8.4']],
        'framework' => ['name' => 'laravel', 'major' => 13],
        'tooling' => null,
    ];
}

test('rolling back restores the versions the target release was built with and restarts php-fpm onto them', function () {
    $application = rollbackApp(['php_version' => '8.5.10']);
    Deployment::factory()->for($application)->create(['release' => '20260912-090000', 'status' => DeploymentStatus::Succeeded, 'stack' => rollbackStack('8.4.20')]);
    $transport = rollbackTransport();

    rollbackRun($application, $transport);

    $commands = implode("\n", $transport->commands());

    expect($application->fresh()->php_version)->toBe('8.4.20')
        ->and($application->fresh()->stack['framework'])->toBe(['name' => 'laravel', 'major' => 13])
        ->and($transport->uploads()['/etc/systemd/system/coresmith-app-my-app-fpm.service'] ?? '')->toContain('/opt/asdf-data/installs/php/8.4.20/sbin/php-fpm')
        ->and($commands)->toContain("systemctl restart 'coresmith-app-my-app-fpm'")
        ->and($commands)->not->toContain("systemctl reload-or-restart 'coresmith-app-my-app-fpm'")
        ->and(Activity::query()->where('description', 'application_rolled_back')->sole()->properties['runtimes'])->toBe('restored');
});

test('rolling back to a release with no recorded versions leaves the runtimes as they are and says so', function () {
    $application = rollbackApp(['php_version' => '8.5.10']);
    Deployment::factory()->for($application)->create(['release' => '20260912-090000', 'status' => DeploymentStatus::Succeeded]);
    $transport = rollbackTransport();

    rollbackRun($application, $transport);

    expect($application->fresh()->php_version)->toBe('8.5.10')
        ->and(array_keys($transport->uploads()))->toBe(['/etc/coresmith/env/my-app.env'])
        ->and(implode("\n", $transport->commands()))->toContain("rm -f '/etc/cron.d/coresmith-app-my-app' '/etc/cron.d/.coresmith-app-my-app.new' && rm -rf '/etc/coresmith/cron/my-app' '/etc/coresmith/cron/.my-app.new'")
        ->and(implode("\n", $transport->commands()))->toContain("systemctl reload-or-restart 'coresmith-app-my-app-fpm'")
        ->and(Activity::query()->where('description', 'application_rolled_back')->sole()->properties['runtimes'])->toBe('unchanged');
});

test('rolling back to a release on another php version installs a cron file whose PATH names that version', function () {
    $application = rollbackApp(['php_version' => '8.5.10', 'cron_jobs' => [['schedule' => '* * * * *', 'command' => 'php artisan schedule:run']]]);
    Deployment::factory()->for($application)->create(['release' => '20260912-090000', 'status' => DeploymentStatus::Succeeded, 'stack' => rollbackStack('8.4.20')]);
    $transport = rollbackTransport();

    rollbackRun($application, $transport, '20260912-090000');

    $crontab = $transport->uploads()['/etc/cron.d/.coresmith-app-my-app.new'] ?? '';
    $wrapper = $transport->uploads()['/etc/coresmith/cron/.my-app.new/0.run'] ?? '';

    expect($crontab)->toContain("* * * * * root /bin/sh '/etc/coresmith/cron/my-app/0.run'")
        ->and($wrapper)->toContain(" -E 'PATH=/opt/asdf-data/installs/php/8.4.20/bin:/usr/local/bin:/usr/bin:/bin' ")
        ->and($wrapper)->toContain("\nsystemd-run --quiet --wait --pipe --collect --service-type=exec --uid=coresmith-app-abcd --gid=coresmith-app-abcd -p 'WorkingDirectory=/var/coresmith/apps/my-app/current'")
        ->and($wrapper)->toContain("-- /bin/bash -s < '/etc/coresmith/cron/my-app/0.sh'")
        ->and($transport->uploads()['/etc/coresmith/cron/.my-app.new/0.sh'] ?? '')->toContain("\nphp artisan schedule:run\n")
        ->and($crontab . $wrapper)->not->toContain('8.5.10');
});

test('a stopped app still gets its units rewritten, so it starts on the right versions', function () {
    $application = rollbackApp(['php_version' => '8.5.10', 'power_state' => PowerState::Stopped]);
    Deployment::factory()->for($application)->create(['release' => '20260912-090000', 'status' => DeploymentStatus::Succeeded, 'stack' => rollbackStack('8.4.20')]);
    $transport = rollbackTransport();

    rollbackRun($application, $transport);

    expect($transport->uploads()['/etc/systemd/system/coresmith-app-my-app-fpm.service'] ?? '')->toContain('/opt/asdf-data/installs/php/8.4.20/sbin/php-fpm')
        ->and(implode("\n", $transport->commands()))->not->toContain('systemctl restart');
});

test('a rollback to a laravel release first points that release at the shared SQLite database, so it never reads its own older copy', function () {
    $application = rollbackApp(['framework' => 'laravel']);
    $transport = rollbackTransport();

    rollbackRun($application, $transport, '20260911-100000');

    $commands = collect($transport->commands());
    $relink = $commands->search(fn(string $command): bool => str_contains($command, 'ln -sfn') && str_contains($command, '/var/coresmith/apps/my-app/shared/database') && str_contains($command, '/var/coresmith/apps/my-app/releases/20260911-100000/database'));
    $swap = $commands->search('ln -sfn /var/coresmith/apps/my-app/releases/20260911-100000 /var/coresmith/apps/my-app/current.tmp');

    expect($relink)->toBeInt()
        ->and($swap)->toBeInt()
        ->and($relink)->toBeLessThan($swap)
        ->and($commands[$relink])->toContain('--uid=coresmith-app-abcd');
});

test('a rollback of an app that is not laravel touches no shared database', function () {
    $application = rollbackApp(['type' => ApplicationType::Ruby, 'framework' => 'rails', 'php_version' => null, 'ruby_version' => '3.4.10']);
    $transport = rollbackTransport();

    rollbackRun($application, $transport, '20260911-100000');

    expect(implode("\n", $transport->commands()))->not->toContain('shared/database');
});

test('a rollback points previous at the release it left, so pages opened on it still find their files', function () {
    $application = rollbackApp();
    $left = $application->current_release;
    $transport = rollbackTransport();

    rollbackRun($application, $transport, '20260911-100000');

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("ln -sfn '/var/coresmith/apps/my-app/releases/{$left}' /var/coresmith/apps/my-app/previous.tmp && mv -Tf /var/coresmith/apps/my-app/previous.tmp /var/coresmith/apps/my-app/previous")
        ->and(strpos($commands, 'previous.tmp'))->toBeGreaterThan(strpos($commands, 'mv -Tf /var/coresmith/apps/my-app/current.tmp'));
});

test('rolling a gateway back to a release from before it hosted one takes its dispatcher away and refreshes the services that depend on it', function () {
    Queue::fake();
    $tooling = fn(?array $gateway): array => ['mains' => ['.' => 'edge'], 'web' => '.', 'encore' => ['service' => 'edge', 'gateway' => $gateway]];
    $application = rollbackApp(['type' => ApplicationType::Go, 'framework' => 'encore', 'php_version' => null, 'go_version' => '1.27.4', 'stack' => ['language_tooling' => $tooling(['routes' => [], 'settings' => []])]]);
    Deployment::factory()->for($application)->create(['release' => '20260912-090000', 'status' => DeploymentStatus::Succeeded, 'stack' => ['runtimes' => [], 'language_tooling' => $tooling(null)]]);
    $transport = rollbackTransport()->respondTo('coresmith-app-my-app-encore', '{"listen": ["127.0.0.1:8009"]}');

    rollbackRun($application, $transport, '20260912-090000');

    expect(collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, '-X DELETE') && str_contains($command, 'coresmith-app-my-app-encore'))->values()->all())->toHaveCount(1)
        ->and(collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'coresmith_encore')))->toContain("=caddy,coresmith-app-abcd'")
        ->and(collect($transport->commands())->search(fn(string $command): bool => str_contains($command, 'coresmith_encore')))->toBeLessThan(collect($transport->commands())->search(fn(string $command): bool => str_starts_with($command, 'ln -sfn')));
    Queue::assertPushed(RefreshEncoreCallers::class, fn(RefreshEncoreCallers $job): bool => $job->target->is($application));
});

test('rolling back to a release with topics starts its Pub/Sub again before the config is written', function () {
    Queue::fake();
    $tooling = fn(array $topics): array => ['mains' => ['.' => 'users'], 'web' => '.', 'encore' => ['service' => 'users', 'pubsub' => ['topics' => $topics, 'subscriptions' => []]]];
    $application = rollbackApp(['type' => ApplicationType::Go, 'framework' => 'encore', 'php_version' => null, 'go_version' => '1.27.4', 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'stack' => ['language_tooling' => $tooling([])]]);
    Deployment::factory()->for($application)->create(['release' => '20260912-090000', 'status' => DeploymentStatus::Succeeded, 'stack' => ['runtimes' => ['go' => ['runtime' => 'go', 'version' => '1.27.4', 'source' => 'go.mod', 'detail' => null]], 'language_tooling' => $tooling(['signups'])]]);
    $transport = rollbackTransport()->respondTo('/ping', "OK\n");

    rollbackRun($application, $transport, '20260912-090000');

    $commands = collect($transport->commands());
    $broker = $commands->search(fn(string $command): bool => str_contains($command, 'coresmith-nsqd-14150'));
    $config = $commands->search(fn(string $command): bool => str_contains($command, 'my-app.encore.json'));

    expect($broker)->toBeInt()
        ->and($commands[$broker])->toContain("go='/opt/asdf-data/installs/go/1.27.4/bin/go'")
        ->and($config)->toBeGreaterThan($broker)
        ->and($broker)->toBeLessThan($commands->search(fn(string $command): bool => str_starts_with($command, 'ln -sfn')))
        ->and(json_decode($transport->uploads()['/etc/coresmith/env/my-app.encore.json'] ?? 'null', true)['pubsub'][0]['hosts'] ?? null)->toBe(['127.0.0.1:14150']);
});
