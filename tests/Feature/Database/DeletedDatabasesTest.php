<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Jobs\FillNewDatabase;
use App\Jobs\GoBackInTime;
use App\Models\Application;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\Backup;
use App\Services\Database\BackupListing;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseHandOver;
use App\Services\Database\DeletedDatabases;
use App\Services\Database\History\HistoryBucket;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function deletedDbSetup(DatabaseType $type = DatabaseType::Postgresql, TeamRole $role = TeamRole::Owner, array $attributes = [], array $server = []): array
{
    $team = Team::factory()->create();
    $host = Server::factory()->for($team)->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', ...$server]);
    $database = ManagedDatabase::factory()->for($team)->for($host)->create([
        'type' => $type,
        'name' => 'shop',
        'db_user' => 'shop',
        'port' => match ($type) {
            DatabaseType::Redis => 6380,
            DatabaseType::Postgresql => 5432,
            default => 3306,
        },
        'status' => ManagedDatabase::READY,
        ...$attributes,
    ]);
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return [$host, $database, $user->fresh()];
}

function deletedDbThrough(FakeSSHTransport $transport, callable $work): mixed
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        return $work();
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

function deletedDbGone(Server $server, string $name, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server->team)->for($server)->create([
        'type' => DatabaseType::Postgresql,
        'name' => $name,
        'db_user' => $name,
        'port' => 5432,
        'status' => ManagedDatabase::READY,
        'dropped_at' => now()->subHour(),
        'backups_kept_until' => now()->addDays(7)->subHour(),
        'deleted_at' => now()->subHour(),
        'created_at' => '2026-11-01 00:00:00',
        ...$attributes,
    ]);
}

function deletedDbPerson(Server $server, TeamRole $role, bool $everything = true): User
{
    $user = User::factory()->create();
    $server->team->members()->attach($user, ['role' => $role->value, 'sees_everything' => $everything]);

    return $user->fresh();
}

function deletedDbListing(ManagedDatabase $database, ?string $serverError = null): void
{
    $stamps = $serverError === null ? ['20261222023000', '20261221023000'] : [];

    app(DatabaseBackups::class)->keep($database, new BackupListing(array_map(fn(string $stamp): Backup => new Backup($stamp, Backup::at($stamp), 2048, path: "/var/coresmith/backups/{$database->name}/{$database->name}-{$stamp}.sql.gz"), $stamps), $serverError, null));
}

function deletedDbHistory(Server $server, string $taken, string $until, array $attributes = []): DatabaseHistoryCopy
{
    $destination = BackupDestination::factory()->create(['team_id' => $server->team_id, 'endpoint' => 'https://s3.example.test', 'region' => 'eu-1', 'bucket' => 'acme', 'prefix' => 'coresmith', 'path_style' => true, 'access_key_id' => 'KEY', 'secret_access_key' => 'SECRET']);
    $server->team->unsetRelation('backupDestination');
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => '01kc0000000000000000000000', 'bucket' => HistoryBucket::mark($destination), 'folder' => 'coresmith/acme/forge-01/postgresql-history/01kc', 'segment_bytes' => 16_777_216, 'major' => 17, ...$attributes]);

    return $history->copies()->forceCreate(['id' => Str::lower((string) Str::ulid(CarbonImmutable::parse($taken, 'UTC'))), 'line' => $history->line, 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::DONE, 'major' => 17, 'starts_at' => '000000010000000000000003', 'sizes' => [536_870_912], 'bytes' => 536_870_912, 'data_bytes' => 2_000_000_000, 'taken_at' => CarbonImmutable::parse($taken, 'UTC'), 'covers_until' => CarbonImmutable::parse($until, 'UTC')]);
}

function deletedDbPage(ManagedDatabase $database, User $viewer): array
{
    return test()->actingAs($viewer)->get(route('servers.databases.show', [$database->server_id === null ? null : Server::withTrashed()->find($database->server_id), $database->name]))->assertOk()->viewData('page')['props'];
}

function deletedDbEngine(Server $server, string $version = '17.6'): Server
{
    $server->forceFill(['os_version' => '24.04', 'meta' => ['installed_databases' => ['postgresql']]])->save();
    DatabaseEngine::factory()->for($server)->create(['type' => DatabaseType::Postgresql, 'version' => $version]);

    return $server;
}

function deletedDbBucket(Server $server, int $deleteStatus = 204, bool $sticky = false, int $listStatus = 200): ArrayObject
{
    $deletes = new ArrayObject;
    $kept = new ArrayObject(['acme/forge-01/orders/orders-20261222023000.sql.gz', 'acme/forge-01/orders/orders-20261221023000.sql.gz']);
    BackupDestination::factory()->for($server->team)->create(['bucket' => 'acme-backups', 'endpoint' => null, 'region' => 'eu-central-1', 'prefix' => null]);
    Http::fake(function (HttpRequest $request) use ($deletes, $kept, $deleteStatus, $sticky, $listStatus) {
        if ($request->method() === 'DELETE') {
            $key = ltrim(urldecode((string) parse_url($request->url(), PHP_URL_PATH)), '/');
            $deletes[] = $key;
            $deleteStatus === 204 && !$sticky && $kept->exchangeArray(array_values(array_filter($kept->getArrayCopy(), fn(string $one): bool => !str_ends_with($key, $one))));

            return Http::response($deleteStatus === 204 ? '' : '<?xml version="1.0"?><Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>', $deleteStatus);
        }

        if ($listStatus !== 200) {
            return Http::response('<?xml version="1.0"?><Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>', $listStatus);
        }

        return Http::response('<?xml version="1.0"?><ListBucketResult>' . implode('', array_map(fn(string $key): string => "<Contents><Key>{$key}</Key><Size>2048</Size></Contents>", $kept->getArrayCopy())) . '<IsTruncated>false</IsTruncated></ListBucketResult>');
    });

    return $deletes;
}

function deletedDbForget(ManagedDatabase $database, User $viewer, FakeSSHTransport $transport, string $typed = 'orders'): TestResponse
{
    return deletedDbThrough($transport, fn() => test()->actingAs($viewer)->delete(route('servers.databases.backups.destroy', [$database->server, $database->name]), ['confirm' => $typed]));
}

function deletedDbOnServer(): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo('find ', "orders-20261222023000.sql.gz\t2048\norders-20261221023000.sql.gz\t2048\n");
}

function deletedDbRow(ManagedDatabase $database): ManagedDatabase
{
    return ManagedDatabase::withTrashed()->findOrFail($database->id);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-22 14:02:37'));
});

test('deleting a database keeps its backups for a week', function (DatabaseType $type) {
    [$server, $database, $owner] = deletedDbSetup($type, attributes: ['last_backup_at' => now()->subDay()]);
    $transport = (new FakeSSHTransport)->onCommand('DROP DATABASE', fn() => $this->travel(5)->seconds());

    deletedDbThrough($transport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'shop'])->assertSessionHas('success'));
    $deleted = deletedDbRow($database);

    expect($deleted->trashed())->toBeTrue()
        ->and($deleted->dropped_at?->toDateTimeString())->toBe('2026-12-22 14:02:37')
        ->and($deleted->deleted_at?->toDateTimeString())->toBe('2026-12-22 14:02:42')
        ->and($deleted->backups_kept_until?->toDateTimeString())->toBe('2026-12-29 14:02:42')
        ->and(app(DeletedDatabases::class)->open($deleted))->toBeTrue();
})->with(['PostgreSQL' => [DatabaseType::Postgresql], 'MySQL' => [DatabaseType::Mysql]]);

test('a drop the server refuses keeps nothing, because the database is still there', function () {
    [$server, $database, $owner] = deletedDbSetup();
    $transport = (new FakeSSHTransport)->respondTo('DROP DATABASE', 'ERROR: database "shop" is being accessed by other users', 1);

    deletedDbThrough($transport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'shop'])->assertSessionHas('error'));
    $kept = deletedDbRow($database);

    expect($kept->trashed())->toBeFalse()
        ->and($kept->dropped_at)->toBeNull()
        ->and($kept->backups_kept_until)->toBeNull();
});

test('a Redis database has no backups to keep', function () {
    [$server, $database, $owner] = deletedDbSetup(DatabaseType::Redis);

    deletedDbThrough(new FakeSSHTransport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'shop'])->assertSessionHas('success'));
    $deleted = deletedDbRow($database);

    expect($deleted->trashed())->toBeTrue()
        ->and($deleted->dropped_at)->toBeNull()
        ->and($deleted->backups_kept_until)->toBeNull()
        ->and(app(DeletedDatabases::class)->open($deleted))->toBeFalse();
});

test("Coresmith's own database stays on its server, so nothing is kept for it", function () {
    app()->instance(CoresmithDatabase::class, new CoresmithDatabase(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'coresmith', 'username' => 'coresmith']));
    [$server, $database, $owner] = deletedDbSetup(attributes: ['name' => 'coresmith', 'db_user' => 'coresmith'], server: ['status' => ServerStatus::Active, 'runs_coresmith' => true, 'ip_address' => '127.0.0.1']);
    $transport = new FakeSSHTransport;

    deletedDbThrough($transport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'coresmith'])->assertSessionHas('success'));
    $deleted = deletedDbRow($database);

    expect($deleted->trashed())->toBeTrue()
        ->and(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'DROP')))->toBe([])
        ->and($deleted->dropped_at)->toBeNull()
        ->and($deleted->backups_kept_until)->toBeNull();
});

test("databases deleted before this, or past their week, aren't open", function () {
    [, $old] = deletedDbSetup();
    $old->delete();
    [, $past] = deletedDbSetup(attributes: ['name' => 'shop_past', 'db_user' => 'shop_past', 'dropped_at' => now()->subDays(8), 'backups_kept_until' => now()->subDay()]);
    $past->delete();
    [, $live] = deletedDbSetup(attributes: ['name' => 'shop_live', 'db_user' => 'shop_live', 'backups_kept_until' => now()->addDay()]);
    $deleted = app(DeletedDatabases::class);

    expect($deleted->open(deletedDbRow($old)))->toBeFalse()
        ->and($deleted->open(deletedDbRow($past)))->toBeFalse()
        ->and($deleted->open($live))->toBeFalse();
});

test('the Databases tab lists deleted databases inside their week, newest first', function () {
    [$server, , $owner] = deletedDbSetup();
    deletedDbGone($server, 'orders', ['deleted_at' => now()->subDays(2), 'backups_kept_until' => now()->addDays(5)]);
    deletedDbGone($server, 'invoices');
    deletedDbGone($server, 'expired', ['deleted_at' => now()->subDays(8), 'backups_kept_until' => now()->subDay()]);
    deletedDbGone($server, 'ancient', ['deleted_at' => now()->subMonth(), 'dropped_at' => null, 'backups_kept_until' => null]);

    $this->actingAs($owner)->get(route('servers.databases.index', $server))
        ->assertInertia(fn(Assert $page) => $page->component('servers/Databases')
            ->has('deleted', 2)
            ->where('deleted.0.name', 'invoices')
            ->where('deleted.0.type', 'postgresql')
            ->where('deleted.0.deleted_on', 'Dec 22')
            ->where('deleted.0.kept_until', 'Dec 29')
            ->where('deleted.0.href', route('servers.databases.show', [$server, 'invoices']))
            ->where('deleted.1.name', 'orders')
            ->where('deleted.1.deleted_on', 'Dec 20')
            ->where('deleted_pages.total', 2));
});

test('deleted databases page on their own', function () {
    [$server, , $owner] = deletedDbSetup();
    foreach (range(1, 11) as $n) {
        deletedDbGone($server, "gone_{$n}", ['deleted_at' => now()->subMinutes($n)]);
    }

    $this->actingAs($owner)->get(route('servers.databases.index', $server))
        ->assertInertia(fn(Assert $page) => $page->has('deleted', 10)->where('deleted.0.name', 'gone_1')->where('deleted_pages.last', 2)->has('databases', 1));
    $this->actingAs($owner)->get(route('servers.databases.index', [$server, 'deleted_page' => 2]))
        ->assertInertia(fn(Assert $page) => $page->has('deleted', 1)->where('deleted.0.name', 'gone_11')->where('deleted_pages.current', 2));
});

test('the list follows who may bring a database back, as the live list follows who may see one', function () {
    [$server, $live, $owner] = deletedDbSetup();
    $developer = deletedDbPerson($server, TeamRole::Developer);
    app(TeamAccess::class)->sync($server->team, $developer, false, [$server->id], []);
    deletedDbGone($server, 'theirs', ['created_by' => $developer->id, 'deleted_at' => now()->subHours(2)]);
    deletedDbGone($server, 'others');
    $narrowed = deletedDbPerson($server, TeamRole::Admin, everything: false);
    app(TeamAccess::class)->sync($server->team, $narrowed, false, [$server->id], []);
    $oneDatabase = deletedDbPerson($server, TeamRole::Admin, everything: false);
    app(TeamAccess::class)->sync($server->team, $oneDatabase, false, [], [], databaseIds: [$live->id]);
    $seen = fn(User $user): array => array_column($this->actingAs($user)->get(route('servers.databases.index', $server))->viewData('page')['props']['deleted'], 'name');

    expect($seen($owner))->toBe(['others', 'theirs'])
        ->and($seen(deletedDbPerson($server, TeamRole::Admin)))->toBe(['others'])
        ->and($seen($developer))->toBe(['theirs'])
        ->and($seen($narrowed))->toBe(['others'])
        ->and($seen(deletedDbPerson($server, TeamRole::Member)))->toBe([]);
    $this->actingAs($oneDatabase)->get(route('servers.databases.index', $server))->assertNotFound();
});

test('an open deleted database has a page at its old address', function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders', ['dropped_at' => '2026-12-22 13:01:30', 'deleted_at' => '2026-12-22 13:01:31', 'backups_kept_until' => '2026-12-29 13:01:31']);
    activity()->performedOn($orders)->causedBy($owner)->log('database_deleted');
    deletedDbListing($orders);

    $this->actingAs($owner)->get(route('servers.databases.show', [$server, 'orders']))
        ->assertOk()
        ->assertInertia(fn(Assert $page) => $page->component('databases/Deleted')
            ->where('server.name', 'forge-01')
            ->where('server.href', route('servers.databases.index', $server))
            ->where('database.name', 'orders')
            ->where('database.type', 'postgresql')
            ->where('database.deleted_on', 'Dec 22, 13:01')
            ->where('database.deleted_by', $owner->name)
            ->where('database.kept_until', 'Dec 29')
            ->where('backups.rows.0.stamp', '20261222023000')
            ->where('backups.rows.1.stamp', '20261221023000')
            ->where('moment', null)
            ->where('restore_places.0.id', $server->id)
            ->where('can.forget', true));
});

test("a deleted database's page is gone after its week, for a trashed server, and for people who can't bring it back", function () {
    [$server, , $owner] = deletedDbSetup();
    $developer = deletedDbPerson($server, TeamRole::Developer);
    app(TeamAccess::class)->sync($server->team, $developer, false, [$server->id], []);
    deletedDbGone($server, 'orders');
    deletedDbGone($server, 'expired', ['backups_kept_until' => now()->subMinute()]);
    deletedDbGone($server, 'ancient', ['dropped_at' => null, 'backups_kept_until' => null]);
    $open = fn(User $user, string $name) => $this->actingAs($user)->get(route('servers.databases.show', [$server, $name]));

    $open($owner, 'expired')->assertNotFound();
    $open($owner, 'ancient')->assertNotFound();
    $open($developer, 'orders')->assertNotFound();
    $open(deletedDbPerson($server, TeamRole::Member), 'orders')->assertNotFound();
    $open($owner, 'orders')->assertOk();
    $server->delete();
    $this->actingAs($owner)->get(route('servers.databases.show', [Server::withTrashed()->find($server->id), 'orders']))->assertNotFound();
});

test('the moment just before the delete is offered when the bucket has it', function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders', ['dropped_at' => '2026-12-22 13:01:30', 'deleted_at' => '2026-12-22 13:01:31']);
    deletedDbHistory($server, '2026-12-21 00:00:00', '2026-12-22 14:00:00');
    deletedDbListing($orders);

    $props = deletedDbPage($orders, $owner);

    expect($props['moment'])->toBe(['at' => '2026-12-22T13:01:29', 'when' => 'Dec 22, 13:01:29'])
        ->and(array_column($props['moment_places'], 'id'))->toContain($server->id);
});

test('the moment is on its way when the newest kept moment is older than the delete', function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders', ['dropped_at' => '2026-12-22 14:02:20', 'deleted_at' => '2026-12-22 14:02:21']);
    deletedDbHistory($server, '2026-12-21 00:00:00', '2026-12-22 14:01:00');
    deletedDbListing($orders);

    expect(deletedDbPage($orders, $owner)['moment'])->toBe(['soon' => true]);
});

test('no moment for a test copy or one made in the same second, even when the bucket has the moment', function () {
    [$server, , $owner] = deletedDbSetup();
    deletedDbHistory($server, '2026-12-21 00:00:00', '2026-12-22 14:00:00');
    $plain = deletedDbGone($server, 'plain', ['dropped_at' => '2026-12-22 13:01:30']);
    $copy = deletedDbGone($server, 'orders_test', ['dropped_at' => '2026-12-22 13:01:30', 'branch' => ['of' => (string) Str::ulid()]]);
    $quick = deletedDbGone($server, 'quick', ['dropped_at' => '2026-12-22 13:01:30', 'created_at' => '2026-12-22 13:01:30']);
    foreach ([$plain, $copy, $quick] as $database) {
        deletedDbListing($database);
    }

    expect(deletedDbPage($plain, $owner)['moment'])->toBe(['at' => '2026-12-22T13:01:29', 'when' => 'Dec 22, 13:01:29'])
        ->and(deletedDbPage($copy, $owner)['moment'])->toBeNull()
        ->and(deletedDbPage($quick, $owner)['moment'])->toBeNull();
});

test('no moment without history, or when the history starts after the delete', function () {
    [$server, , $owner] = deletedDbSetup();
    $plain = deletedDbGone($server, 'plain', ['dropped_at' => '2026-12-22 13:01:30']);
    deletedDbListing($plain);

    expect(deletedDbPage($plain, $owner)['moment'])->toBeNull();
    deletedDbHistory($server, '2026-12-22 13:30:00', '2026-12-22 14:00:00');
    expect(deletedDbPage($plain, $owner)['moment'])->toBeNull();
});

test("the page still opens when the server doesn't answer", function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders');
    deletedDbListing($orders, "Coresmith couldn't reach forge-01 to list its backups.");

    expect(deletedDbPage($orders, $owner)['backups']['server_error'])->toBe("Coresmith couldn't reach forge-01 to list its backups.");
});

test('a backup of a deleted database becomes a new one', function () {
    Queue::fake();
    [$server, , $owner] = deletedDbSetup();
    deletedDbEngine($server);
    $orders = deletedDbGone($server, 'orders');
    $transport = (new FakeSSHTransport)->respondTo('find ', "orders-20261222023000.sql.gz\t2048\n");

    $response = deletedDbThrough($transport, fn() => $this->actingAs($owner)->post(route('servers.databases.copy', [$server, 'orders']), ['stamp' => '20261222023000']));
    $copy = ManagedDatabase::query()->where('name', 'orders_copy')->sole();

    $response->assertRedirect(route('servers.databases.show', [$server, $copy]))->assertSessionHas('success', 'Creating orders_copy from the backup of Dec 22, 02:30.');
    expect($copy->restore)->toMatchArray(['copy_of' => 'orders', 'of' => $orders->id]);
    Queue::assertPushed(FillNewDatabase::class, fn(FillNewDatabase $job): bool => $job->source->is($orders) && $job->database->is($copy) && $job->key === null);
});

test("a deleted database's copy in the bucket can come back on another server", function () {
    Queue::fake();
    [$server, , $owner] = deletedDbSetup();
    deletedDbEngine($server, '18.7');
    $other = deletedDbEngine(Server::factory()->for($server->team)->active()->create(['name' => 'forge-02', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu']), '18.7');
    deletedDbGone($server, 'orders', ['last_offsite_key' => 'acme/forge-01/orders/orders-20261222023000.sql.gz']);
    BackupDestination::factory()->for($server->team)->create(['bucket' => 'acme-backups', 'endpoint' => null, 'region' => 'eu-central-1', 'prefix' => null]);
    Http::fake(['*' => Http::response('<?xml version="1.0"?><ListBucketResult><Contents><Key>acme/forge-01/orders/orders-20261222023000.sql.gz</Key><Size>2048</Size></Contents><IsTruncated>false</IsTruncated></ListBucketResult>')]);

    $response = deletedDbThrough((new FakeSSHTransport)->refuseConnections(), fn() => $this->actingAs($owner)->post(route('servers.databases.copy', [$server, 'orders']), ['stamp' => '20261222023000', 'on' => $other->id]));
    $copy = ManagedDatabase::query()->where('name', 'orders_copy')->sole();

    $response->assertRedirect(route('servers.databases.show', [$other, $copy]));
    expect($copy->server_id)->toBe($other->id);
    Queue::assertPushed(FillNewDatabase::class, fn(FillNewDatabase $job): bool => $job->key === 'acme/forge-01/orders/orders-20261222023000.sql.gz');
});

test('a deleted database comes back as it was just before the delete', function () {
    Queue::fake();
    [$server, , $owner] = deletedDbSetup();
    deletedDbEngine($server);
    $orders = deletedDbGone($server, 'orders', ['dropped_at' => '2026-12-22 13:01:30', 'deleted_at' => '2026-12-22 13:01:31']);
    deletedDbHistory($server, '2026-12-21 00:00:00', '2026-12-22 14:00:00');

    $this->actingAs($owner)->post(route('servers.databases.back', [$server, 'orders']), ['moment' => '2026-12-22T13:01:29'])->assertSessionHasNoErrors()->assertSessionHas('success');
    $back = ManagedDatabase::query()->where('name', 'orders_back')->sole();

    expect($back->restore)->toMatchArray(['copy_of' => 'orders', 'of' => $orders->id, 'back' => true, 'stamp' => '20261222130129']);
    Queue::assertPushed(GoBackInTime::class, fn(GoBackInTime $job): bool => $job->database->is($back));
});

test('nothing comes back from after the drop', function (string $moment) {
    Queue::fake();
    [$server, , $owner] = deletedDbSetup();
    deletedDbEngine($server);
    deletedDbGone($server, 'orders', ['dropped_at' => '2026-12-22 13:01:30', 'deleted_at' => '2026-12-22 13:01:31']);
    deletedDbHistory($server, '2026-12-21 00:00:00', '2026-12-22 14:00:00');

    $this->actingAs($owner)->post(route('servers.databases.back', [$server, 'orders']), ['moment' => $moment])
        ->assertSessionHasErrors(['moment' => 'orders was deleted at Dec 22, 13:01:30 UTC. Pick a moment before that.']);
    Queue::assertNothingPushed();
})->with(['the second it was dropped' => ['2026-12-22T13:01:30'], 'after' => ['2026-12-22T13:05']]);

test('past its week, a deleted database comes back from nothing', function () {
    Queue::fake();
    [$server, , $owner] = deletedDbSetup();
    deletedDbEngine($server);
    deletedDbGone($server, 'expired', ['dropped_at' => '2026-12-14 13:01:30', 'deleted_at' => '2026-12-14 13:01:31', 'backups_kept_until' => now()->subMinute()]);
    deletedDbHistory($server, '2026-12-14 00:00:00', '2026-12-22 14:00:00');
    $transport = (new FakeSSHTransport)->respondTo('find ', "expired-20261214023000.sql.gz\t2048\n");

    deletedDbThrough($transport, fn() => $this->actingAs($owner)->post(route('servers.databases.copy', [$server, 'expired']), ['stamp' => '20261214023000'])->assertNotFound());
    $this->actingAs($owner)->post(route('servers.databases.back', [$server, 'expired']), ['moment' => '2026-12-14T13:01:29'])->assertNotFound();
    Queue::assertNothingPushed();
});

test("the new database offers to switch the deleted one's apps", function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders');
    Application::factory()->for($server->team)->for($server)->create(['name' => 'storefront'])->databases()->attach($orders->id);
    $copy = ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'orders_copy', 'db_user' => 'orders_copy', 'port' => 5432, 'status' => ManagedDatabase::READY, 'restore' => ['state' => 'done', 'of' => $orders->id, 'copy_of' => 'orders', 'stamp' => '20261222023000']]);

    expect(array_column(app(DatabaseHandOver::class)->present($owner, $copy), 'name'))->toBe(['storefront']);
});

test("deleting a deleted database's backups clears the server and the bucket", function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders', ['last_offsite_key' => 'acme/forge-01/orders/orders-20261222023000.sql.gz']);
    $deletes = deletedDbBucket($server);
    $transport = deletedDbOnServer();

    deletedDbForget($orders, $owner, $transport)
        ->assertRedirect(route('servers.databases.index', $server))
        ->assertSessionHas('success', 'Deleted the backups of orders.');

    expect($transport->commands())->toContain("rm -rf '/var/coresmith/backups/orders'")
        ->and(collect($deletes->getArrayCopy())->map(fn(string $path): string => basename($path))->sort()->values()->all())->toBe(['orders-20261221023000.sql.gz', 'orders-20261222023000.sql.gz'])
        ->and(deletedDbRow($orders)->backups_kept_until)->toBeNull()
        ->and(Activity::query()->where('description', 'database_backups_deleted')->sole()->subject_id)->toBe($orders->id);
});

test('it refuses when the server, the bucket or a running copy is in the way', function (Closure $arrange, string $said) {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders', ['last_offsite_key' => 'acme/forge-01/orders/orders-20261222023000.sql.gz']);
    $transport = $arrange($server, $orders);

    deletedDbForget($orders, $owner, $transport)->assertSessionHas('error', $said);

    expect(deletedDbRow($orders)->backups_kept_until)->not->toBeNull();
})->with([
    'the server is down' => [fn(Server $server): FakeSSHTransport => (new FakeSSHTransport)->refuseConnections(), "Coresmith couldn't reach forge-01, so the backups of orders are still there. Try again once it's online."],
    'the folder stays' => [fn(Server $server): FakeSSHTransport => deletedDbOnServer()->respondTo('rm -rf', 'rm: cannot remove: Read-only file system', 1), "Coresmith couldn't delete the backups of orders on forge-01. Check it's online, then try again."],
    'the bucket refuses' => [function (Server $server): FakeSSHTransport {
        deletedDbBucket($server, 403);

        return deletedDbOnServer();
    }, "The bucket didn't let Coresmith delete the copies of orders. Allow its access key s3:DeleteObject, then try again."],
    'a copy is filling' => [function (Server $server, ManagedDatabase $orders): FakeSSHTransport {
        ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'orders_copy', 'db_user' => 'orders_copy', 'port' => 5432, 'status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'of' => $orders->id, 'copy_of' => 'orders', 'stamp' => '20261222023000']]);

        return deletedDbOnServer();
    }, "Coresmith is still making orders_copy from orders. Delete the backups once that's done."],
]);

test('only people who could delete it can delete its backups, and only with its name typed', function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders');

    deletedDbForget($orders, deletedDbPerson($server, TeamRole::Member), deletedDbOnServer())->assertForbidden();
    deletedDbForget($orders, $owner, deletedDbOnServer(), 'ORDERS')->assertSessionHasErrors(['confirm' => 'Type orders exactly to confirm.']);

    expect(deletedDbRow($orders)->backups_kept_until)->not->toBeNull();
});

test('afterwards its page and its routes are gone', function () {
    Queue::fake();
    [$server, , $owner] = deletedDbSetup();
    deletedDbEngine($server);
    $orders = deletedDbGone($server, 'orders');
    deletedDbForget($orders, $owner, deletedDbOnServer())->assertSessionHas('success');

    $this->actingAs($owner)->get(route('servers.databases.show', [$server, 'orders']))->assertNotFound();
    deletedDbThrough(deletedDbOnServer(), fn() => $this->actingAs($owner)->post(route('servers.databases.copy', [$server, 'orders']), ['stamp' => '20261222023000'])->assertNotFound());
    deletedDbForget($orders, $owner, deletedDbOnServer())->assertNotFound();
    $this->actingAs($owner)->post(route('servers.databases.back', [$server, 'orders']), ['moment' => '2026-12-22T12:00:00'])->assertNotFound();
});

test('by id, the page and every action refuse a database past its week or on a removed server', function () {
    Queue::fake();
    [$server, , $owner] = deletedDbSetup();
    deletedDbEngine($server);
    $expired = deletedDbGone($server, 'expired', ['backups_kept_until' => now()->subMinute()]);
    $orders = deletedDbGone($server, 'orders');
    $calls = fn(ManagedDatabase $database, Server $at): array => [
        'page' => fn(): TestResponse => $this->actingAs($owner)->get(route('servers.databases.show', [$at, $database->id])),
        'download' => fn(): TestResponse => $this->actingAs($owner)->get(route('servers.databases.backups.download', [$at, $database->id, '20261222023000'])),
        'copy' => fn(): TestResponse => $this->actingAs($owner)->post(route('servers.databases.copy', [$at, $database->id]), ['stamp' => '20261222023000']),
        'back' => fn(): TestResponse => $this->actingAs($owner)->post(route('servers.databases.back', [$at, $database->id]), ['moment' => '2026-12-22T13:00:00']),
        'delete' => fn(): TestResponse => $this->actingAs($owner)->delete(route('servers.databases.backups.destroy', [$at, $database->id]), ['confirm' => (string) $database->name]),
    ];

    deletedDbThrough(deletedDbOnServer(), function () use ($calls, $expired, $server) {
        foreach ($calls($expired, $server) as $call) {
            $call()->assertNotFound();
        }
    });
    $server->delete();
    deletedDbThrough(deletedDbOnServer(), function () use ($calls, $orders, $server) {
        foreach ($calls($orders, Server::withTrashed()->findOrFail($server->id)) as $call) {
            $call()->assertNotFound();
        }
    });

    Queue::assertNothingPushed();
    expect(deletedDbRow($orders)->backups_kept_until)->not->toBeNull();
});

test("a deleted database's backup downloads during its week", function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders', ['last_offsite_key' => 'acme/forge-01/orders/orders-20261222023000.sql.gz']);
    deletedDbBucket($server);

    $response = deletedDbThrough((new FakeSSHTransport)->refuseConnections(), fn() => $this->actingAs($owner)->get(route('servers.databases.backups.download', [$server, $orders->id, '20261222023000'])));

    $response->assertRedirect();
    expect((string) $response->headers->get('Location'))->toContain('orders-20261222023000.sql.gz');
});

test('delete-now refuses when listing the bucket fails, and leaves the server alone', function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders', ['last_offsite_key' => 'acme/forge-01/orders/orders-20261222023000.sql.gz']);
    $deletes = deletedDbBucket($server, listStatus: 403);
    $transport = deletedDbOnServer();

    $response = deletedDbForget($orders, $owner, $transport);

    expect($response->isRedirect(route('servers.databases.index', $server)))->toBeFalse()
        ->and((string) session('error'))->toStartWith("Coresmith couldn't list the copies in S3.")
        ->and(session('success'))->toBeNull()
        ->and(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'rm -rf')))->toBe([])
        ->and($deletes->count())->toBe(0)
        ->and(deletedDbRow($orders)->backups_kept_until)->not->toBeNull();
});

test('it says so when copies are still in the bucket after deleting', function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders', ['last_offsite_key' => 'acme/forge-01/orders/orders-20261222023000.sql.gz']);
    $deletes = deletedDbBucket($server, sticky: true);

    deletedDbForget($orders, $owner, deletedDbOnServer())->assertSessionHas('error', 'Some copies of orders are still in your bucket. Try again to delete the rest.');

    expect($deletes->count())->toBe(2)
        ->and(deletedDbRow($orders)->backups_kept_until)->not->toBeNull();
});

test('a deleted database whose name a live database on its server now holds stays closed', function () {
    Queue::fake();
    [$server, , $owner] = deletedDbSetup();
    deletedDbEngine($server);
    $orders = deletedDbGone($server, 'orders', ['last_offsite_key' => 'acme/forge-01/orders/orders-20261222023000.sql.gz']);
    ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'orders', 'db_user' => 'orders_back', 'port' => 5432, 'status' => ManagedDatabase::READY]);
    $deletes = deletedDbBucket($server);

    $this->actingAs($owner)->get(route('servers.databases.index', $server))->assertInertia(fn(Assert $page) => $page->where('deleted', []));
    $this->actingAs($owner)->get(route('servers.databases.show', [$server, $orders->id]))->assertNotFound();
    deletedDbThrough(deletedDbOnServer(), fn() => $this->actingAs($owner)->delete(route('servers.databases.backups.destroy', [$server, $orders->id]), ['confirm' => 'orders'])->assertNotFound());

    expect($deletes->count())->toBe(0);
});

test('a second delete under a name that is still kept opens no week of its own', function () {
    [$server, , $owner] = deletedDbSetup();
    deletedDbGone($server, 'orders');
    $again = ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'orders', 'db_user' => 'orders_two', 'port' => 5432, 'status' => ManagedDatabase::READY, 'last_backup_at' => now()->subDay()]);

    deletedDbThrough(new FakeSSHTransport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $again]), ['confirm' => 'orders'])->assertSessionHas('success', 'Deleted orders and its user from forge-01.'));

    expect(deletedDbRow($again)->backups_kept_until)->toBeNull();
});

test('a database with nothing to bring back opens no week, and the confirmation promises none', function (array $attributes) {
    [$server, $database, $owner] = deletedDbSetup(attributes: $attributes);

    deletedDbThrough(new FakeSSHTransport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'shop'])->assertSessionHas('success', 'Deleted shop and its user from forge-01.'));

    expect(deletedDbRow($database)->backups_kept_until)->toBeNull();
})->with([
    'never backed up' => [[]],
    'never made' => [['status' => ManagedDatabase::FAILED, 'last_backup_at' => '2026-12-21 02:30:00']],
]);

test('a database the server keeps every change of opens a week without a backup', function () {
    [$server, $database, $owner] = deletedDbSetup();
    deletedDbHistory($server, '2026-12-21 00:00:00', '2026-12-22 14:00:00');

    deletedDbThrough(new FakeSSHTransport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'shop'])->assertSessionHas('success', 'Deleted shop and its user from forge-01. You can bring it back until Dec 29.'));

    expect(deletedDbRow($database)->backups_kept_until)->not->toBeNull();
});

test('the delete dialog knows whether a delete keeps anything', function () {
    [$server, $plain, $owner] = deletedDbSetup();
    $backedUp = ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'ledger', 'db_user' => 'ledger', 'port' => 5432, 'status' => ManagedDatabase::READY, 'last_backup_at' => now()->subDay()]);
    $afterDelete = fn(ManagedDatabase $database): array => $this->actingAs($owner)->get(route('servers.databases.show', [$server, $database]))->viewData('page')['props']['after_delete'];

    expect($afterDelete($plain))->toBe(['keeps' => false, 'own' => false])
        ->and($afterDelete($backedUp))->toBe(['keeps' => true, 'own' => false]);
});

test('the moment stops being on its way a quarter of an hour after the delete', function () {
    [$server, , $owner] = deletedDbSetup();
    $orders = deletedDbGone($server, 'orders', ['dropped_at' => now()->subMinutes(20), 'deleted_at' => now()->subMinutes(20)]);
    deletedDbHistory($server, '2026-12-21 00:00:00', now()->subMinutes(30)->toDateTimeString());
    deletedDbListing($orders);

    expect(deletedDbPage($orders, $owner)['moment'])->toBeNull();
});

test('a deleted test copy is listed and comes back from a backup', function () {
    Queue::fake();
    [$server, , $owner] = deletedDbSetup();
    deletedDbEngine($server);
    deletedDbGone($server, 'orders_test', ['branch' => ['of' => (string) Str::ulid()]]);

    $this->actingAs($owner)->get(route('servers.databases.index', $server))->assertInertia(fn(Assert $page) => $page->where('deleted.0.name', 'orders_test'));
    deletedDbThrough((new FakeSSHTransport)->respondTo('find ', "orders_test-20261222023000.sql.gz\t2048\n"), fn() => $this->actingAs($owner)->post(route('servers.databases.copy', [$server, 'orders_test']), ['stamp' => '20261222023000'])->assertSessionHas('success'));

    Queue::assertPushed(FillNewDatabase::class);
});
