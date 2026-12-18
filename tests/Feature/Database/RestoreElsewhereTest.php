<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\CreateDatabase;
use App\Jobs\FillNewDatabase;
use App\Jobs\GoBackInTime;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\DatabaseManager;
use App\Services\Database\History\HistoryBucket;
use App\Services\Database\RestorePlaces;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeSSHTransport;

const ELSEWHERE_STAMP = '20261214023100';

const ELSEWHERE_KEY = 'acme/forge-01/shop/shop-20261214023100.sql.gz';

function elsewhereServer(Team $team, string $name, array $attributes = []): Server
{
    return Server::factory()->for($team)->active()->create(['name' => $name, 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'os_version' => '24.04', 'meta' => [], ...$attributes]);
}

function elsewhereRuns(Server $server, string $version, DatabaseType $type = DatabaseType::Postgresql): Server
{
    $server->forceFill(['meta' => ['installed_databases' => [$type->value]]])->save();
    DatabaseEngine::factory()->for($server)->create(['type' => $type, 'version' => $version]);

    return $server;
}

function elsewherePerson(Team $team, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    return $user->fresh();
}

function elsewhereBucket(Team $team): void
{
    BackupDestination::factory()->for($team)->create(['bucket' => 'acme-backups', 'endpoint' => null, 'region' => 'eu-central-1', 'prefix' => null]);
    Http::fake(['*' => Http::response('<?xml version="1.0"?><ListBucketResult><Contents><Key>' . ELSEWHERE_KEY . '</Key><Size>2048</Size></Contents><IsTruncated>false</IsTruncated></ListBucketResult>')]);
}

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
    $this->team = Team::factory()->create();
    $this->home = elsewhereRuns(elsewhereServer($this->team, 'forge-01'), '18.7');
    $this->shop = ManagedDatabase::factory()->postgres()->for($this->home)->for($this->team)->create(['name' => 'shop', 'db_user' => 'shop', 'db_password' => 'S3cretPassw0rd', 'host' => '127.0.0.1', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, 'last_offsite_key' => ELSEWHERE_KEY]);
    $this->owner = elsewherePerson($this->team);
    $this->ssh = [];
    SSHConnectionManager::createTransportUsing(fn(Server $server): FakeSSHTransport => $this->ssh[$server->name] ??= (new FakeSSHTransport)->respondTo('mktemp', "/tmp/tmp.CoPy123456\n"));
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('every server of the team says whether the copy can go there', function () {
    elsewhereServer($this->team, 'a-empty');
    elsewhereRuns(elsewhereServer($this->team, 'b-newer'), '19.1');
    elsewhereRuns(elsewhereServer($this->team, 'c-older'), '16.9');
    elsewhereServer($this->team, 'd-down', ['unreachable_since' => now()]);
    $holds = elsewhereServer($this->team, 'e-replica');
    DatabaseReplica::factory()->create(['server_id' => $this->home->id, 'replica_server_id' => $holds->id]);
    elsewhereServer($this->team, 'f-old-system', ['os_name' => 'freebsd', 'os_version' => '14']);
    elsewhereServer(Team::factory()->create(), 'someone-elses');
    $places = fn(bool $exact): array => array_column(app(RestorePlaces::class)->for($this->owner, $this->shop->fresh(), $exact ? [18] : null), 'reason', 'name');

    expect($places(false))->toBe([
        'forge-01' => null,
        'a-empty' => null,
        'b-newer' => null,
        'f-old-system' => null,
        'c-older' => 'has PostgreSQL 16, and this needs 18 or newer',
        'd-down' => "isn't answering",
        'e-replica' => 'holds the replica of PostgreSQL on forge-01',
    ])->and($places(true))->toMatchArray(['a-empty' => null, 'b-newer' => 'has PostgreSQL 19, and this needs 18', 'c-older' => 'has PostgreSQL 16, and this needs 18']);

    $this->home->forceFill(['unreachable_since' => now()])->save();
    expect(array_key_first($places(false)))->toBe('forge-01')->and($places(false)['forge-01'])->toBe("isn't answering");
});

test('MySQL and MariaDB stay apart, and going back in time needs the same version or the one it upgrades to', function () {
    $home = elsewhereRuns(elsewhereServer($this->team, 'my-01'), '8.0.43', DatabaseType::Mysql);
    elsewhereRuns(elsewhereServer($this->team, 'my-02'), '8.0.44', DatabaseType::Mysql);
    elsewhereRuns(elsewhereServer($this->team, 'my-03'), '8.4.7', DatabaseType::Mysql);
    elsewhereRuns(elsewhereServer($this->team, 'my-04', ['os_name' => 'debian', 'os_version' => '13']), '11.8.3', DatabaseType::Mysql);
    $database = ManagedDatabase::factory()->for($home)->for($this->team)->create(['type' => DatabaseType::Mysql, 'name' => 'blog', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $places = fn(?int $major): array => array_column(app(RestorePlaces::class)->for($this->owner, $database->fresh(), $major === null ? null : [$major]), 'reason', 'name');

    expect($places(null))->toMatchArray(['my-02' => null, 'my-03' => null, 'my-04' => 'has MariaDB, and this needs MySQL'])
        ->and($places(800))->toMatchArray(['my-02' => null, 'my-03' => null])
        ->and($places(804))->toMatchArray(['my-02' => 'has MySQL 8.0, and this needs 8.4', 'my-03' => null]);
});

test('a server whose engine is being changed, or that cannot have an extension, says so', function () {
    $busy = elsewhereRuns(elsewhereServer($this->team, 'a-busy'), '18.7');
    DatabaseEngine::query()->where('server_id', $busy->id)->sole()->forceFill(['wanted' => ['memory_mb' => 512, 'max_connections' => 100]])->save();
    $rocky = ['os_name' => 'rocky', 'os_version' => '9.6'];
    elsewhereServer($this->team, 'b-rocky', $rocky);
    elsewhereRuns(elsewhereServer($this->team, 'c-rocky-own', ['os_name' => 'rocky', 'os_version' => '10.1']), '16.9');
    elsewhereRuns(elsewhereServer($this->team, 'd-ubuntu'), '18.7');
    $places = fn(): array => array_column(app(RestorePlaces::class)->for($this->owner, $this->shop->fresh()), 'reason', 'name');

    expect($places())->toMatchArray(['a-busy' => 'is having its PostgreSQL changed', 'b-rocky' => null, 'd-ubuntu' => null]);

    $this->shop->forceFill(['extensions' => ['pg_trgm', 'vector']])->save();
    expect($places())->toMatchArray(['b-rocky' => null, 'd-ubuntu' => null]);

    DatabaseEngine::query()->where('server_id', $this->home->id)->update(['version' => '16.4']);
    expect($places()['c-rocky-own'])->toBe("can't have pgvector, which shop uses");

    $this->shop->forceFill(['extensions' => ['postgis']])->save();
    expect($places())->toMatchArray(['b-rocky' => "can't have PostGIS, which shop uses", 'd-ubuntu' => null]);
});

test('going back onto another server is only for someone who may see everything that comes along', function () {
    $other = elsewhereServer($this->team, 'forge-02');
    $developer = elsewherePerson($this->team, TeamRole::Developer);
    $this->team->members()->updateExistingPivot($developer->id, ['sees_everything' => false]);
    $other->forceFill(['created_by' => $developer->id])->save();
    $this->shop->forceFill(['created_by' => $developer->id])->save();
    ManagedDatabase::factory()->postgres()->for($this->home)->for($this->team)->create(['name' => 'payroll', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $names = fn(User $user, ?array $majors): array => array_column(app(RestorePlaces::class)->for($user, $this->shop->fresh(), $majors), 'name');

    expect($names($this->owner, [18]))->toBe(['forge-01', 'forge-02'])
        ->and($names($developer->fresh(), [18]))->toBe(['forge-01'])
        ->and($names($developer->fresh(), null))->toContain('forge-02')
        ->and(fn() => app(RestorePlaces::class)->pick($developer->fresh(), $this->shop->fresh(), $other->id, [18]))->toThrow(ValidationException::class, 'Pick a server from the list.');
});

test('a minute from before an upgrade needs the version that kept it', function () {
    Queue::fake();
    elsewhereBucket($this->team);
    $seventeen = elsewhereRuns(elsewhereServer($this->team, 'forge-17'), '17.9');
    $empty = elsewhereServer($this->team, 'forge-new');
    $this->shop->forceFill(['created_at' => '2026-12-01 00:00:00'])->save();
    $history = DatabaseHistory::query()->create(['server_id' => $this->home->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => '01kc3333333333333333333333', 'bucket' => HistoryBucket::mark($this->team->backupDestination), 'folder' => 'history/forge-01', 'segment_bytes' => 16777216, 'major' => 18]);

    foreach ([['01kc2222222222222222222222', 17, '2026-12-13 02:40:00', '2026-12-14 09:00:00'], ['01kc3333333333333333333333', 18, '2026-12-14 09:10:00', '2026-12-15 11:58:00']] as [$line, $major, $taken, $covers]) {
        $history->copies()->forceCreate(['line' => $line, 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::DONE, 'major' => $major, 'starts_at' => '000000010000000000000003', 'sizes' => [1024], 'bytes' => 1024, 'data_bytes' => 1024, 'taken_at' => $taken, 'covers_until' => $covers]);
    }

    $back = fn(string $moment, Server $on) => $this->actingAs($this->owner)->post(route('servers.databases.back', [$this->home, $this->shop]), ['moment' => $moment, 'on' => $on->id]);
    $this->actingAs($this->owner)->get(route('servers.databases.show', [$this->home, $this->shop]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('history.places', fn($places): bool => collect($places)->pluck('reason', 'name')->all() === ['forge-01' => null, 'forge-17' => null, 'forge-new' => null]));

    $back('2026-12-15T11:20', $seventeen)->assertSessionHasErrors(['on' => 'forge-17 has PostgreSQL 17, and this needs 18.']);
    $back('2026-12-14T08:00', $seventeen)->assertSessionHas('success', 'Making shop_back on forge-17 as shop was at Dec 14, 08:00 UTC.');
    $back('2026-12-14T08:00', $empty)->assertSessionHas('success');
    expect(DatabaseEngine::query()->where('server_id', $empty->id)->sole()->starts_on)->toBe(17);
});

test('a MySQL minute after an upgrade starts a new Rocky 9 server on 8.4, and one from before it on 8.0', function () {
    Queue::fake();
    elsewhereBucket($this->team);
    $home = elsewhereRuns(elsewhereServer($this->team, 'my-01', ['os_name' => 'rocky', 'os_version' => '9.8']), '8.4.7', DatabaseType::Mysql);
    $empty = elsewhereServer($this->team, 'my-new', ['os_name' => 'rocky', 'os_version' => '9.8']);
    $blog = ManagedDatabase::factory()->for($home)->for($this->team)->create(['type' => DatabaseType::Mysql, 'name' => 'blog', 'status' => ManagedDatabase::READY, 'is_external' => false, 'created_at' => '2026-12-01 00:00:00']);
    $history = DatabaseHistory::query()->create(['server_id' => $home->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::ON, 'line' => '01kc3333333333333333333333', 'bucket' => HistoryBucket::mark($this->team->backupDestination), 'folder' => 'history/my-01', 'major' => 804]);

    foreach ([['01kc2222222222222222222222', 800, '2026-12-13 02:40:00', '2026-12-14 09:00:00'], ['01kc3333333333333333333333', 804, '2026-12-14 09:10:00', '2026-12-15 11:58:00']] as [$line, $major, $taken, $covers]) {
        $history->copies()->forceCreate(['line' => $line, 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::DONE, 'major' => $major, 'starts_at' => '0000000012', 'sizes' => [1024], 'bytes' => 1024, 'data_bytes' => 1024, 'taken_at' => $taken, 'covers_until' => $covers]);
    }

    $starts = function (string $moment) use ($home, $blog, $empty): ?int {
        $this->actingAs($this->owner)->post(route('servers.databases.back', [$home, $blog]), ['moment' => $moment, 'on' => $empty->id])->assertSessionHas('success');

        return DatabaseEngine::query()->where('server_id', $empty->id)->where('type', DatabaseType::Mysql)->sole()->starts_on;
    };

    expect($starts('2026-12-15T11:20'))->toBe(804)->and($starts('2026-12-14T08:00'))->toBeNull();

    $starts('2026-12-15T11:20');
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);
    app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($empty, $transport))->connect(), DatabaseType::Mysql);
    expect(collect($transport->commands())->first(fn(string $command): bool => str_contains($command, "install -y 'mysql-server'")))->toContain("dnf -y -q module enable 'mysql:8.4' && ");
});

test('a minute MySQL 8.0 kept can be made on a server with 8.4, and the home server is checked against the minute too', function () {
    Queue::fake();
    elsewhereBucket($this->team);
    $home = elsewhereRuns(elsewhereServer($this->team, 'my-01', ['os_name' => 'rocky', 'os_version' => '9.8']), '8.0.46', DatabaseType::Mysql);
    $newer = elsewhereRuns(elsewhereServer($this->team, 'my-84', ['os_name' => 'rocky', 'os_version' => '10.1']), '8.4.7', DatabaseType::Mysql);
    $blog = ManagedDatabase::factory()->for($home)->for($this->team)->create(['type' => DatabaseType::Mysql, 'name' => 'blog', 'status' => ManagedDatabase::READY, 'is_external' => false, 'created_at' => '2026-12-01 00:00:00']);
    $history = DatabaseHistory::query()->create(['server_id' => $home->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::ON, 'line' => '01kc4444444444444444444444', 'bucket' => HistoryBucket::mark($this->team->backupDestination), 'folder' => 'history/my-01', 'major' => 800]);

    foreach ([['01kc2222222222222222222222', 800, '2026-12-13 02:40:00', '2026-12-14 09:00:00'], ['01kc3333333333333333333333', 804, '2026-12-14 09:10:00', '2026-12-15 08:00:00'], ['01kc4444444444444444444444', 800, '2026-12-15 08:10:00', '2026-12-15 11:58:00']] as [$line, $major, $taken, $covers]) {
        $history->copies()->forceCreate(['line' => $line, 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::DONE, 'major' => $major, 'starts_at' => '0000000012', 'sizes' => [1024], 'bytes' => 1024, 'data_bytes' => 1024, 'taken_at' => $taken, 'covers_until' => $covers]);
    }

    $back = fn(string $moment, Server $on) => $this->actingAs($this->owner)->post(route('servers.databases.back', [$home, $blog]), ['moment' => $moment, 'on' => $on->id]);

    $back('2026-12-14T08:00', $newer)->assertSessionHas('success', 'Making blog_back on my-84 as blog was at Dec 14, 08:00 UTC.');
    $back('2026-12-15T07:00', $home)->assertSessionHasErrors(['on' => 'my-01 has MySQL 8.0, and this needs 8.4.']);
    $back('2026-12-15T11:00', $home)->assertSessionHas('success');
    Queue::assertPushed(GoBackInTime::class, 2);
});

test('a backup in S3 becomes a database on another server, on a version that can load it', function () {
    Queue::fake();
    elsewhereBucket($this->team);
    $other = elsewhereServer($this->team, 'forge-02');
    $this->ssh['forge-01'] = (new FakeSSHTransport)->refuseConnections();

    $response = $this->actingAs($this->owner)->post(route('servers.databases.copy', [$this->home, $this->shop]), ['stamp' => ELSEWHERE_STAMP, 'on' => $other->id]);
    $copy = ManagedDatabase::query()->where('name', 'shop_copy')->sole();

    $response->assertRedirect(route('servers.databases.show', [$other, $copy]))->assertSessionHas('success', 'Creating shop_copy on forge-02 from the backup of Dec 14, 02:31.');
    expect($copy->server_id)->toBe($other->id)
        ->and($copy->restore)->toMatchArray(['copy_of' => 'shop', 'of' => $this->shop->id])
        ->and(DatabaseEngine::query()->where('server_id', $other->id)->sole()->starts_on)->toBe(18);
    Queue::assertPushed(FillNewDatabase::class, fn(FillNewDatabase $job): bool => $job->key === ELSEWHERE_KEY && $job->database->is($copy));
});

test('a backup that is only on its server stays there, and a server that cannot take it is refused', function () {
    Queue::fake();
    $other = elsewhereServer($this->team, 'forge-02');
    $older = elsewhereRuns(elsewhereServer($this->team, 'forge-03'), '16.9');
    $this->ssh['forge-01'] = (new FakeSSHTransport)->respondTo('find ', 'shop-' . ELSEWHERE_STAMP . ".sql.gz\t2048\n");
    $copy = fn(?string $on) => $this->actingAs($this->owner)->post(route('servers.databases.copy', [$this->home, $this->shop]), ['stamp' => ELSEWHERE_STAMP, 'on' => $on]);

    $copy($other->id)->assertSessionHasErrors(['on' => "This backup is only on forge-01, so it can't go to forge-02."]);
    $copy($older->id)->assertSessionHasErrors(['on' => 'forge-03 has PostgreSQL 16, and this needs 18 or newer.']);
    $copy(elsewhereServer(Team::factory()->create(), 'someone-elses')->id)->assertSessionHasErrors(['on' => 'Pick a server from the list.']);
    Queue::assertNothingPushed();

    $copy(null)->assertSessionHas('success', 'Creating shop_copy from the backup of Dec 14, 02:31.');
});

test('a minute is made again on another server from the bucket, with the same version', function () {
    Queue::fake();
    elsewhereBucket($this->team);
    $other = elsewhereServer($this->team, 'forge-02');
    $this->shop->forceFill(['created_at' => '2026-12-01 00:00:00'])->save();
    $history = DatabaseHistory::query()->create(['server_id' => $this->home->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => '01kc2222222222222222222222', 'bucket' => HistoryBucket::mark($this->team->backupDestination), 'folder' => 'history/forge-01', 'segment_bytes' => 16777216, 'major' => 18]);
    $kept = $history->copies()->forceCreate(['line' => $history->line, 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::DONE, 'major' => 18, 'starts_at' => '000000010000000000000003', 'sizes' => [1024], 'bytes' => 1024, 'data_bytes' => 1024, 'taken_at' => '2026-12-15 02:40:00', 'covers_until' => '2026-12-15 11:58:00']);
    $this->home->forceFill(['unreachable_since' => now()])->save();

    $this->actingAs($this->owner)->get(route('servers.databases.show', [$this->home, $this->shop]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('database.status', ManagedDatabase::AWAY)
        ->where('history.can_go_back', true)
        ->where('history.places', [['id' => $this->home->id, 'name' => 'forge-01', 'reason' => "isn't answering"], ['id' => $other->id, 'name' => 'forge-02', 'reason' => null]]));
    $this->post(route('servers.databases.back', [$this->home, $this->shop]), ['moment' => '2026-12-15T11:20', 'on' => $other->id])->assertSessionHas('success', 'Making shop_back on forge-02 as shop was at Dec 15, 11:20 UTC.');

    $made = ManagedDatabase::query()->where('name', 'shop_back')->sole();
    expect($made->server_id)->toBe($other->id)->and(DatabaseEngine::query()->where('server_id', $other->id)->sole()->starts_on)->toBe(18);
    Queue::assertPushed(GoBackInTime::class, fn(GoBackInTime $job): bool => $job->copy === (string) $kept->id && $job->database->is($made));
});

test('a new database waits while the engine on its server is being changed', function (string $class) {
    $other = elsewhereRuns(elsewhereServer($this->team, 'forge-02'), '18.7');
    $copy = ManagedDatabase::factory()->postgres()->for($other)->for($this->team)->create(['name' => 'shop_copy', 'status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'stamp' => ELSEWHERE_STAMP, 'step' => 'queued', 'copy_of' => 'shop', 'of' => $this->shop->id]]);
    DatabaseEngine::query()->where('server_id', $other->id)->sole()->forceFill(['wanted' => ['memory_mb' => 512, 'max_connections' => 100]])->save();
    $job = fn(): FillNewDatabase|GoBackInTime => $class === FillNewDatabase::class ? new FillNewDatabase($copy, $this->shop, ELSEWHERE_STAMP, ELSEWHERE_KEY, 2048, (string) $this->owner->id) : new GoBackInTime($copy, '01kc9999999999999999999999', ELSEWHERE_STAMP, (string) $this->owner->id);
    $waiting = $job()->withFakeQueueInteractions();

    app()->call([$waiting, 'handle']);

    $waiting->assertReleased(CreateDatabase::ENGINE_WAIT_SECONDS);
    expect($this->ssh)->toBe([])
        ->and($copy->refresh()->status)->toBe(ManagedDatabase::CREATING)
        ->and($copy->restore)->toMatchArray(['state' => 'running', 'step' => 'queued'])->not->toHaveKey('began_at');

    $copy->forceFill(['restore' => [...$copy->restore, 'began_at' => now()->toIso8601String()]])->save();
    DatabaseEngine::query()->update(['wanted' => null]);
    app()->call([$job(), 'handle']);
    expect($copy->refresh()->restore['state'])->toBe('failed')->and($copy->restore['error'])->toContain('stopped before it finished');
})->with([FillNewDatabase::class, GoBackInTime::class]);

test('nothing deletes what a database is still being made from', function (bool $back, array $refused) {
    Queue::fake();
    $other = elsewhereServer($this->team, 'forge-02');
    $history = DatabaseHistory::query()->create(['server_id' => $this->home->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => '01kc2222222222222222222222']);
    $copy = ManagedDatabase::factory()->postgres()->for($other)->for($this->team)->create(['name' => 'shop_back', 'restore' => ['state' => 'running', 'stamp' => ELSEWHERE_STAMP, 'copy_of' => 'shop', 'of' => $this->shop->id, 'back' => $back]]);
    $this->actingAs($this->owner);
    $detach = fn() => $this->delete(route('servers.destroy', $this->home));
    $delete = fn() => $this->delete(route('servers.databases.destroy', [$this->home, $this->shop]), ['confirm' => 'shop']);
    $turnOff = fn() => $this->delete(route('servers.databases.history.destroy', [$this->home, $this->shop]));

    foreach (['detach' => $detach, 'delete' => $delete, 'turn off' => $turnOff] as $what => $ask) {
        $response = $ask();
        isset($refused[$what]) ? $response->assertSessionHas('error', $refused[$what]) : $response->assertSessionMissing('error');
    }

    expect($this->home->fresh()->trashed())->toBeFalse()->and($this->shop->fresh()->trashed())->toBeFalse();

    $copy->forceFill(['restore' => [...$copy->restore, 'state' => 'done']])->save();
    $history->refresh()->forceFill(['state' => DatabaseHistory::ON])->save();
    $turnOff()->assertSessionHas('success');
    $detach()->assertSessionMissing('error');
})->with([
    'a minute' => [true, ['detach' => "Coresmith is still making shop_back on forge-02 from what forge-01 kept. Try again once that's done.", 'delete' => "Coresmith is still making shop_back from shop. Delete shop once that's done.", 'turn off' => "Coresmith is still making shop_back from the changes it kept. Turn this off once that's done."]],
    'a backup' => [false, ['detach' => "Coresmith is still making shop_back on forge-02 from what forge-01 kept. Try again once that's done.", 'delete' => "Coresmith is still making shop_back from shop. Delete shop once that's done."]],
]);

test('an app on a server that is gone moves once its database is somewhere else', function () {
    Queue::fake();
    $other = elsewhereServer($this->team, 'forge-02');
    $app = Application::factory()->for($this->home)->for($this->team)->create(['name' => 'storefront', 'env_variables' => "DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=shop", 'current_release' => '20261214-090000']);
    $this->shop->applications()->attach($app);
    $cache = ManagedDatabase::factory()->for($this->home)->for($this->team)->create(['type' => DatabaseType::Redis, 'name' => 'storefront_redis', 'port' => 6390, 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $cache->applications()->attach($app);
    $copy = ManagedDatabase::factory()->postgres()->for($other)->for($this->team)->create(['name' => 'shop_copy', 'db_user' => 'shop_copy', 'host' => '127.0.0.1', 'port' => 5432, 'status' => ManagedDatabase::READY, 'restore' => ['state' => 'done', 'stamp' => ELSEWHERE_STAMP, 'copy_of' => 'shop', 'of' => $this->shop->id, 'finished_at' => now()->toIso8601String()]]);
    $this->home->forceFill(['unreachable_since' => now()])->save();
    $move = fn() => $this->actingAs($this->owner)->post(route('servers.applications.move.store', [$this->home, $app->refresh()]), ['server' => $other->id]);

    $move()->assertSessionHasErrors(['server' => "forge-01 isn't answering, so Coresmith can't copy shop from it. Restore it on another server and switch storefront over, then move it."]);
    $this->post(route('servers.databases.take-over', [$other, $copy]));
    $move()->assertSessionHas('success', 'Moving storefront to forge-02.');

    expect($app->refresh()->server_id)->toBe($other->id)->and($app->env_variables)->toContain('DB_HOST="127.0.0.1"')
        ->and(ApplicationMove::query()->sole()->notes)->toMatchArray(['steps' => ["fresh:{$cache->id}"], 'check' => "forge-01 isn't answering, so any files storefront kept there stay behind."]);
});

test('only a finished copy takes the apps over, and only for someone who may change them', function () {
    Queue::fake();
    $copy = ManagedDatabase::factory()->postgres()->for($this->home)->for($this->team)->create(['name' => 'shop_copy', 'status' => ManagedDatabase::READY, 'restore' => ['state' => 'running', 'stamp' => ELSEWHERE_STAMP, 'copy_of' => 'shop', 'of' => $this->shop->id]]);
    $app = Application::factory()->for($this->home)->for($this->team)->create(['name' => 'storefront']);
    $this->shop->applications()->attach($app);
    $take = fn(User $user) => $this->actingAs($user)->post(route('servers.databases.take-over', [$this->home, $copy]));

    $take($this->owner)->assertSessionMissing('success');
    $take(elsewherePerson($this->team, TeamRole::Member))->assertForbidden();
    expect($this->shop->applications()->count())->toBe(1);
});

test("a MySQL minute after an upgrade on Ubuntu starts a fresh x86 server on Oracle's 8.4, and an Arm server can't have it", function () {
    Queue::fake();
    elsewhereBucket($this->team);
    $home = elsewhereRuns(elsewhereServer($this->team, 'my-01'), '8.4.13', DatabaseType::Mysql);
    $intel = elsewhereServer($this->team, 'my-x86', ['meta' => ['arch' => 'x86_64']]);
    $arm = elsewhereServer($this->team, 'my-arm', ['meta' => ['arch' => 'aarch64']]);
    $blog = ManagedDatabase::factory()->for($home)->for($this->team)->create(['type' => DatabaseType::Mysql, 'name' => 'blog', 'status' => ManagedDatabase::READY, 'is_external' => false, 'created_at' => '2026-12-01 00:00:00']);
    $history = DatabaseHistory::query()->create(['server_id' => $home->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::ON, 'line' => '01kc3333333333333333333333', 'bucket' => HistoryBucket::mark($this->team->backupDestination), 'folder' => 'history/my-01', 'major' => 804]);
    $history->copies()->forceCreate(['line' => '01kc3333333333333333333333', 'bucket' => $history->bucket, 'folder' => $history->folder, 'state' => DatabaseHistoryCopy::DONE, 'major' => 804, 'starts_at' => '0000000012', 'sizes' => [1024], 'bytes' => 1024, 'data_bytes' => 1024, 'taken_at' => '2026-12-14 09:10:00', 'covers_until' => '2026-12-15 11:58:00']);

    $this->actingAs($this->owner)->post(route('servers.databases.back', [$home, $blog]), ['moment' => '2026-12-15T11:20', 'on' => $arm->id])
        ->assertSessionHasErrors(['on' => "my-arm can't have MySQL 8.4, which this needs."]);
    $this->post(route('servers.databases.back', [$home, $blog]), ['moment' => '2026-12-15T11:20', 'on' => $intel->id])->assertSessionHas('success');

    $transport = (new FakeSSHTransport)->respondTo("{ systemctl is-active --quiet 'mysql'", '', 3);
    app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($intel, $transport))->connect(), DatabaseType::Mysql);

    expect(DatabaseEngine::query()->where('server_id', $intel->id)->where('type', DatabaseType::Mysql)->sole()->starts_on)->toBe(804)
        ->and(DatabaseEngine::query()->where('server_id', $arm->id)->where('type', DatabaseType::Mysql)->value('starts_on'))->toBeNull()
        ->and(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, 'fetch 804 && onto 804')))->toBeTrue();
});
