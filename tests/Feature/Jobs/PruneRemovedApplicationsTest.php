<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Exceptions\UnsafeNameException;
use App\Jobs\PruneReleases;
use App\Jobs\PruneRemovedApplications;
use App\Models\Application;
use App\Models\Server;
use App\Services\Deployment\RemovedApplicationFolders;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use phpseclib3\Exception\ConnectionClosedException;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

function removedAppsRun(Server $server, string $job = PruneRemovedApplications::class, ?FakeSSHTransport $transport = null): FakeSSHTransport
{
    $transport ??= new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app()->call([new $job($server), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    return $transport;
}

function removedAppsApp(Server $server, string $slug, ?int $daysAgo): Application
{
    $application = Application::factory()->for($server)->create(['slug' => $slug, 'team_id' => $server->team_id]);

    if ($daysAgo !== null) {
        $application->forceFill(['deleted_at' => now()->subDays($daysAgo)->subMinute()])->saveQuietly();
    }

    return $application;
}

function removedAppsUnitsRun(string $slug, array $units): array
{
    $root = sys_get_temp_dir() . '/coresmith-units-' . bin2hex(random_bytes(4));
    mkdir("{$root}/units", 0755, true);
    mkdir("{$root}/bin", 0755, true);

    foreach ($units as $unit) {
        touch("{$root}/units/coresmith-app-{$unit}.service");
    }

    file_put_contents("{$root}/bin/systemctl", "#!/bin/sh\necho \"\$*\" >> '{$root}/calls'\n");
    chmod("{$root}/bin/systemctl", 0755);

    try {
        $process = new Process(['sh', '-c', str_replace(SystemdUnitBuilder::UNIT_DIR, "{$root}/units", RemovedApplicationFolders::units($slug))], env: ['PATH' => "{$root}/bin:/usr/bin:/bin"]);
        $process->run();

        return [$process, array_map(basename(...), glob("{$root}/units/*") ?: []), file_exists("{$root}/calls") ? file("{$root}/calls", FILE_IGNORE_NEW_LINES) : []];
    } finally {
        (new Process(['rm', '-rf', $root]))->run();
    }
}

function removedAppsRemoves(FakeSSHTransport $transport, string $slug): bool
{
    return collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, "rm -rf '/var/coresmith/apps/{$slug}'"));
}

beforeEach(fn() => $this->freezeSecond());

test('an app removed more than 7 days ago has its folder removed, once', function () {
    $server = Server::factory()->create();
    $application = removedAppsApp($server, 'old-app', 7);

    $transport = removedAppsRun($server);

    expect(removedAppsRemoves($transport, 'old-app'))->toBeTrue()
        ->and($application->fresh()->folder_removed_at)->not->toBeNull();

    expect(removedAppsRun($server)->commands())->toBe([]);
});

test('an app removed more than 7 days ago also loses its Linux user and home, so its caches stop taking disk', function () {
    $server = Server::factory()->create();
    $application = removedAppsApp($server, 'old-app', 8);
    $application->forceFill(['system_user' => 'coresmith-app-old-app'])->saveQuietly();

    $command = collect(removedAppsRun($server)->commands())->first(fn(string $command): bool => str_contains($command, "rm -rf '/var/coresmith/apps/old-app'")) ?? '';

    expect($command)->toContain("if id -u 'coresmith-app-old-app' >/dev/null 2>&1; then pkill -KILL -u 'coresmith-app-old-app'; userdel 'coresmith-app-old-app'; fi")
        ->and($command)->toContain("rm -rf '/home/coresmith-app-old-app'")
        ->and(strpos($command, 'userdel'))->toBeGreaterThan(strpos($command, "rm -rf '/var/coresmith/apps/old-app'"));
});

test('apps pruned before users and homes were removed are picked again, so the next prune takes their users and homes too', function () {
    $server = Server::factory()->create();
    $application = removedAppsApp($server, 'cleared-app', 30);
    $application->forceFill(['system_user' => 'coresmith-app-cleared-app', 'folder_removed_at' => now()->subDays(20)])->saveQuietly();
    $live = removedAppsApp($server, 'live-app', null);
    $live->forceFill(['folder_removed_at' => now()->subDays(20)])->saveQuietly();

    (require database_path('migrations/2026_11_16_120000_prune_removed_apps_users_and_homes.php'))->up();

    expect(collect(removedAppsRun($server)->commands())->contains(fn(string $command): bool => str_contains($command, "userdel 'coresmith-app-cleared-app'")))->toBeTrue()
        ->and($live->fresh()->folder_removed_at)->not->toBeNull();
});

test('an app removed more than 7 days ago also loses its environment file', function () {
    $server = Server::factory()->create();
    removedAppsApp($server, 'old-app', 8);

    $command = collect(removedAppsRun($server)->commands())->first(fn(string $command): bool => str_contains($command, "rm -rf '/var/coresmith/apps/old-app'")) ?? '';

    expect($command)->toContain("'/etc/coresmith/env/old-app.env'");
});

test('apps pruned before environment files were removed are picked again, so the next prune takes their environment files too', function () {
    $server = Server::factory()->create();
    $application = removedAppsApp($server, 'cleared-app', 30);
    $application->forceFill(['folder_removed_at' => now()->subDays(20)])->saveQuietly();
    $live = removedAppsApp($server, 'live-app', null);
    $live->forceFill(['folder_removed_at' => now()->subDays(20)])->saveQuietly();

    (require database_path('migrations/2026_12_01_170000_prune_removed_apps_environment_files.php'))->up();

    expect(collect(removedAppsRun($server)->commands())->contains(fn(string $command): bool => str_contains($command, "'/etc/coresmith/env/cleared-app.env'")))->toBeTrue()
        ->and($live->fresh()->folder_removed_at)->not->toBeNull();
});

test('an app removed more than 7 days ago also loses its certificates, but one for a name Caddy still serves stays', function () {
    $server = Server::factory()->create();
    $application = removedAppsApp($server, 'old-app', 8);
    $application->forceFill(['domain' => 'old.example.com', 'additional_domains' => ['www.old.example.com', 'kept.example.com']])->saveQuietly();
    $transport = (new FakeSSHTransport)->respondTo("/config/'", (string) json_encode(['apps' => ['tls' => ['automation' => ['policies' => [['subjects' => ['kept.example.com']]]]]]]));

    $commands = implode("\n", removedAppsRun($server, transport: $transport)->commands());

    expect($commands)->toContain("rm -rf certificates/*/'old.example.com' certificates/*/'www.old.example.com'")
        ->and($commands)->not->toContain("certificates/*/'kept.example.com'");
});

test("certificates Coresmith can't remove never undo the rest of the clean-up", function () {
    $server = Server::factory()->create();
    $application = removedAppsApp($server, 'old-app', 8);
    $application->forceFill(['domain' => 'old.example.com'])->saveQuietly();
    $transport = (new FakeSSHTransport)->respondTo("/config/'", (string) json_encode(['apps' => []]))->respondTo('rm -rf certificates/', 'Permission denied', 1);

    expect(removedAppsRemoves(removedAppsRun($server, transport: $transport), 'old-app'))->toBeTrue()
        ->and($application->fresh()->folder_removed_at)->not->toBeNull();
});

test("a removed app's route that Caddy still keeps goes with the clean-up, and so do its certificates, www twin included", function () {
    $server = Server::factory()->create();
    $application = removedAppsApp($server, 'old-app', 8);
    $application->forceFill(['domain' => 'example.net'])->saveQuietly();
    $stale = (string) json_encode(['apps' => ['http' => ['servers' => ['coresmith' => ['routes' => [['@id' => "app-{$application->id}", 'match' => [['host' => ['example.net', 'www.example.net']]]]]]]]]]);
    $transport = (new FakeSSHTransport)->respondToSequence("/config/'", [[$stale], [(string) json_encode(['apps' => []])]]);

    $commands = implode("\n", removedAppsRun($server, transport: $transport)->commands());

    expect($commands)->toContain("-X DELETE 'http://localhost:2019/id/app-{$application->id}'")
        ->and($commands)->toContain("rm -rf certificates/*/'example.net' certificates/*/'www.example.net'")
        ->and(strpos($commands, "/id/app-{$application->id}'"))->toBeLessThan(strpos($commands, "certificates/*/'example.net'"))
        ->and(removedAppsRemoves($transport, 'old-app'))->toBeTrue();
});

test('apps pruned before certificates were removed are picked again, so the next prune takes their certificates too', function () {
    $server = Server::factory()->create();
    $application = removedAppsApp($server, 'cleared-app', 30);
    $application->forceFill(['domain' => 'cleared.example.com', 'folder_removed_at' => now()->subDays(20)])->saveQuietly();
    $live = removedAppsApp($server, 'live-app', null);
    $live->forceFill(['folder_removed_at' => now()->subDays(20)])->saveQuietly();
    $transport = (new FakeSSHTransport)->respondTo("/config/'", (string) json_encode(['apps' => []]));

    (require database_path('migrations/2026_12_02_100000_prune_removed_apps_certificates.php'))->up();

    expect(implode("\n", removedAppsRun($server, transport: $transport)->commands()))->toContain("rm -rf certificates/*/'cleared.example.com'")
        ->and($live->fresh()->folder_removed_at)->not->toBeNull();
});

test('an app removed more than 7 days ago also loses its services, PHP pool, PHP limits and log rotation, with the services stopped first', function () {
    $server = Server::factory()->create();
    removedAppsApp($server, 'old-app', 8);

    $command = collect(removedAppsRun($server)->commands())->first(fn(string $command): bool => str_contains($command, "rm -rf '/var/coresmith/apps/old-app'")) ?? '';

    expect($command)->toStartWith(RemovedApplicationFolders::units('old-app') . " && rm -rf '/var/coresmith/apps/old-app' ")
        ->and($command)->toContain("'/etc/php-fpm.d/coresmith-app-old-app.conf' '/etc/coresmith-php/old-app' '/etc/logrotate.d/coresmith-app-old-app'");
});

test('clearing a removed app stops and deletes only its own services, never those of an app whose name starts the same', function () {
    [$process, $left, $calls] = removedAppsUnitsRun('old-app', ['old-app-web', 'old-app-fpm', 'old-app-queue', 'old-app-two-web', 'old-apps-web']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($left)->toBe(['coresmith-app-old-app-two-web.service', 'coresmith-app-old-apps-web.service'])
        ->and($calls)->toBe([
            'disable --now coresmith-app-old-app-fpm.service',
            'disable --now coresmith-app-old-app-queue.service',
            'disable --now coresmith-app-old-app-web.service',
            'daemon-reload',
            'reset-failed coresmith-app-old-app-fpm.service',
            'reset-failed coresmith-app-old-app-queue.service',
            'reset-failed coresmith-app-old-app-web.service',
        ]);
});

test('a removed app with no services left asks systemd nothing', function () {
    [$process, $left, $calls] = removedAppsUnitsRun('old-app', ['other-app-web']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($left)->toBe(['coresmith-app-other-app-web.service'])
        ->and($calls)->toBe([]);
});

test('apps pruned before services were removed are picked again, so the next prune stops and deletes their services too', function () {
    $server = Server::factory()->create();
    $application = removedAppsApp($server, 'cleared-app', 30);
    $application->forceFill(['folder_removed_at' => now()->subDays(20)])->saveQuietly();
    $live = removedAppsApp($server, 'live-app', null);
    $live->forceFill(['folder_removed_at' => now()->subDays(20)])->saveQuietly();

    (require database_path('migrations/2026_12_10_130000_prune_removed_apps_units.php'))->up();

    expect(collect(removedAppsRun($server)->commands())->contains(fn(string $command): bool => str_contains($command, "'/etc/systemd/system/coresmith-app-cleared-app-'*.service")))->toBeTrue()
        ->and($live->fresh()->folder_removed_at)->not->toBeNull();
});

test('a slug that is not safe never reaches the services command', function () {
    RemovedApplicationFolders::units('../etc');
})->throws(UnsafeNameException::class);

test('a connection that breaks partway is opened again once, and the prune clears the apps that were left', function () {
    Sleep::fake();
    $server = Server::factory()->create();
    $first = removedAppsApp($server, 'first-app', 8);
    $second = removedAppsApp($server, 'second-app', 8);
    $transport = (new FakeSSHTransport)->corruptPacketOn("rm -rf '/var/coresmith/apps/second-app'");

    $commands = removedAppsRun($server, transport: $transport)->commands();

    expect($first->fresh()->folder_removed_at)->not->toBeNull()
        ->and($second->fresh()->folder_removed_at)->not->toBeNull()
        ->and(collect($commands)->filter(fn(string $command): bool => str_contains($command, "rm -rf '/var/coresmith/apps/first-app'"))->count())->toBe(1)
        ->and(collect($commands)->filter(fn(string $command): bool => str_contains($command, "rm -rf '/var/coresmith/apps/second-app'"))->count())->toBe(2);

    Sleep::assertSleptTimes(1);
});

test('the oldest removal is cleared first, whatever order the apps were added in', function () {
    Sleep::fake();
    $server = Server::factory()->create();
    $newer = removedAppsApp($server, 'newer-app', 8);
    $older = removedAppsApp($server, 'older-app', 20);
    $transport = (new FakeSSHTransport)->corruptPacketOn("rm -rf '/var/coresmith/apps/newer-app'", times: 2);

    expect(fn() => removedAppsRun($server, transport: $transport))->toThrow(ConnectionClosedException::class);

    expect($older->fresh()->folder_removed_at)->not->toBeNull()
        ->and($newer->fresh()->folder_removed_at)->toBeNull();
});

test('a connection that breaks again on the retry stops the prune, and the app left waits for the next one', function () {
    Sleep::fake();
    $server = Server::factory()->create();
    $first = removedAppsApp($server, 'first-app', 8);
    $second = removedAppsApp($server, 'second-app', 8);
    $transport = (new FakeSSHTransport)->corruptPacketOn("rm -rf '/var/coresmith/apps/second-app'", times: 2);

    expect(fn() => removedAppsRun($server, transport: $transport))->toThrow(ConnectionClosedException::class);

    expect($first->fresh()->folder_removed_at)->not->toBeNull()
        ->and($second->fresh()->folder_removed_at)->toBeNull()
        ->and(app(RemovedApplicationFolders::class)->due($server)->pluck('slug')->all())->toBe(['second-app']);
});

test('an app removed exactly 7 days ago keeps its folder', function () {
    $server = Server::factory()->create();
    $application = Application::factory()->for($server)->create(['slug' => 'recent-app', 'team_id' => $server->team_id]);
    $application->forceFill(['deleted_at' => now()->subDays(7)])->saveQuietly();

    expect(removedAppsRun($server)->commands())->toBe([]);
});

test('a live app with the same slug keeps the folder it uses', function () {
    $removed = (new Application(['slug' => 'shared-slug']))->forceFill(['deleted_at' => now()->subDays(30)]);
    $live = new Application(['slug' => 'shared-slug']);

    expect(app(RemovedApplicationFolders::class)->pick(collect([$removed, $live])))->toBeEmpty();
});

test('a more recently removed app with the same slug keeps the folder until its own 7 days pass', function () {
    $older = (new Application(['slug' => 'shared-slug']))->forceFill(['deleted_at' => now()->subDays(30)]);
    $newer = (new Application(['slug' => 'shared-slug']))->forceFill(['deleted_at' => now()->subDays(2)]);

    expect(app(RemovedApplicationFolders::class)->pick(collect([$older, $newer])))->toBeEmpty();
});

test('a removed app with no one else on its slug is picked', function () {
    $removed = (new Application(['slug' => 'old-app']))->forceFill(['deleted_at' => now()->subDays(30)]);
    $other = new Application(['slug' => 'live-app']);

    expect(app(RemovedApplicationFolders::class)->pick(collect([$removed, $other]))->pluck('slug')->all())->toBe(['old-app']);
});

test('a removed app\'s slug stays taken, so a new app never shares its folder', function () {
    $server = Server::factory()->create();
    removedAppsApp($server, 'old-app', 30);

    expect(fn() => Application::factory()->for($server)->create(['slug' => 'old-app', 'team_id' => $server->team_id]))
        ->toThrow(QueryException::class);
});

test('an app on another server is left alone, and that server keeps its folder', function () {
    $server = Server::factory()->create();
    $other = Server::factory()->create();
    removedAppsApp($other, 'elsewhere', 30);
    removedAppsApp($server, 'mine', 30);

    $transport = removedAppsRun($server);

    expect(removedAppsRemoves($transport, 'mine'))->toBeTrue()
        ->and(removedAppsRemoves($transport, 'elsewhere'))->toBeFalse();
});

test('a slug that is not safe is reported and never reaches a command, and the next app is still cleared', function () {
    Exceptions::fake();
    $server = Server::factory()->create();
    $unsafe = removedAppsApp($server, 'fine', 30);
    $unsafe->forceFill(['slug' => '../etc'])->saveQuietly();
    removedAppsApp($server, 'also-fine', 30);

    $transport = removedAppsRun($server);

    expect(removedAppsRemoves($transport, 'also-fine'))->toBeTrue()
        ->and(implode("\n", $transport->commands()))->not->toContain('../etc')
        ->and($unsafe->fresh()->folder_removed_at)->toBeNull();

    Exceptions::assertReported(UnsafeNameException::class);
});

test('clearing folders is recorded and described in the feed', function () {
    $server = Server::factory()->create();
    removedAppsApp($server, 'old-app', 30);

    removedAppsRun($server);

    $activity = Activity::query()->where('description', 'removed_apps_cleared')->sole();

    expect($activity->subject?->is($server))->toBeTrue()
        ->and($activity->properties['apps'])->toBe(1);
});

test('nothing due asks the server nothing and records nothing', function () {
    $server = Server::factory()->create();
    removedAppsApp($server, 'recent', 2);

    expect(removedAppsRun($server)->commands())->toBe([])
        ->and(Activity::query()->where('description', 'removed_apps_cleared')->count())->toBe(0);
});

test('prune old releases clears removed apps too', function () {
    $server = Server::factory()->create();
    removedAppsApp($server, 'old-app', 30);
    removedAppsApp($server, 'live-app', null);

    $transport = removedAppsRun($server, PruneReleases::class);

    expect(removedAppsRemoves($transport, 'old-app'))->toBeTrue()
        ->and(removedAppsRemoves($transport, 'live-app'))->toBeFalse();
});

test('prune old releases with nothing to clear records nothing about removed apps', function () {
    $server = Server::factory()->create();
    removedAppsApp($server, 'live-app', null);

    removedAppsRun($server, PruneReleases::class);

    expect(Activity::query()->where('description', 'removed_apps_cleared')->count())->toBe(0);
});

test('the daily schedule queues only reachable servers with something due', function () {
    Queue::fake();
    $due = Server::factory()->create(['status' => ServerStatus::Active]);
    removedAppsApp($due, 'old-app', 30);
    $unreachable = Server::factory()->create(['status' => ServerStatus::Active, 'unreachable_since' => now()]);
    removedAppsApp($unreachable, 'old-app-2', 30);
    $blocked = Server::factory()->create(['status' => ServerStatus::Active, 'pending_host_key_fingerprint' => 'SHA256:changed']);
    removedAppsApp($blocked, 'old-app-3', 30);
    $nothing = Server::factory()->create(['status' => ServerStatus::Active]);
    removedAppsApp($nothing, 'recent', 2);

    $event = collect(app(Schedule::class)->events())->first(fn($event): bool => $event->description === 'coresmith:prune-removed-apps');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('45 3 * * *');

    $event->run(app());

    Queue::assertPushed(PruneRemovedApplications::class, 1);
    Queue::assertPushed(PruneRemovedApplications::class, fn(PruneRemovedApplications $job): bool => $job->server->is($due));
});

test('the job runs on the default queue', function () {
    expect((new PruneRemovedApplications(new Server))->queue)->toBe('default');
});
