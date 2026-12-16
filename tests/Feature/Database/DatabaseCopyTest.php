<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Jobs\FillNewDatabase;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DatabaseRestoreNotification;
use App\Services\Database\MysqlDriver;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const COPY_STAMP = '20261214023100';

function copyDatabase(string $type = 'postgresql', array $attributes = []): ManagedDatabase
{
    $team = Team::factory()->create();

    return ManagedDatabase::factory()->for($team)
        ->for(Server::factory()->for($team)->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'meta' => ['installed_databases' => ['postgresql', 'mysql']]]))
        ->create(['name' => 'shop', 'db_user' => 'shop', 'type' => $type, 'port' => $type === 'mysql' ? 3306 : 5432, 'status' => ManagedDatabase::READY, 'extensions' => ['citext'], 'privilege_level' => 'extended', ...$attributes]);
}

function copyPerson(ManagedDatabase $database, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $database->team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function copyTransport(string $listed = "shop-20261214023100.sql.gz\t2048\n"): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo('find ', $listed)->respondTo('mktemp', "/tmp/tmp.CoPy123456\n");
}

function copyThrough(FakeSSHTransport $transport, callable $work): mixed
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        return $work();
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

function copyRun(ManagedDatabase $source, FakeSSHTransport $transport, ?string $key = null): ManagedDatabase
{
    $copy = ManagedDatabase::factory()->for($source->team)->for($source->server)->create(['name' => 'shop_copy', 'db_user' => 'shop_copy', 'type' => $source->type, 'port' => $source->port, 'status' => ManagedDatabase::CREATING, 'extensions' => ['citext'], 'restore' => ['state' => 'running', 'copy_of' => 'shop', 'stamp' => COPY_STAMP, 'step' => 'queued']]);

    copyThrough($transport, fn() => app()->call([new FillNewDatabase($copy, $source, COPY_STAMP, $key, 2048, (string) copyPerson($source)->id), 'handle']));

    return $copy->fresh();
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
    Notification::fake();
});

test('a backup becomes a new database beside the one it came from', function () {
    Queue::fake();
    $source = copyDatabase(attributes: ['project_id' => null]);
    $source->update(['project_id' => Project::factory()->for($source->team)->create()->id]);
    $owner = copyPerson($source);

    $response = copyThrough(copyTransport(), fn() => $this->actingAs($owner)->post(route('servers.databases.copy', [$source->server, $source]), ['stamp' => COPY_STAMP]));
    $copy = ManagedDatabase::query()->where('name', 'shop_copy')->sole();

    $response->assertRedirect(route('servers.databases.show', [$source->server, $copy]))->assertSessionHas('success', 'Creating shop_copy from the backup of Dec 14, 02:31.');

    expect($copy->only(['type', 'db_user', 'port', 'privilege_level', 'extensions', 'project_id', 'server_id', 'team_id', 'status']))->toEqual([...$source->only(['type', 'port', 'privilege_level', 'extensions', 'project_id', 'server_id', 'team_id']), 'db_user' => 'shop_copy', 'status' => ManagedDatabase::CREATING])
        ->and($copy->restoring())->toBeTrue()
        ->and(Activity::query()->where('description', 'database_copied')->sole()->properties->all())->toBe(['of' => 'shop', 'from' => COPY_STAMP]);

    Queue::assertPushed(FillNewDatabase::class, fn(FillNewDatabase $job): bool => $job->database->is($copy) && $job->source->is($source) && $job->key === null);
});

test('only someone who may restore it and create databases can, and only from a backup that is there', function () {
    Queue::fake();
    $source = copyDatabase();

    $this->actingAs(copyPerson($source, TeamRole::Member))->post(route('servers.databases.copy', [$source->server, $source]), ['stamp' => COPY_STAMP])->assertForbidden();

    $owner = copyPerson($source);
    copyThrough(copyTransport(''), fn() => $this->actingAs($owner)->post(route('servers.databases.copy', [$source->server, $source]), ['stamp' => COPY_STAMP])->assertSessionHas('error', "That backup isn't there anymore. Pick another one."));
    $this->actingAs($owner)->post(route('servers.databases.copy', [$source->server, $source]), ['stamp' => '../../etc'])->assertSessionHasErrors('stamp');

    expect(ManagedDatabase::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

test('a name too long for a MySQL user gets a short user of its own', function () {
    Queue::fake();
    $source = copyDatabase('mysql', ['name' => 'a_shop_with_quite_a_long_name']);

    copyThrough(copyTransport("a_shop_with_quite_a_long_name-20261214023100.sql.gz\t2048\n"), fn() => $this->actingAs(copyPerson($source))->post(route('servers.databases.copy', [$source->server, $source]), ['stamp' => COPY_STAMP]));

    $copy = ManagedDatabase::query()->whereKeyNot($source->id)->sole();

    expect($copy->name)->toBe('a_shop_with_quite_a_long_name_copy')
        ->and($copy->db_user)->toMatch('/^copy_[a-z0-9]{12}$/');
});

test('the new database is created, filled and ready, and the old one is only read', function () {
    $source = copyDatabase();
    $transport = copyTransport();
    $copy = copyRun($source, $transport);
    $commands = implode("\n", $transport->commands());

    expect($copy->status)->toBe(ManagedDatabase::READY)
        ->and($copy->db_password)->not->toBe($source->db_password)
        ->and($copy->restore)->toMatchArray(['state' => 'done', 'copy_of' => 'shop', 'error' => null])
        ->and($commands)->toContain('cp -p')
        ->toContain('/var/coresmith/backups/shop/shop-20261214023100.sql.gz')
        ->toContain('/var/coresmith/backups/shop_copy/.restore-20261214023100.sql.gz')
        ->toContain("'shop_copy' 'shop_copy'")
        ->not->toContain('DROP DATABASE IF EXISTS "shop";')
        ->and($transport->commands()[array_key_last($transport->commands())])->toContain('rm -f');

    Notification::assertSentTo($source->team->members()->first(), DatabaseRestoreNotification::class, fn(DatabaseRestoreNotification $notification): bool => $notification->succeeded && array_keys($notification->steps) === ['copying', 'restoring']);
});

test('a copy in S3 is fetched from there', function () {
    $source = copyDatabase();
    BackupDestination::factory()->for($source->team)->create();
    $transport = copyTransport()->respondTo('stat -c %s', "2048\n");

    expect(copyRun($source, $transport, 'acme/forge-01/shop/shop-20261214023100.sql.gz')->restore['state'])->toBe('done')
        ->and(implode("\n", $transport->commands()))->toContain('curl --fail')->not->toContain('cp -p');
});

test('what goes wrong is told, and the old database is never touched', function (FakeSSHTransport $transport, string $status, ?string $error) {
    $copy = copyRun(copyDatabase(), $transport);

    expect($copy->status)->toBe($status)
        ->and($copy->restore['state'])->toBe('failed')
        ->and($status === ManagedDatabase::FAILED ? $copy->creation_error : $copy->restore['error'])->toStartWith((string) $error)
        ->and($copy->restoring())->toBeFalse();
})->with([
    'no room' => [fn() => copyTransport()->respondTo('need=$(', "coresmith-backup-would-fill-disk\n"), ManagedDatabase::READY, "There isn't room on forge-01 for shop_copy: it would fill the disk past 85%. Delete shop_copy"],
    'a dump that does not load' => [fn() => copyTransport()->respondTo('gunzip -c /var', '')->respondTo('PGPASSFILE', 'ERROR: syntax error', 3), ManagedDatabase::READY, "Coresmith couldn't fill shop_copy with the backup from Dec 14, 02:31, so delete it and try again."],
    'a database that cannot be created' => [fn() => copyTransport()->respondTo('CREATE DATABASE', 'permission denied', 1), ManagedDatabase::FAILED, 'Check forge-01 is online, then delete this one and restore the backup again.'],
]);

test('a failed copy is deleted rather than tried again empty', function () {
    $source = copyDatabase();
    $owner = copyPerson($source);
    $copy = ManagedDatabase::factory()->for($source->team)->for($source->server)->create(['name' => 'shop_copy', 'type' => 'postgresql', 'status' => ManagedDatabase::FAILED, 'restore' => ['copy_of' => 'shop', 'state' => 'failed', 'stamp' => COPY_STAMP]]);
    $can = $this->actingAs($owner)->get(route('servers.databases.show', [$source->server, $copy]))->viewData('page')['props']['can'];

    expect($can['retry'])->toBeFalse()->and($can['delete'])->toBeTrue();
});

test('a MySQL copy loses the old owner from views and triggers, and keeps the data as it is', function () {
    $sql = "/*!50013 DEFINER=`shop`@`localhost` SQL SECURITY DEFINER */\nCREATE DEFINER=`shop`@`localhost` PROCEDURE `x`()\nINSERT INTO `notes` VALUES (1,'DEFINER=`shop`@`localhost`');\nINSERT INTO `notes` VALUES\n(2,'DEFINER=`shop`@`localhost`'),\n(3,'x');\n";
    $process = Process::input($sql)->run(['sed', '-E', MysqlDriver::WITHOUT_DEFINERS]);

    expect($process->output())->toBe("/*!50013  SQL SECURITY DEFINER */\nCREATE  PROCEDURE `x`()\nINSERT INTO `notes` VALUES (1,'DEFINER=`shop`@`localhost`');\nINSERT INTO `notes` VALUES\n(2,'DEFINER=`shop`@`localhost`'),\n(3,'x');\n")
        ->and((new MysqlDriver)->restore('shop_copy', '/tmp/a.sql.gz', '/tmp/c', true))->toContain('| sed -E ')
        ->and((new MysqlDriver)->restore('shop', '/tmp/a.sql.gz', '/tmp/c'))->not->toContain('sed');
});

test('a backup in S3 downloads straight from the bucket under its own name', function () {
    $database = copyDatabase();
    BackupDestination::factory()->for($database->team)->create(['bucket' => 'acme-backups', 'endpoint' => null, 'region' => 'eu-central-1', 'prefix' => null]);
    $database->update(['last_offsite_key' => 'acme/forge-01/shop/shop-20261214023100.sql.gz']);
    Http::fake(['*' => Http::response('<?xml version="1.0"?><ListBucketResult><Contents><Key>acme/forge-01/shop/shop-20261214023100.sql.gz</Key><Size>9663676416</Size></Contents><IsTruncated>false</IsTruncated></ListBucketResult>')]);

    $address = copyThrough(copyTransport(''), fn() => $this->actingAs(copyPerson($database))->get(route('servers.databases.backups.download', [$database->server, $database, COPY_STAMP])))->assertRedirect()->headers->get('Location');

    expect($address)->toContain('acme-backups')->toContain('shop-20261214023100.sql.gz')
        ->and(urldecode($address))->toContain('response-content-disposition=attachment; filename="shop-20261214023100.sql.gz"')
        ->and(Activity::query()->where('description', 'database_backup_downloaded')->count())->toBe(1);
});

test('a backup only on the server is passed on in pieces', function () {
    $database = copyDatabase();
    $transport = copyTransport("shop-20261214023100.sql.gz\t" . (9 * 1024 ** 2) . "\n")->respondTo('skip=0', 'first-')->respondTo('skip=1', 'second');

    $response = copyThrough($transport, function () use ($database) {
        $response = $this->actingAs(copyPerson($database))->get(route('servers.databases.backups.download', [$database->server, $database, COPY_STAMP]));
        expect($response->streamedContent())->toBe('first-second');

        return $response;
    });

    $response->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=shop-20261214023100.sql.gz')->assertHeader('Content-Length', (string) (9 * 1024 ** 2));
    expect(implode("\n", $transport->commands()))->toContain("dd if='/var/coresmith/backups/shop/shop-20261214023100.sql.gz' bs=8388608 skip=1 count=1");
});

test('a backup too big to pass on, or one that is gone, says what to do', function () {
    $database = copyDatabase();
    $owner = copyPerson($database);
    $ask = fn(string $listed) => copyThrough(copyTransport($listed), fn() => $this->actingAs($owner)->get(route('servers.databases.backups.download', [$database->server, $database, COPY_STAMP])));

    $ask("shop-20261214023100.sql.gz\t" . (600 * 1024 ** 2) . "\n")->assertSessionHas('error', "This backup is 600\u{00A0}MB, and Coresmith passes on up to 500\u{00A0}MB. Copy /var/coresmith/backups/shop/shop-20261214023100.sql.gz from forge-01 over SSH, or send backups to S3 and download it from there.");
    $ask('')->assertSessionHas('error', "That backup isn't there anymore. Pick another one.");
    copyThrough((new FakeSSHTransport)->refuseConnections(), fn() => $this->actingAs($owner)->get(route('servers.databases.backups.download', [$database->server, $database, COPY_STAMP])))
        ->assertSessionHas('error', "Coresmith couldn't reach forge-01 to list its backups. Check it's online, then try again.");
    $this->actingAs(copyPerson($database, TeamRole::Member))->get(route('servers.databases.backups.download', [$database->server, $database, COPY_STAMP]))->assertForbidden();

    expect(Activity::query()->where('description', 'database_backup_downloaded')->count())->toBe(0);
});
