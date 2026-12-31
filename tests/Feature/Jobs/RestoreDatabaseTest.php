<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Jobs\RestoreDatabase;
use App\Jobs\WakeApplication;
use App\Models\Application;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DatabaseRestoreNotification;
use App\Services\Database\AppPause;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function restoreDatabaseFixture(array $attributes = []): ManagedDatabase
{
    $team = Team::factory()->create(['slug' => 'monoven']);
    $team->members()->attach(User::factory()->create(), ['role' => TeamRole::Owner->value]);
    $server = Server::factory()->for($team)->create(['name' => 'anvil-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'status' => ServerStatus::Active, 'last_connected_at' => now()]);

    return ManagedDatabase::factory()->for($team)->for($server)->create(['type' => DatabaseType::Mysql, 'name' => 'shop', 'db_user' => 'shop_user', 'db_password' => 'S3cretPassw0rd', ...$attributes]);
}

function restoreDatabaseApp(ManagedDatabase $database, string $name, PowerState $state = PowerState::Active): Application
{
    return Application::factory()->for($database->team)->for($database->server)->create(['name' => $name, 'power_state' => $state, 'current_release' => '20261201-090000']);
}

function restoreDatabaseTransport(): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo('mktemp', "/tmp/tmp.ReStOrE123\n")->respondTo('stat -c %s', "2048\n");
}

/**
 * @param  list<string>  $stop
 */
function restoreDatabaseRun(ManagedDatabase $database, FakeSSHTransport $transport, array $stop = [], ?string $key = null, int $size = 2048): FakeSSHTransport
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $by = (string) $database->team->members()->first()?->getKey();

    app()->call([new RestoreDatabase($database, '20261110023000', $key, $size, $stop, $by), 'handle']);

    return $transport;
}

/**
 * @param  list<string>  $needles
 */
function restoreDatabaseOrder(FakeSSHTransport $transport, array $needles): array
{
    return array_map(function (string $needle) use ($transport): int {
        foreach ($transport->commands() as $index => $command) {
            if (str_contains($command, $needle)) {
                return $index;
            }
        }

        return -1;
    }, $needles);
}

beforeEach(function () {
    config(['app.timezone' => 'UTC']);
    $this->travelTo(CarbonImmutable::parse('2026-11-11 14:00:00', 'UTC'));
});

afterEach(function () {
    SSHConnectionManager::createTransportUsing(null);
});

test('a restore backs up first, works from its own copy, stops the ticked apps, restores, starts them again and cleans up', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $storefront = restoreDatabaseApp($database, 'storefront');
    $backoffice = restoreDatabaseApp($database, 'backoffice');

    $transport = restoreDatabaseRun($database, restoreDatabaseTransport(), stop: [$storefront->id]);
    $order = restoreDatabaseOrder($transport, [
        'shop-20261111140000.sql.gz',
        "cp -p '/var/coresmith/backups/shop/shop-20261110023000.sql.gz' '/var/coresmith/backups/shop/.restore-20261110023000.sql.gz'",
        'systemctl stop',
        'DROP DATABASE IF EXISTS `shop`',
        "gunzip -c '/var/coresmith/backups/shop/.restore-20261110023000.sql.gz'",
        'systemctl enable --now',
        "rm -f '/var/coresmith/backups/shop/.restore-20261110023000.sql.gz'",
    ]);

    expect($order)->not->toContain(-1)
        ->and($order)->toBe(collect($order)->sort()->values()->all())
        ->and($database->fresh()->restore)->toMatchArray(['state' => 'done', 'stamp' => '20261110023000', 'safety' => '20261111140000', 'error' => null])
        ->and($storefront->fresh()->power_state)->toBe(PowerState::Active)
        ->and($backoffice->fresh()->power_state)->toBe(PowerState::Active)
        ->and(implode("\n", $transport->commands()))->not->toContain($backoffice->name)
        ->and(Activity::query()->where('description', 'database_restored')->first()?->properties['from'] ?? null)->toBe('20261110023000');
});

test('a sleeping app that uses the database stays asleep through the restore, out of reach of visits, and is armed again after', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $sleeper = restoreDatabaseApp($database, 'sleeper', PowerState::Sleeping);
    $sleeper->databases()->attach($database->getKey());
    $bystander = restoreDatabaseApp($database, 'bystander', PowerState::Sleeping);

    $commands = collect(restoreDatabaseRun($database, restoreDatabaseTransport())->commands());
    $disarmed = $commands->search("rm -f '/var/lib/coresmith-wake/{$sleeper->slug}'");
    $restored = $commands->search(fn(string $command): bool => str_contains($command, 'DROP DATABASE IF EXISTS `shop`'));
    $armed = $commands->keys()->last(fn(int $at): bool => str_starts_with($commands[$at], 'bash -c ') && str_contains($commands[$at], "'{$sleeper->slug}'"));

    expect($database->fresh()->restore)->toMatchArray(['state' => 'done', 'error' => null])
        ->and($disarmed)->not->toBeFalse()
        ->and($disarmed)->toBeLessThan($restored)
        ->and($armed)->toBeGreaterThan($restored)
        ->and($commands->implode("\n"))->not->toContain("wake/{$bystander->slug}")
        ->and(AppPause::holds($sleeper))->toBeFalse()
        ->and($sleeper->fresh()->power_state)->toBe(PowerState::Sleeping);
});

test("Coresmith doesn't wake a sleeping app either while a restore holds it, and can once it lets go", function () {
    $database = restoreDatabaseFixture();
    $sleeper = restoreDatabaseApp($database, 'sleeper', PowerState::Sleeping);
    $sleeper->databases()->attach($database->getKey());
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    $pause = AppPause::of($database->server_id, [], [$database->getKey()]);
    $pause->stop();
    app()->call([new WakeApplication($sleeper->fresh()), 'handle']);
    $whileHeld = collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, 'enable --now'));
    $pause->release();
    app()->call([new WakeApplication($sleeper->fresh()), 'handle']);

    expect($whileHeld)->toBeFalse()
        ->and(AppPause::holds($sleeper))->toBeFalse()
        ->and(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, 'enable --now')))->toBeTrue()
        ->and($sleeper->fresh()->power_state)->toBe(PowerState::Active);
});

test('the copy taken first never replaces the backup being restored', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-10 02:30:00', 'UTC'));
    $database = restoreDatabaseFixture();

    $commands = implode("\n", restoreDatabaseRun($database, restoreDatabaseTransport())->commands());

    expect($commands)->toContain("> '/var/coresmith/backups/shop/shop-20261110023001.sql.gz.part'", "mv -f '/var/coresmith/backups/shop/shop-20261110023001.sql.gz.part' '/var/coresmith/backups/shop/shop-20261110023001.sql.gz'")
        ->not->toContain("> '/var/coresmith/backups/shop/shop-20261110023000.sql.gz'")
        ->and($database->fresh()->restore)->toMatchArray(['state' => 'done', 'stamp' => '20261110023000', 'safety' => '20261110023001']);
});

test('a copy in S3 is downloaded to the server first', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    BackupDestination::factory()->for($database->team)->create(['region' => 'eu-west-1', 'bucket' => 'my-bucket', 'prefix' => 'backups', 'access_key_id' => 'AKIAEXAMPLE0000000000', 'secret_access_key' => 'an-example-secret-access-key']);

    $transport = restoreDatabaseRun($database, restoreDatabaseTransport(), key: 'backups/monoven/anvil-01/shop/shop-20261110023000.sql.gz');
    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("-o '/var/coresmith/backups/shop/.restore-20261110023000.sql.gz'")
        ->and($commands)->not->toContain('cp -p')
        ->and($database->fresh()->restore['state'])->toBe('done');
});

test('a failed safety backup stops before anything changes', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $storefront = restoreDatabaseApp($database, 'storefront');

    $transport = restoreDatabaseRun($database, restoreDatabaseTransport()->respondTo('mysqldump', 'mysqldump: Got error: 1045', 2), stop: [$storefront->id]);
    $commands = implode("\n", $transport->commands());

    expect($commands)->not->toContain('DROP DATABASE')
        ->and($commands)->not->toContain('systemctl stop')
        ->and($database->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => "Coresmith couldn't back up shop as it is now, so nothing changed. mysqldump: Got error: 1045"])
        ->and(Activity::query()->where('description', 'database_restore_failed')->exists())->toBeTrue();

    Notification::assertSentTo($database->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $notification): bool => $notification->steps == ['backing_up' => 'failed']);
});

test('a failed restore puts back the copy taken first and says so', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $storefront = restoreDatabaseApp($database, 'storefront');

    $transport = restoreDatabaseRun($database, restoreDatabaseTransport()->respondToSequence('gunzip -c', [['ERROR 1064 (42000) at line 12', 1], ['', 0]]), stop: [$storefront->id]);
    $dumps = collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'set -o pipefail; gunzip -c'))->values();

    expect($dumps)->toHaveCount(2)
        ->and($dumps[1])->toContain("'/var/coresmith/backups/shop/shop-20261111140000.sql.gz'")
        ->and($database->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => "Coresmith couldn't restore the backup from Nov 10, 02:30, so it put back the copy it took first. ERROR 1064 (42000) at line 12"])
        ->and($storefront->fresh()->power_state)->toBe(PowerState::Active);

    Notification::assertSentTo($database->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $notification): bool => $notification->steps == ['backing_up' => 'done', 'copying' => 'done', 'stopping' => 'done', 'restoring' => 'failed', 'starting' => 'done']);
});

test('an import that needs an extension PostgreSQL refuses gives the database back as it was', function () {
    Notification::fake();
    Exceptions::fake();
    $database = restoreDatabaseFixture(['type' => DatabaseType::Postgresql, 'port' => 5432, 'extensions' => ['citext', 'vector'], 'restore' => ['state' => 'running', 'stamp' => '20261110023000', 'import' => 'db.example.com']]);
    $transport = (new FakeSSHTransport)
        ->respondToSequence('CREATE TABLE|COPY', [["CREATE EXTENSION IF NOT EXISTS citext WITH SCHEMA public;\nCREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA extensions;\n", 0], ["CREATE EXTENSION IF NOT EXISTS citext WITH SCHEMA public;\n", 0]])
        ->respondTo("'extension' 'shop' 'vector'", "coresmith-extension: refused ERROR:  permission denied\n", 3)
        ->respondTo('mktemp', "/tmp/tmp.ReStOrE123\n")
        ->respondTo('stat -c %s', "2048\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    app()->call([new RestoreDatabase($database, '20261110023000', null, 2048, [], (string) $database->team->members()->first()?->getKey(), ['vector']), 'handle']);

    $loads = collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, "'load'"))->values();
    expect($loads)->toHaveCount(1)
        ->and($loads[0])->toContain('/var/coresmith/backups/shop/shop-20261111140000.sql.gz')
        ->and($database->fresh()->restore['error'])->toBe("Coresmith couldn't restore the data from db.example.com, so it put back the copy it took first. PostgreSQL didn't turn pgvector on. It said: permission denied")
        ->and($database->fresh()->extensions)->toBe(['citext']);
});

test('a restore whose safety copy also fails says where that copy is', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();

    restoreDatabaseRun($database, restoreDatabaseTransport()->respondTo('gunzip -c', 'ERROR 2002', 1));

    expect($database->fresh()->restore['error'])->toBe("Coresmith couldn't restore the backup from Nov 10, 02:30, or put back the copy it took first, so shop may be empty. Restore /var/coresmith/backups/shop/shop-20261111140000.sql.gz on anvil-01 by hand. ERROR 2002");
});

test('a restore whose app does not start again says so, in the email and in its steps', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $storefront = restoreDatabaseApp($database, 'storefront');

    restoreDatabaseRun($database, restoreDatabaseTransport()->respondTo('systemctl enable --now', 'Job for coresmith-app failed.', 1), stop: [$storefront->id]);

    Notification::assertSentTo($database->team->members()->first(), DatabaseRestoreNotification::class, function (DatabaseRestoreNotification $notification): bool {
        $mail = $notification->toMail(new User);

        return $notification->succeeded
            && $notification->steps['starting'] === 'failed'
            && $mail->viewData['trail']['tone'] === 'warning'
            && $mail->introLines === ['shop on anvil-01 now holds the backup from Nov 10, 02:30.', "At least one app didn't start again. Start it from its page."];
    });
});

test('a failed restore whose app does not start again says that too', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $storefront = restoreDatabaseApp($database, 'storefront');

    restoreDatabaseRun($database, restoreDatabaseTransport()->respondToSequence('gunzip -c', [['ERROR 1064 (42000) at line 12', 1], ['', 0]])->respondTo('systemctl enable --now', 'Job for coresmith-app failed.', 1), stop: [$storefront->id]);

    expect($database->fresh()->restore['error'])->toBe("Coresmith couldn't restore the backup from Nov 10, 02:30, so it put back the copy it took first. ERROR 1064 (42000) at line 12 At least one app didn't start again. Start it from its page.");
});

test('when one app will not stop, the ones already stopped start again and the email says both', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $second = restoreDatabaseApp($database, 'second');
    $second->forceFill(['slug' => 'second'])->save();
    $first = restoreDatabaseApp($database, 'first');

    restoreDatabaseRun($database, restoreDatabaseTransport()->respondTo("systemctl stop 'coresmith-app-second", 'Failed to stop', 1), stop: [$second->id, $first->id]);

    Notification::assertSentTo($database->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $notification): bool => $notification->steps == ['backing_up' => 'done', 'copying' => 'done', 'stopping' => 'failed', 'starting' => 'done']);
});

test('an app that was already stopped stays stopped', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $paused = restoreDatabaseApp($database, 'paused', PowerState::Stopped);

    $transport = restoreDatabaseRun($database, restoreDatabaseTransport(), stop: [$paused->id]);

    expect(implode("\n", $transport->commands()))->not->toContain('systemctl enable --now')
        ->and($paused->fresh()->power_state)->toBe(PowerState::Stopped);
});

test('an app on another server is never stopped', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $elsewhere = Application::factory()->for($database->team)->for(Server::factory()->for($database->team))->create(['power_state' => PowerState::Active, 'current_release' => '20261201-090000']);

    $transport = restoreDatabaseRun($database, restoreDatabaseTransport(), stop: [$elsewhere->id]);

    expect(implode("\n", $transport->commands()))->not->toContain('systemctl stop')
        ->and($elsewhere->fresh()->power_state)->toBe(PowerState::Active);
});

test('a database busy with another task fails at once', function () {
    Notification::fake();
    $database = restoreDatabaseFixture(['restore' => ['state' => 'failed', 'stamp' => '20261101023000', 'step' => 'starting']]);
    $database->credentialsLock()->get();

    $transport = restoreDatabaseRun($database, restoreDatabaseTransport());

    expect($transport->commands())->toBe([])
        ->and($database->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => 'Coresmith is still working on shop. Try again in a minute.']);

    Notification::assertSentTo($database->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $notification): bool => $notification->steps === []);
});

test('the team hears how it went', function () {
    Notification::fake();
    $database = restoreDatabaseFixture();
    $owner = $database->team->members()->first();

    restoreDatabaseRun($database, restoreDatabaseTransport());

    Notification::assertSentTo($owner, DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $notification): bool => $notification->succeeded && $notification->steps == ['backing_up' => 'done', 'copying' => 'done', 'restoring' => 'done']);
});

test('a restore that dies part-way says what may be left', function () {
    Notification::fake();
    $database = restoreDatabaseFixture(['restore' => ['state' => 'running', 'stamp' => '20261110023000', 'step' => 'starting', 'steps' => ['backing_up' => 'done', 'copying' => 'done', 'stopping' => 'done', 'restoring' => 'failed', 'starting' => 'running'], 'safety' => '20261111140000', 'error' => null]]);

    (new RestoreDatabase($database, '20261110023000', null, 2048, [], ''))->failed(new RuntimeException('timed out'));

    expect($database->fresh()->restore)->toMatchArray(['state' => 'failed', 'error' => 'The restore of shop stopped before it finished, so shop may be empty and apps Coresmith stopped may still be stopped. The copy Coresmith took first is the backup from Nov 11, 14:00.']);

    Notification::assertSentTo($database->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $notification): bool => $notification->steps == ['backing_up' => 'done', 'copying' => 'done', 'stopping' => 'done', 'restoring' => 'failed', 'starting' => 'failed']);
});

test('the restore job runs on the long queue and fits its supervisor', function () {
    $job = new RestoreDatabase(ManagedDatabase::factory()->make(), '20261110023000', null, 2048, [], '');

    expect($job->queue)->toBe('provisioning')
        ->and($job->timeout)->toBeLessThan((int) config('horizon.defaults.provisioning.timeout'))
        ->and($job->tries)->toBe(1);
});
