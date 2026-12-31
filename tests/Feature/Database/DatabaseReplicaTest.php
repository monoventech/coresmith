<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\ApplyEngineSettings;
use App\Jobs\BackupDatabase;
use App\Jobs\ChangeEngineVersion;
use App\Jobs\EndHistory;
use App\Jobs\EndReplica;
use App\Jobs\FinishHistory;
use App\Jobs\KeepReplica;
use App\Jobs\LinkServers;
use App\Jobs\RenewApplication;
use App\Jobs\StartHistory;
use App\Jobs\StartReplica;
use App\Jobs\SwitchToReplica;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Notifications\EngineTroubleNotification;
use App\Notifications\ReplicaNotification;
use App\Notifications\ServerUnreachableNotification;
use App\Services\Database\EngineSettings;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\HistoryBucket;
use App\Services\Database\History\PostgresHistory;
use App\Services\Database\History\PostgresHistoryScripts;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\Database\Replica\PostgresReplicaScripts;
use App\Services\Database\Replica\ReplicaSwitch;
use App\Services\Database\Replica\ReplicaTurn;
use App\Services\Deployment\AppSettings;
use App\Services\Links\ServerLinks;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

require_once __DIR__ . '/ReplicaHelpers.php';

const REPLICA_FACTS = "@@facts x86_64 2.39\n@@disk 107374182400 10737418240\n@@engine 18 0 1073741824 0 replica\n@@least max_connections 150\n@@least max_worker_processes 8\n@@extension plpgsql\n@@extension vector\n";

const REPLICA_THERE = "@@facts x86_64 2.39\n@@disk 107374182400 10737418240\n";

const REPLICA_FOLLOWED = "@@live 1 18\n@@follows streaming 0 0\n@@slot reserved\n";

const REPLICA_STANDS_BY = "@@facts x86_64 2.39\n@@disk 107374182400 10737418240\n@@engine 18 1 1073741824 0 replica\n";

function replicaDatabase(Server $server, string $name = 'shop'): ManagedDatabase
{
    return ManagedDatabase::factory()->postgres()->for($server)->for($server->team)->create(['name' => $name, 'db_user' => "{$name}_app", 'db_password' => 'S3cretPassw0rd', 'host' => '127.0.0.1', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false]);
}

beforeEach(fn() => Notification::fake());

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('a replica goes on a server that can keep it, and the others say why not', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $database = replicaDatabase($server);
    replicaDatabase(Server::factory()->for($server->team)->active()->create(['name' => 'web-01', 'os_name' => 'ubuntu', 'os_version' => '24.04']), 'blog');
    Server::factory()->for($server->team)->active()->create(['name' => 'web-02', 'os_name' => 'debian', 'os_version' => '13']);
    Server::factory()->for($server->team)->active()->create(['name' => 'web-03', 'os_name' => 'ubuntu', 'os_version' => '24.04', 'unreachable_since' => now()]);
    $owner = replicaOwner($server);
    $address = route('servers.databases.replica.store', [$server, $database]);

    $this->actingAs($owner)->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('replica.state', 'off')
        ->where('replica.places', [
            ['id' => $other->id, 'name' => 'db-02', 'reason' => null],
            ['id' => Server::query()->where('name', 'web-01')->value('id'), 'name' => 'web-01', 'reason' => 'It has PostgreSQL databases of its own.'],
            ['id' => Server::query()->where('name', 'web-02')->value('id'), 'name' => 'web-02', 'reason' => 'It runs Debian 13, and db-01 runs Ubuntu 24.04. Both need the same.'],
            ['id' => Server::query()->where('name', 'web-03')->value('id'), 'name' => 'web-03', 'reason' => "It isn't answering over SSH."],
        ]));

    $this->post($address, ['server' => Server::query()->where('name', 'web-01')->value('id')])->assertSessionHasErrors(['server' => 'It has PostgreSQL databases of its own.']);
    $this->post($address, ['server' => Server::factory()->active()->create()->id])->assertSessionHasErrors(['server' => 'Pick a server.']);
    $this->post($address, ['server' => $other->id])->assertSessionHas('success', 'Copying PostgreSQL to db-02.');

    $replica = DatabaseReplica::query()->sole();
    expect($replica->only(['server_id', 'replica_server_id', 'state']))->toBe(['server_id' => $server->id, 'replica_server_id' => $other->id, 'state' => DatabaseReplica::STARTING]);
    Queue::assertPushed(StartReplica::class, fn(StartReplica $job): bool => $job->replica->is($replica) && !$job->aside);
    $this->post($address, ['server' => $other->id]);
    Queue::assertPushed(StartReplica::class, 1);
});

test('a replica takes someone who can change both servers, and a database that Coresmith made', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $database = replicaDatabase($server);

    $this->actingAs(replicaOwner($server, TeamRole::Member))->post(route('servers.databases.replica.store', [$server, $database]), ['server' => $other->id])->assertForbidden();

    $database->forceFill(['is_external' => true])->save();
    $this->actingAs(replicaOwner($server))->post(route('servers.databases.replica.store', [$server, $database]), ['server' => $other->id])->assertNotFound();
    Queue::assertNothingPushed();
});

test('the server that keeps a replica takes no database of that kind, and neither server can go', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $database = replicaDatabase($server);
    replicaOf($server, $other);
    $app = Application::factory()->for($other)->for($server->team)->create(['name' => 'news']);
    $this->actingAs(replicaOwner($server));

    $this->post(route('servers.databases.store', $other), ['type' => 'postgresql', 'application_id' => $app->id, 'privilege_level' => 'standard'])
        ->assertSessionHasErrors(['type' => 'db-02 holds the replica of PostgreSQL on db-01. Create the database on db-01 instead.']);
    $this->post(route('servers.databases.store', $other), ['type' => 'mysql', 'application_id' => $app->id, 'privilege_level' => 'standard'])->assertSessionHasNoErrors();
    $this->get(route('servers.databases.create', $other))->assertInertia(fn(AssertableInertia $page) => $page->where('holds', [['type' => 'postgresql', 'engine' => 'PostgreSQL', 'server' => 'db-01', 'href' => route('servers.databases.index', $server), 'create_href' => route('servers.databases.create', $server)]]));
    $this->get(route('servers.databases.index', $other))->assertInertia(fn(AssertableInertia $page) => $page->where('holds.0.server', 'db-01'));
    $this->get(route('servers.databases.index', $server))->assertInertia(fn(AssertableInertia $page) => $page->where('holds', []));

    expect(app(ServerLinks::class)->removal($other))->toBe('db-02 holds the replica of PostgreSQL on db-01. Remove the replica first.')
        ->and(app(ServerLinks::class)->removal($server))->toBe('PostgreSQL on db-01 has a replica on db-02. Switch to it, or remove the replica first.')
        ->and($database->fresh())->not->toBeNull();
});

test('both servers are linked, and so is every server whose apps would have to follow', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $database = replicaDatabase($server);
    $web = Server::factory()->for($server->team)->active()->create(['name' => 'web-01']);
    Application::factory()->for($web)->for($server->team)->create()->databases()->attach($database);
    DatabaseReplica::factory()->create(['server_id' => $server->id, 'replica_server_id' => $other->id]);
    $links = app(ServerLinks::class);

    $links->sweep();

    expect(ServerLink::query()->get()->map(fn(ServerLink $link): string => "{$link->databaseServer->name} to {$link->appServer->name}")->sort()->values()->all())->toBe(['db-01 to db-02', 'db-01 to web-01', 'db-02 to db-01', 'db-02 to web-01'])
        ->and($links->ports($other))->toBe([5432])
        ->and($links->ports($server, $other))->toBe([5432])
        ->and($links->wanted($links->between($other, $web)))->toBeTrue();

    DatabaseReplica::query()->update(['state' => DatabaseReplica::STOPPING]);
    expect($links->wanted($links->between($other, $web)))->toBeFalse()->and($links->wanted($links->between($server, $web)))->toBeTrue();
});

test('making one copies PostgreSQL with a password that never shows in a command', function () {
    Queue::fake([KeepReplica::class, LinkServers::class]);
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::STARTING, 'password' => null, 'major' => null, 'copied_at' => null]);
    $live = (new FakeSSHTransport)->respondTo('@@facts', REPLICA_FACTS);
    $there = (new FakeSSHTransport)->respondTo('@@facts', REPLICA_THERE)->respondTo('echo ~postgres', "/var/lib/postgresql\n");
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new StartReplica($replica), 'handle']);

    $replica->refresh();
    expect($replica->error)->toBeNull()
        ->and($replica->only(['state', 'major', 'bytes']))->toBe(['state' => DatabaseReplica::COPYING, 'major' => 18, 'bytes' => 1073741824])
        ->and($replica->password)->toMatch(DatabaseReplica::PASSWORD)
        ->and(replicaSaid($live, $replica->password))->toBeFalse()
        ->and(replicaSaid($there, $replica->password))->toBeFalse()
        ->and(implode("\n", $there->uploads()))->toContain($replica->password)->toContain("max_connections = '150'")
        ->and(replicaSaid($there, "'postgresql-18' 'postgresql-18-pgvector'"))->toBeTrue()
        ->and(replicaSaid($there, "'--unit=coresmith-replica-copy'"))->toBeTrue()
        ->and(replicaSaid($there, "'18' '10.206.0.1'"))->toBeTrue()
        ->and(replicaSaid($live, "'replica' '18' '10.206.0.2'"))->toBeTrue();
    Queue::assertPushed(KeepReplica::class);
});

test('a replica of a server that goes back in time gets its archiving ready, and one of a server that does not has none', function (bool $history) {
    Queue::fake([KeepReplica::class, LinkServers::class]);
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $history && DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON]);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::STARTING, 'password' => null, 'major' => null, 'copied_at' => null]);
    $there = (new FakeSSHTransport)->respondTo('@@facts', REPLICA_THERE)->respondTo('echo ~postgres', "/var/lib/postgresql\n");
    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_FACTS), 'db-02' => $there]);

    app()->call([new StartReplica($replica), 'handle']);

    expect($replica->refresh()->error)->toBeNull()
        ->and(in_array(PostgresHistory::archiveLines(), $there->uploads(), true))->toBe($history)
        ->and(in_array(PostgresHistoryScripts::KEEP, $there->uploads(), true))->toBe($history)
        ->and(replicaSaid($there, 'rm -f /var/coresmith/replica/archive'))->toBe(!$history)
        ->and(replicaSaid($there, "find ~postgres/coresmith-log -name '*.gz' -delete"))->toBeTrue();
})->with(['with history' => true, 'without' => false]);

test('turning history on or off reaches the replica too', function (bool $on) {
    [$server, $other] = replicaServers();
    replicaOf($server, $other, ['state' => DatabaseReplica::FOLLOWING]);
    $there = new FakeSSHTransport;
    replicaReach(['db-02' => $there]);

    app(DatabaseReplicas::class)->historyChanged($server, DatabaseType::Postgresql, $on);

    expect(in_array(PostgresHistory::archiveLines(), $there->uploads(), true))->toBe($on)
        ->and(replicaSaid($there, "'replica' '18'"))->toBeTrue();
    $said = count($there->commands());
    replicaOf($server, $other, ['type' => DatabaseType::Mysql, 'state' => DatabaseReplica::FOLLOWING]);
    app(DatabaseReplicas::class)->historyChanged($server, DatabaseType::Mysql, $on);
    expect(count($there->commands()))->toBe($said);
})->with(['on' => true, 'off' => false]);

test('a switch starts the next stretch of history at once, and the server that follows again is ready to keep its changes', function (string $state, bool $kept) {
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $destination = BackupDestination::factory()->for($server->team)->create();
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'state' => $state, 'line' => 'line', 'bucket' => HistoryBucket::mark($destination), 'folder' => 'folder']);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $live = (new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED)->respondTo('say "stopped', "coresmith-replica: stopped 0/D257098\n")->respondTo('say follows', "coresmith-replica: follows\n");
    $there = (new FakeSSHTransport)->respondTo('@@facts', REPLICA_THERE)->respondTo('pg_promote', "coresmith-replica: live 1797490000\n")->respondTo('still-kept', "still-kept\n");
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new SwitchToReplica($replica, false), 'handle']);

    expect($replica->refresh()->switch['error'])->toBeNull()
        ->and($history->refresh()->server_id)->toBe($other->id)
        ->and($history->line !== 'line')->toBe($kept)
        ->and(in_array(PostgresHistory::archiveLines(), $live->uploads(), true))->toBe($kept)
        ->and(replicaSaid($there, 'still-kept'))->toBe(!$kept)
        ->and(replicaSaid($there, "find ~postgres/coresmith-log -name '*.gz' -delete"))->toBeFalse()
        ->and($history->successors === null)->toBe(!$kept);
})->with(['history on' => [DatabaseHistory::ON, true], 'history that failed' => [DatabaseHistory::FAILED, false]]);

test('a server about to take over throws away pieces left from when it was live before, while it still follows', function () {
    $clears = strpos(PostgresReplicaScripts::PROMOTE, "[ \"\$follows\" = f ] || [ ! -d ~postgres/coresmith-log ] || find ~postgres/coresmith-log -name '*.gz' -delete");

    expect($clears)->not->toBeFalse()->and($clears)->toBeLessThan(strpos(PostgresReplicaScripts::PROMOTE, 'pg_promote(true, 60)'));
});

test('turning history on or off for the live server reaches its replica', function (bool $on) {
    [$server, $other] = replicaServers();
    BackupDestination::factory()->for($server->team)->create();
    replicaOf($server, $other, ['state' => DatabaseReplica::FOLLOWING]);
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'state' => $on ? DatabaseHistory::STARTING : DatabaseHistory::ON, 'line' => 'line', 'bucket' => 'bucket', 'folder' => 'folder']);
    $there = new FakeSSHTransport;
    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('wal_segment_size', "history off replica 16777216 0 \n"), 'db-02' => $there]);

    app()->call([$on ? new StartHistory($history) : new EndHistory($history), 'handle']);

    expect(in_array(PostgresHistory::archiveLines(), $there->uploads(), true))->toBe($on)
        ->and(replicaSaid($there, 'rm -f /var/coresmith/replica/archive'))->toBe(!$on)
        ->and(replicaSaid($there, "'replica' '18'"))->toBeTrue();
})->with(['on' => true, 'off' => false]);

test('history Coresmith had to turn off is turned off on the replica too', function () {
    [$server, $other] = replicaServers();
    replicaOf($server, $other, ['state' => DatabaseReplica::FOLLOWING]);
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => 'line', 'bucket' => 'bucket', 'folder' => 'folder']);
    $there = new FakeSSHTransport;
    replicaReach(['db-01' => new FakeSSHTransport, 'db-02' => $there]);

    app(DatabaseHistories::class)->keep(app(SSHConnectionManager::class)->for($server), $history);

    expect($history->refresh()->state)->toBe(DatabaseHistory::FAILED)
        ->and(replicaSaid($there, 'rm -f /var/coresmith/replica/archive'))->toBeTrue()
        ->and(replicaSaid($there, "'replica' '18'"))->toBeTrue();
});

test('a copy that cannot work is refused before anything changes', function (string $facts, string $there, string $error) {
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::STARTING, 'password' => null]);
    $target = (new FakeSSHTransport)->respondTo('@@facts', $there);
    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@facts', $facts), 'db-02' => $target]);

    app()->call([new StartReplica($replica), 'handle']);

    expect($replica->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseReplica::FAILED, 'error' => $error])
        ->and(replicaSaid($target, 'coresmith-replica-copy'))->toBeFalse();
})->with([
    'another processor' => [REPLICA_FACTS, "@@facts aarch64 2.39\n@@disk 107374182400 0\n", 'db-01 and db-02 have different kinds of processors (x86_64 and aarch64). A replica needs the same kind.'],
    'another C library' => [REPLICA_FACTS, "@@facts x86_64 2.41\n@@disk 107374182400 0\n", 'db-01 and db-02 run different versions of their system, and text would be sorted differently on each. Pick a server with the same system.'],
    'no room' => [REPLICA_FACTS, "@@facts x86_64 2.39\n@@disk 10737418240 9663676416\n", "The replica needs 2.2\u{00A0}GB free on db-02, and 0\u{00A0}B is free below the 85% where Coresmith stops."],
    'data in other folders' => [str_replace('1073741824 0 replica', '1073741824 1 replica', REPLICA_FACTS), REPLICA_THERE, "PostgreSQL on db-01 keeps some of its data in other folders, and Coresmith can't copy those yet."],
    'PostgreSQL is down' => [REPLICA_THERE, REPLICA_THERE, "PostgreSQL on db-01 didn't answer. Check it's running, then try again."],
]);

test("a replica's checks each minute, of the live server and of the copy, leave nothing in the audit log", function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::COPYING, 'copied_at' => null, 'current_until' => null, 'bytes' => 1000]);
    $live = (new FakeSSHTransport)->respondTo('@@live', "@@live 1 18\n@@copied 420 1000\n");
    $there = (new FakeSSHTransport)->respondTo('@@copying', "@@copying\n@@down\n");
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new KeepReplica($replica), 'handle']);

    expect(replicaSaid($live, '@@live'))->toBeTrue()
        ->and(replicaSaid($there, '@@copying'))->toBeTrue()
        ->and(Activity::query()->where('description', SSHConnection::COMMAND_ACTIVITY)->get()->map(fn(Activity $activity): string => (string) $activity->properties['command'])->all())->toBe([]);
});

test('the copy shows how far it is, and then follows', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $database = replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::COPYING, 'copied_at' => null, 'current_until' => null, 'bytes' => 1000]);
    $run = function (string $live, string $there) use ($replica): DatabaseReplica {
        replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@live', $live), 'db-02' => (new FakeSSHTransport)->respondTo('@@copying', $there)]);
        app()->call([new KeepReplica($replica), 'handle']);

        return $replica->refresh();
    };

    $run("@@live 1 18\n@@copied 420 1000\n", "@@copying\n@@down\n");
    $this->actingAs(replicaOwner($server))->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.state', 'copying')->where('replica.progress', 42));
    Queue::assertPushed(KeepReplica::class, 1);

    $now = $run("@@live 1 18\n@@follows streaming 0 0.000\n@@slot reserved\n", "@@copy done 1797490000\n@@replica 1 1797490000 1\n");
    expect($now->only(['state', 'behind', 'error']))->toBe(['state' => DatabaseReplica::FOLLOWING, 'behind' => 0, 'error' => null])
        ->and($now->current_until->diffInSeconds(now()))->toBeLessThan(5)
        ->and(Activity::query()->where('description', 'replica_made')->exists())->toBeTrue();
    $this->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.address', ['here' => '127.0.0.1:5432', 'elsewhere' => '10.206.0.2:5432'])->where('replica.on.name', 'db-02')->where('replica.down', false));
});

test('a copy that failed says what PostgreSQL said', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::COPYING]);
    replicaReach(['db-02' => (new FakeSSHTransport)->respondTo('@@copying', "@@copy failed pg_basebackup: error: could not write to file: No space left on device\n@@down\n")]);

    app()->call([new KeepReplica($replica), 'handle']);

    expect($replica->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseReplica::FAILED, 'error' => "Coresmith couldn't copy PostgreSQL to db-02. It said: pg_basebackup: error: could not write to file: No space left on device"]);
    Queue::assertNotPushed(KeepReplica::class);
});

test('a replica that stops following is told about once, started if it is down, and again when it is back', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $owner = replicaOwner($server);
    $replica = replicaOf($server, $other);
    $there = (new FakeSSHTransport)->respondTo('@@copying', "@@down\n@@said FATAL: could not access file \"timescaledb\"\n");
    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@live', "@@live 1 18\n@@slot reserved\n"), 'db-02' => $there]);
    $keep = fn() => app()->call([new KeepReplica($replica), 'handle']);

    $keep();
    expect($replica->refresh()->error)->toBeNull();
    $this->actingAs($owner)->get(route('servers.databases.show', [$server, ManagedDatabase::query()->sole()]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.catching_up', true));

    $keep();
    expect($replica->refresh()->error)->toBe('The replica on db-02 stopped following. It said: could not access file "timescaledb"')
        ->and($replica->state)->toBe(DatabaseReplica::FOLLOWING)
        ->and(replicaSaid($there, 'answers 240 || { say down; exit 3; }'))->toBeTrue();
    Notification::assertNothingSent();

    $this->travel(6)->minutes();
    $keep();
    $keep();
    Notification::assertSentToTimes($owner, ReplicaNotification::class, 1);

    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@live', "@@live 1 18\n@@follows streaming 52428800 4.200\n")]);
    $keep();
    expect($replica->refresh()->only(['error', 'trouble_since', 'told_at', 'behind']))->toBe(['error' => null, 'trouble_since' => null, 'told_at' => null, 'behind' => 52428800]);
    Notification::assertSentTo($owner, ReplicaNotification::class, fn(ReplicaNotification $notification): bool => $notification->what === ReplicaNotification::FOLLOWS);
});

test('a replica the first server let go of is copied again, and one whose engine is changing is left alone', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $replica = replicaOf($server, $other);
    $live = (new FakeSSHTransport)->respondTo('@@facts', REPLICA_FACTS)->respondTo('@@live', "@@live 1 18\n@@slot lost\n");
    replicaReach(['db-01' => $live, 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_THERE)->respondTo('@@copying', "@@replica 1 0 0\n")->respondTo('echo ~postgres', "/var/lib/postgresql\n")]);
    $engine = DatabaseEngine::factory()->for($server)->create(['upgrade' => ['state' => 'running']]);

    app()->call([new KeepReplica($replica), 'handle']);
    expect($live->commands())->toBe([]);

    $engine->forceFill(['upgrade' => null])->save();
    app()->call([new KeepReplica($replica), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::STARTING);
    Queue::assertPushed(StartReplica::class, fn(StartReplica $job): bool => !$job->aside);
});

test('a replica someone made live by hand is never copied over', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $replica = replicaOf($server, $other, ['copied_at' => now()->subDay()]);
    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@live', "@@live 1 18\n@@slot lost\n"), 'db-02' => (new FakeSSHTransport)->respondTo('@@copying', "@@replica 0 1797490000 0\n")]);

    app()->call([new KeepReplica($replica), 'handle']);
    $this->travel(20)->minutes();
    app()->call([new KeepReplica($replica), 'handle']);

    expect($replica->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseReplica::FOLLOWING, 'error' => 'Someone made PostgreSQL on db-02 live by hand, so it stopped following. Remove the replica, then add it again.']);
    Queue::assertNotPushed(StartReplica::class);
});

test('data kept from before a switch is cleared from both servers once a day', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $replica = replicaOf($server, $other);
    [$live, $there] = [(new FakeSSHTransport)->respondTo('@@live', "@@live 1 18\n@@follows streaming 0 0\n"), new FakeSSHTransport];
    replicaReach(['db-01' => $live, 'db-02' => $there]);
    $swept = fn(FakeSSHTransport $transport): int => count(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, "'replica' '18' '7'")));

    app()->call([new KeepReplica($replica), 'handle']);
    app()->call([new KeepReplica($replica), 'handle']);
    expect([$swept($live), $swept($there)])->toBe([1, 1]);

    $this->travel(25)->hours();
    app()->call([new KeepReplica($replica), 'handle']);
    expect([$swept($live), $swept($there)])->toBe([2, 2]);
});

test('a switch with both servers up stops one, waits for the last change, and moves everything across', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $owner = replicaOwner($server);
    $web = Server::factory()->for($server->team)->active()->create(['name' => 'web-01']);
    $near = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'env_variables' => "DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1", 'current_release' => '20261216-090000']);
    $far = Application::factory()->for($web)->for($server->team)->create(['name' => 'blog', 'env_variables' => "DB_CONNECTION=pgsql\nDB_HOST=10.206.0.1", 'current_release' => '20261216-090000']);
    $shop->applications()->attach([$near->id, $far->id]);
    DatabaseEngine::factory()->for($server)->create(['version' => '18.7', 'max_connections' => 150, 'memory_mb' => 512]);
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => 'line', 'bucket' => 'bucket', 'folder' => 'folder']);
    $replica = replicaOf($server, $other);
    $order = [];
    $live = (new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED)->respondTo('say "stopped', "coresmith-replica: stopped 0/D257098\n")->respondTo('say follows', "coresmith-replica: follows\n");
    $there = (new FakeSSHTransport)->respondTo('@@facts', REPLICA_THERE)->respondTo('pg_promote', "coresmith-replica: live 1797490000\n");
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    $this->actingAs($owner)->post(route('servers.databases.replica.switch', [$server, $shop]), ['without' => false])->assertSessionHas('success', 'Switching to db-02.');
    expect($replica->refresh()->state)->toBe(DatabaseReplica::SWITCHING);
    app()->call([new SwitchToReplica($replica, false), 'handle']);

    $replica->refresh();
    expect($replica->switch['error'])->toBeNull()
        ->and($replica->only(['server_id', 'replica_server_id', 'state']))->toBe(['server_id' => $other->id, 'replica_server_id' => $server->id, 'state' => DatabaseReplica::FOLLOWING])
        ->and(replicaSaid($there, "'replica' '18' '0/D257098'"))->toBeTrue()
        ->and(replicaSaid($live, "'replica' '18' '10.206.0.2'"))->toBeTrue()
        ->and($shop->refresh()->server_id)->toBe($other->id)
        ->and($near->refresh()->env_variables)->toContain('DB_HOST="10.206.0.2"')
        ->and($far->refresh()->env_variables)->toContain('DB_HOST="10.206.0.2"')
        ->and(DatabaseEngine::query()->where('type', DatabaseType::Postgresql)->sole()->only(['server_id', 'version', 'max_connections']))->toBe(['server_id' => $other->id, 'version' => '18.7', 'max_connections' => 150])
        ->and($history->refresh()->server_id)->toBe($other->id);
    Queue::assertPushed(RenewApplication::class, 2);
    Queue::assertPushed(BackupDatabase::class, fn(BackupDatabase $job): bool => $job->database->is($shop));
    Notification::assertSentTo($owner, ReplicaNotification::class, fn(ReplicaNotification $notification): bool => $notification->toMail($owner)->subject === 'PostgreSQL moved from db-01 to db-02');

    $this->get(route('servers.databases.show', [$server, $shop]))->assertRedirect(route('servers.databases.show', [$other, $shop]));
    $this->get(route('servers.databases.show', [$other, $shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.on.name', 'db-01')->where('replica.apps', fn($apps): bool => collect($apps)->pluck('name')->all() === ['blog', 'shop']));
    app(AppSettings::class)->started($near, (string) $near->env_variables);
    app(AppSettings::class)->started($far, (string) $far->env_variables);
    $this->get(route('servers.databases.show', [$other, $shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.apps', []));
});

test('an app that could not restart with its new address says why', function () {
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $app = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'slug' => 'storefront', 'current_release' => '20261216-090000']);
    $shop->applications()->attach($app);
    replicaOf($server, $other, ['switched_at' => now()->subMinutes(5)]);
    (new RenewApplication($app))->failed(new RuntimeException("The web process didn't start."));

    $this->actingAs(replicaOwner($server))->get(route('servers.databases.show', [$server, $shop]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('replica.apps.0.name', 'shop')->where('replica.apps.0.error', "The web process didn't start."));
});

test('a replica that lacks the last changes never takes over: the first server starts again', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $owner = replicaOwner($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $live = (new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED)->respondTo('say "stopped', "coresmith-replica: stopped 0/D257098\n");
    replicaReach(['db-01' => $live, 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', str_replace('@@engine 18 0', '@@engine 18 1', REPLICA_FACTS))->respondTo('pg_promote', "coresmith-replica: behind\n", 3)]);

    app()->call([new SwitchToReplica($replica, false), 'handle']);

    expect($replica->refresh()->only(['server_id', 'state']))->toBe(['server_id' => $server->id, 'state' => DatabaseReplica::FOLLOWING])
        ->and($replica->switch['error'])->toBe("The replica on db-02 didn't get the last changes within a minute, so nothing changed.")
        ->and($shop->refresh()->server_id)->toBe($server->id)
        ->and(replicaSaid($live, 'answers 240 || { say down; exit 3; }'))->toBeTrue();
    Queue::assertNotPushed(RenewApplication::class);
    Notification::assertSentTo($owner, ReplicaNotification::class, fn(ReplicaNotification $notification): bool => $notification->what === ReplicaNotification::NOT_SWITCHED);
});

test('without its server the replica takes over with what it has, and the old server comes back as the replica', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $replica = replicaOf($server, $other);
    $server->forceFill(['unreachable_since' => now()->subMinutes(4)])->save();
    $this->actingAs(replicaOwner($server))->get(route('servers.databases.show', [$server, $shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.down', true));
    $this->post(route('servers.databases.replica.switch', [$server, $shop]), ['without' => true])->assertSessionHas('success');
    replicaReach(['db-01' => (new FakeSSHTransport)->refuseConnections(), 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_THERE)->respondTo('pg_promote', "coresmith-replica: live 1797490000\n")]);

    app()->call([new SwitchToReplica($replica, true), 'handle']);

    expect($replica->refresh()->only(['server_id', 'replica_server_id', 'state']))->toBe(['server_id' => $other->id, 'replica_server_id' => $server->id, 'state' => DatabaseReplica::RETURNING])
        ->and($replica->current_until->getTimestamp())->toBe(1797490000)
        ->and($shop->refresh()->server_id)->toBe($other->id);
    app()->call([new KeepReplica($replica), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::RETURNING);

    $back = (new FakeSSHTransport)->respondTo('@@facts', REPLICA_THERE)->respondTo('@@copying', "@@down\n")->respondTo('echo ~postgres', "/var/lib/postgresql\n");
    replicaReach(['db-01' => $back, 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_FACTS)]);
    app()->call([new KeepReplica($replica), 'handle']);
    Queue::assertPushed(StartReplica::class, fn(StartReplica $job): bool => $job->aside);
    app()->call([new StartReplica($replica, true), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::COPYING)
        ->and(replicaSaid($back, "'/var/coresmith/replica/least' '1'"))->toBeTrue()
        ->and(replicaSaid($back, 'say "taken'))->toBeFalse();
});

test('a switch whose worker died is finished if the replica took over, and undone if it did not', function (string $there, bool $without, string $state, string $on) {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING, 'switch' => ['step' => 'switching', 'without' => $without]]);
    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('say follows', "coresmith-replica: follows\n"), 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', $there)]);

    app()->call([new KeepReplica($replica), 'handle']);

    expect($replica->refresh()->state)->toBe($state)->and($shop->refresh()->server->name)->toBe($on);
})->with([
    'it took over' => [REPLICA_FACTS, false, DatabaseReplica::FOLLOWING, 'db-02'],
    'it took over without the first, whose data is kept' => [REPLICA_FACTS, true, DatabaseReplica::RETURNING, 'db-02'],
    'it did not' => [str_replace('@@engine 18 0', '@@engine 18 1', REPLICA_FACTS), false, DatabaseReplica::FOLLOWING, 'db-01'],
]);

test('switching waits for a replica that follows', function (array $attributes, string $error) {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    replicaOf($server, $other, $attributes);

    $this->actingAs(replicaOwner($server))->post(route('servers.databases.replica.switch', [$server, $shop]), ['without' => false])->assertSessionHas('error', $error);
    Queue::assertNotPushed(SwitchToReplica::class);
})->with([
    'still copying' => [['state' => DatabaseReplica::COPYING], "The replica on db-02 isn't ready to take over."],
    'it stopped following' => [fn(): array => ['trouble_since' => now()->subMinute()], "The replica on db-02 stopped following, so it lacks the newest changes. Wait until it's up to date."],
]);

test('a replica that is far behind is not switched to, and nothing stops', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $live = (new FakeSSHTransport)->respondTo('@@live', "@@live 1 18\n@@follows streaming 1288490188 30\n");
    replicaReach(['db-01' => $live]);

    app()->call([new SwitchToReplica($replica, false), 'handle']);

    expect($replica->refresh()->state)->toBe(DatabaseReplica::FOLLOWING)
        ->and($replica->switch['error'])->toBe("The replica on db-02 is 1.2\u{00A0}GB behind, and your databases would be down until it caught up. Nothing changed. Switch once it's closer.")
        ->and(replicaSaid($live, 'say "stopped'))->toBeFalse();
});

test('a switch that is still waiting for a worker is left alone, and given up after a while', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $replica = replicaOf($server, $other);
    $live = (new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED);
    replicaReach(['db-01' => $live, 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_STANDS_BY)]);
    $this->actingAs(replicaOwner($server))->post(route('servers.databases.replica.switch', [$server, $shop]), ['without' => false]);

    app()->call([new KeepReplica($replica), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::SWITCHING)->and($live->commands())->toBe([]);

    $this->travel(21)->minutes();
    app()->call([new KeepReplica($replica), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::FOLLOWING)->and($replica->switch['error'])->toContain('db-01 stays the live one');

    app()->call([new SwitchToReplica($replica, false), 'handle']);
    expect($shop->refresh()->server_id)->toBe($server->id);
});

test('a connection lost while PostgreSQL stops starts it again, at once or as soon as the server answers', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $cut = fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED)->dropConnectionOn('say "stopped', 5);
    $live = $cut();
    replicaReach(['db-01' => $live, 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_STANDS_BY)]);

    app()->call([new SwitchToReplica($replica, false), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::FOLLOWING)
        ->and($replica->switch['error'])->toBe('Coresmith lost touch with db-01 while it stopped PostgreSQL, so PostgreSQL runs there again and nothing changed.')
        ->and($replica->switch['stopped'])->toBeFalse()
        ->and(replicaSaid($live, 'answers 240 || { say down; exit 3; }'))->toBeTrue();

    $replica->forceFill(['state' => DatabaseReplica::SWITCHING, 'switch' => []])->save();
    $dead = $cut()->dropConnectionOn('answers 240', 5);
    replicaReach(['db-01' => $dead, 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_STANDS_BY)]);
    app()->call([new SwitchToReplica($replica, false), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::SWITCHING)->and($replica->switch)->toMatchArray(['step' => 'stopping', 'stopped' => true]);

    $this->travel(11)->minutes();
    app()->call([new KeepReplica($replica), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::FOLLOWING)->and($replica->switch['stopped'])->toBeTrue()->and($replica->switch['error'])->toContain('You can also switch without it.');

    $back = (new FakeSSHTransport)->respondTo('@@live', '');
    replicaReach(['db-01' => $back, 'db-02' => (new FakeSSHTransport)->respondTo('@@copying', "@@replica 1 1797490000 0\n")]);
    app()->call([new KeepReplica($replica), 'handle']);
    expect(replicaSaid($back, 'answers 240 || { say down; exit 3; }'))->toBeTrue()->and($replica->refresh()->switch['stopped'])->toBeFalse();
});

test('asked to switch without a server that is back, it switches with it, or not at all', function (string $look, bool $switches, ?string $error) {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING, 'switch' => ['step' => 'queued', 'without' => true]]);
    $live = (new FakeSSHTransport)->respondTo('@@live', $look)->respondTo('say "stopped', "coresmith-replica: stopped 0/D257098\n")->respondTo('say follows', "coresmith-replica: follows\n")->respondTo('say fenced', "coresmith-replica: fenced\n");
    replicaReach(['db-01' => $live, 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_STANDS_BY)->respondTo('pg_promote', "coresmith-replica: live 1797490000\n")]);

    app()->call([new SwitchToReplica($replica, true), 'handle']);

    expect($shop->refresh()->server_id)->toBe($switches ? $other->id : $server->id)
        ->and($replica->refresh()->switch['error'])->toBe($error)
        ->and(replicaSaid($live, 'say fenced'))->toBe($look === '');
})->with([
    'it answers and has a replica that follows' => [REPLICA_FOLLOWED, true, null],
    'it answers, but the replica lacks changes' => ["@@live 1 18\n@@slot reserved\n", false, 'db-01 answers again, so nothing changed. Switch once the replica is up to date.'],
    'it answers, with PostgreSQL off' => ['', true, null],
]);

test('a takeover interrupted before it happened is carried out', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING, 'switch' => ['step' => 'switching', 'without' => true]]);
    replicaReach(['db-01' => (new FakeSSHTransport)->refuseConnections(), 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_STANDS_BY)->respondTo('pg_promote', "coresmith-replica: live 1797490000\n")]);

    app()->call([new KeepReplica($replica), 'handle']);

    expect($shop->refresh()->server_id)->toBe($other->id)->and($replica->refresh()->state)->toBe(DatabaseReplica::RETURNING);
});

test('a switch interrupted after it happened still gives the apps their address', function (string $step, string $state) {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($other);
    $app = Application::factory()->for($other)->for($other->team)->create(['name' => 'shop', 'env_variables' => "DB_CONNECTION=pgsql\nDB_HOST=10.206.0.1", 'current_release' => '20261216-090000']);
    $shop->applications()->attach($app);
    $replica = replicaOf($other, $server, ['state' => $state, 'switched_at' => now(), 'switch' => ['step' => $step]]);
    $left = (new FakeSSHTransport)->respondTo('say follows', "coresmith-replica: follows\n");
    replicaReach(['db-01' => $left, 'db-02' => (new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED)]);

    app()->call([new KeepReplica($replica), 'handle']);

    expect($app->refresh()->env_variables)->toContain('DB_HOST="127.0.0.1"')
        ->and($replica->refresh()->switch)->toMatchArray(['step' => null, 'error' => null])
        ->and(replicaSaid($left, 'say follows'))->toBe($state === DatabaseReplica::FOLLOWING);
    Queue::assertPushed(RenewApplication::class, 1);
})->with([['returning', DatabaseReplica::FOLLOWING], ['apps', DatabaseReplica::FOLLOWING], ['apps', DatabaseReplica::RETURNING]]);

test('what each server kept for going back in time survives a switch', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $history = fn(Server $on, string $state): DatabaseHistory => DatabaseHistory::query()->create(['server_id' => $on->id, 'type' => DatabaseType::Postgresql, 'state' => $state, 'line' => 'line', 'bucket' => 'bucket', 'folder' => $on->name]);
    [$ours, $theirs] = [$history($server, DatabaseHistory::ON), $history($other, DatabaseHistory::FAILED)];
    $theirs->copies()->forceCreate(['line' => 'line', 'bucket' => 'bucket', 'folder' => 'db-02', 'state' => DatabaseHistoryCopy::DONE, 'major' => 18, 'taken_at' => now()->subDay()]);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED)->respondTo('say "stopped', "coresmith-replica: stopped 0/D257098\n")->respondTo('say follows', "coresmith-replica: follows\n"), 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_STANDS_BY)->respondTo('pg_promote', "coresmith-replica: live 1797490000\n")]);

    app()->call([new SwitchToReplica($replica, false), 'handle']);

    expect($replica->refresh()->switch['error'])->toBeNull()
        ->and(DatabaseHistory::query()->sole()->only(['id', 'server_id']))->toBe(['id' => $ours->id, 'server_id' => $other->id])
        ->and($ours->copies()->sole()->only(['folder', 'state']))->toBe(['folder' => 'db-02', 'state' => DatabaseHistoryCopy::FAILED]);
    Queue::assertPushed(FinishHistory::class, fn(FinishHistory $job): bool => $job->server->is($server) && $job->ended === ['line' => 'line', 'bucket' => 'bucket', 'folder' => 'db-01']);
});

test('apps on a server that was away get the new address once it answers', function () {
    Queue::fake();
    [$server, $other] = replicaServers(['unreachable_since' => now()->subMinutes(4)]);
    $shop = replicaDatabase($server);
    $app = Application::factory()->for($other)->for($server->team)->create(['name' => 'shop', 'env_variables' => 'DB_HOST=127.0.0.1', 'current_release' => '20261216-090000']);
    $shop->applications()->attach($app);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::RETURNING, 'switched_at' => now(), 'copied_at' => now()->subDay()]);
    replicaReach(['db-01' => new FakeSSHTransport, 'db-02' => (new FakeSSHTransport)->refuseConnections()]);

    app()->call([new KeepReplica($replica), 'handle']);
    Queue::assertNotPushed(RenewApplication::class);

    $other->forceFill(['unreachable_since' => null])->save();
    app()->call([new KeepReplica($replica), 'handle']);
    app()->call([new KeepReplica($replica), 'handle']);
    Queue::assertPushed(RenewApplication::class, 1);

    $this->travel(11)->minutes();
    app()->call([new KeepReplica($replica), 'handle']);
    Queue::assertPushed(RenewApplication::class, 2);
});

test('apps on a returning server get the new address as soon as it has been reached, not three checks later', function (string $state, ?string $trouble, int $renews) {
    Queue::fake();
    [$server, $other] = replicaServers(['unreachable_since' => now()->subMinutes(4)]);
    $shop = replicaDatabase($server);
    $app = Application::factory()->for($other)->for($server->team)->create(['name' => 'shop', 'env_variables' => 'DB_HOST=127.0.0.1', 'current_release' => '20261216-090000']);
    $shop->applications()->attach($app);
    $replica = replicaOf($server, $other, ['state' => $state, 'switched_at' => now(), 'trouble_since' => $trouble]);
    replicaReach(['db-01' => new FakeSSHTransport, 'db-02' => (new FakeSSHTransport)->respondTo('coresmith-replica-copy', "@@copying\n")]);

    app(ReplicaSwitch::class)->renew($replica);

    Queue::assertPushed(RenewApplication::class, $renews);
})->with([
    'being copied to' => [DatabaseReplica::COPYING, null, 1],
    'following again' => [DatabaseReplica::FOLLOWING, null, 1],
    'away again' => [DatabaseReplica::FOLLOWING, '2026-12-17 10:00:00', 0],
    'not back yet' => [DatabaseReplica::RETURNING, null, 0],
]);

test('a copy that has to be made again never costs the one that is there', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $owner = replicaOwner($server);
    $replica = replicaOf($server, $other, ['trouble_since' => now()->subMinutes(16), 'copied_at' => now()->subDay(), 'told_at' => now()->subMinutes(11)]);
    $there = fn(string $facts): array => ['db-01' => (new FakeSSHTransport)->respondTo('@@live', "@@live 1 18\n@@slot reserved\n")->respondTo('@@facts', REPLICA_FACTS), 'db-02' => (new FakeSSHTransport)->respondTo('@@copying', "@@replica 1 1797490000 0\n")->respondTo('@@facts', $facts)->respondTo('echo ~postgres', "/var/lib/postgresql\n")];
    $full = "@@facts x86_64 2.39\n@@disk 107374182400 90194313216\n";
    replicaReach($there($full));

    app()->call([new KeepReplica($replica), 'handle']);
    Queue::assertPushed(StartReplica::class, fn(StartReplica $job): bool => $job->from === DatabaseReplica::FOLLOWING && !$job->aside);
    app()->call([new StartReplica($replica, false, DatabaseReplica::FOLLOWING), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::FOLLOWING)->and($replica->error)->toContain('The replica needs')->and($replica->trouble_since)->not->toBeNull();

    $replica->forceFill(['state' => DatabaseReplica::STARTING])->save();
    $reach = $there($full . "@@copy 1288490188\n");
    replicaReach($reach);
    app()->call([new StartReplica($replica, false, DatabaseReplica::FOLLOWING), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::COPYING)->and(replicaSaid($reach['db-02'], "'/var/coresmith/replica/least' '0' '1'"))->toBeTrue();

    replicaReach(['db-02' => (new FakeSSHTransport)->respondTo('@@copying', "@@copy failed kept pg_basebackup: error: connection lost\n@@replica 1 1797490000 0\n")]);
    app()->call([new KeepReplica($replica), 'handle']);
    expect($replica->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseReplica::FOLLOWING, 'error' => "Coresmith couldn't copy PostgreSQL to db-02. It said: pg_basebackup: error: connection lost"]);
    expect($owner)->not->toBeNull();
});

test('a copy that broke is told about, and made again an hour later', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    $owner = replicaOwner($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::COPYING, 'copied_at' => now()->subDay()]);
    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED), 'db-02' => (new FakeSSHTransport)->respondTo('@@copying', "@@copy failed pg_basebackup: error: connection lost\n@@down\n")]);

    app()->call([new KeepReplica($replica), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::FAILED);
    Notification::assertSentTo($owner, ReplicaNotification::class, fn(ReplicaNotification $mail): bool => $mail->what === ReplicaNotification::FAILED && $mail->toMail($owner)->subject === "Coresmith couldn't make the replica of PostgreSQL on db-01");
    app()->call([new KeepReplica($replica), 'handle']);
    Queue::assertNotPushed(StartReplica::class);

    $this->travel(61)->minutes();
    app()->call([new KeepReplica($replica), 'handle']);
    Queue::assertPushed(StartReplica::class, 1);
});

test('the replica stays while its server is the only one with the databases', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::STOPPING]);
    $there = new FakeSSHTransport;
    replicaReach(['db-01' => (new FakeSSHTransport)->refuseConnections(), 'db-02' => $there]);

    app()->call([new EndReplica($replica, DatabaseReplica::FOLLOWING), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::FOLLOWING)
        ->and($replica->error)->toBe("PostgreSQL on db-01 doesn't answer, and db-02 has a copy of its databases, so nothing was removed. Switch to db-02, or bring db-01 back first.")
        ->and(replicaSaid($there, 'uninstalls "$version"'))->toBeFalse();

    $server->forceFill(['unreachable_since' => now()])->save();
    $this->actingAs(replicaOwner($server))->delete(route('servers.databases.replica.destroy', [$server, $shop]))->assertSessionHas('error', "PostgreSQL on db-01 doesn't answer, and db-02 has its databases. Switch to db-02 first.");
    expect($replica->refresh()->state)->toBe(DatabaseReplica::FOLLOWING);
});

test('a replica on a server that is gone can be removed and replaced, and is cleared if that server returns', function () {
    Queue::fake();
    [$server, $other] = replicaServers(['unreachable_since' => now()]);
    $shop = replicaDatabase($server);
    $third = Server::factory()->for($server->team)->active()->create(['name' => 'db-03', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'os_version' => '24.04', 'public_addresses' => ['ipv4' => '203.0.113.3', 'ipv6' => []]]);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::STOPPING, 'password' => str_repeat('a', 40)]);
    $live = (new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED)->respondTo('@@facts', REPLICA_FACTS);
    replicaReach(['db-01' => $live, 'db-02' => (new FakeSSHTransport)->refuseConnections()]);

    app()->call([new EndReplica($replica, DatabaseReplica::FOLLOWING), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::LEFT)->and(replicaSaid($live, 'DROP ROLE'))->toBeFalse()->and(replicaSaid($live, 'pg_drop_replication_slot'))->toBeTrue();

    $this->actingAs(replicaOwner($server))->get(route('servers.databases.show', [$server, $shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.state', 'off')->where('replica.left', ['db-02']));
    $this->post(route('servers.databases.replica.store', [$server, $shop]), ['server' => $third->id])->assertSessionHas('success', 'Copying PostgreSQL to db-03.');
    $next = DatabaseReplica::of($server, DatabaseType::Postgresql);
    replicaReach(['db-01' => $live, 'db-03' => (new FakeSSHTransport)->respondTo('@@facts', REPLICA_THERE)->respondTo('echo ~postgres', "/var/lib/postgresql\n")]);
    app()->call([new StartReplica($next), 'handle']);
    expect($next->refresh()->password)->toBe(str_repeat('a', 40))->and($next->state)->toBe(DatabaseReplica::COPYING);

    $other->forceFill(['unreachable_since' => null])->save();
    $back = new FakeSSHTransport;
    replicaReach(['db-01' => $live, 'db-02' => $back]);
    app()->call([new KeepReplica($replica), 'handle']);
    expect(DatabaseReplica::query()->find($replica->id))->toBeNull()->and(replicaSaid($back, 'uninstalls "$version"'))->toBeTrue()->and(replicaSaid($live, 'DROP ROLE'))->toBeFalse();
});

test('servers that are both gone can be let go of', function () {
    [$server, $other] = replicaServers(['unreachable_since' => now()]);
    replicaDatabase($server);
    replicaOf($server, $other);
    expect(app(ServerLinks::class)->removal($other))->toBe('db-02 holds the replica of PostgreSQL on db-01. Remove the replica first.');

    $server->forceFill(['unreachable_since' => now()])->save();
    expect(app(ServerLinks::class)->removal($server))->toBe('PostgreSQL on db-01 has a replica on db-02, which may have the only copy left. If that server is gone too, remove it first.')
        ->and(app(ServerLinks::class)->removal($other))->toBeNull();

    $other->delete();
    expect(app(ServerLinks::class)->removal($server))->toBeNull();
});

test('a version waits until the replica follows', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    DatabaseEngine::factory()->for($server)->create(['version' => '17.7']);
    replicaOf($server, $other, ['state' => DatabaseReplica::RETURNING]);

    $this->actingAs(replicaOwner($server))->put(route('servers.databases.engine.version.update', [$server, $shop]), ['to' => 18])->assertSessionHas('error', "The replica on db-02 isn't following db-01 yet. Change the version once it is, or remove the replica first.");
    Queue::assertNotPushed(ChangeEngineVersion::class);
});

test('a lock is let go of in minutes, even if its worker died', function () {
    [$server, $other] = replicaServers();
    $replica = replicaOf($server, $other);
    Cache::lock(ReplicaTurn::key($replica), ReplicaTurn::SECONDS)->get();

    expect(ReplicaTurn::take($replica, fn() => null))->toBeFalse();
    $this->travel(ReplicaTurn::SECONDS + 1)->seconds();
    expect(ReplicaTurn::take($replica, function () use ($replica): void {
        ReplicaTurn::hold($replica, 900);
        $this->travel(600)->seconds();
        expect(ReplicaTurn::take($replica, fn() => null))->toBeFalse();
    }))->toBeTrue();
});

test('switching waits for an app that is moving', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $replica = replicaOf($server, $other);
    $app = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop']);
    $move = ApplicationMove::factory()->create(['application_id' => $app->id, 'team_id' => $server->team_id, 'from_server_id' => $server->id, 'to_server_id' => Server::factory()->for($server->team)->active()->create(['name' => 'web-01'])->id, 'state' => ApplicationMove::COPYING]);
    $switch = fn(bool $without) => $this->actingAs(replicaOwner($server))->post(route('servers.databases.replica.switch', [$server, $shop]), ['without' => $without]);

    $switch(false)->assertSessionHas('error', "shop is moving to web-01. Switch once it's there.");
    Queue::assertNotPushed(SwitchToReplica::class);

    $server->forceFill(['unreachable_since' => now()])->save();
    $switch(true)->assertSessionHas('success', 'Switching to db-02.');
    $server->forceFill(['unreachable_since' => null])->save();
    $replica->refresh()->forceFill(['state' => DatabaseReplica::FOLLOWING])->save();
    $move->forceFill(['state' => ApplicationMove::CUT_OVER])->save();
    $switch(false)->assertSessionHas('success', 'Switching to db-02.');
});

test('removing it clears the second server and what the first kept for it', function () {
    Queue::fake();
    [$server, $other] = replicaServers(['meta' => ['installed_databases' => ['postgresql', 'mysql']]]);
    $shop = replicaDatabase($server);
    $replica = replicaOf($server, $other);
    [$live, $there] = [(new FakeSSHTransport)->respondTo('@@live', REPLICA_FOLLOWED), new FakeSSHTransport];
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    $this->actingAs(replicaOwner($server))->delete(route('servers.databases.replica.destroy', [$server, $shop]))->assertSessionHas('success', 'Removing the replica from db-02.');
    app()->call([new EndReplica($replica), 'handle']);

    expect(DatabaseReplica::query()->exists())->toBeFalse()
        ->and(replicaSaid($there, 'uninstalls "$version"'))->toBeTrue()
        ->and(replicaSaid($live, 'DROP ROLE IF EXISTS coresmith_replica'))->toBeTrue()
        ->and(replicaSaid($live, "'replica' '18' '0'"))->toBeTrue()
        ->and(replicaSaid($live, 'uninstalls "$version"'))->toBeFalse()
        ->and($other->refresh()->meta['installed_databases'])->toBe(['mysql']);
});

test('an app gets its new address without a build', function () {
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($other);
    $app = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'slug' => 'storefront', 'framework' => 'laravel', 'power_state' => PowerState::Active, 'current_release' => '20261216-090000', 'env_variables' => 'DB_HOST=10.206.0.2']);
    $shop->applications()->attach($app);
    replicaOf($server, $other);
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active', "active\n");
    replicaReach(['db-01' => $transport]);

    app()->call([new RenewApplication($app), 'handle']);

    $commands = collect($transport->commands());
    $at = fn(string $needle): int => (int) $commands->search(fn(string $command): bool => str_contains($command, $needle));
    expect($app->refresh()->settings_at)->not->toBeNull()
        ->and(implode("\n", $transport->uploads()))->toContain('10.206.0.2')
        ->and($at('config:cache'))->toBeGreaterThan(0)
        ->and($at('systemctl restart'))->toBeGreaterThan($at('config:cache'))
        ->and(Activity::query()->where('description', 'application_renewed')->exists())->toBeTrue();
});

test('more connections reach the replica first, fewer reach it last', function (int $connections, array $order) {
    [$server, $other] = replicaServers();
    replicaDatabase($server);
    replicaOf($server, $other);
    $engine = DatabaseEngine::factory()->for($server)->create(['memory_mb' => 256, 'max_connections' => 100]);
    $engine->ask(new EngineSettings(256, $connections), false);
    $asked = [];
    $hear = fn(string $name): FakeSSHTransport => (new FakeSSHTransport)->respondTo('pg_available_extensions', "loads 1 \n");
    $transports = ['db-01' => $hear('db-01'), 'db-02' => $hear('db-02')];
    SSHConnectionManager::createTransportUsing(function (Server $server) use (&$asked, $transports): FakeSSHTransport {
        $asked[] = $server->name;

        return $transports[$server->name];
    });

    app()->call([new ApplyEngineSettings($engine), 'handle']);

    expect(array_values(array_unique($asked)))->toBe($order)
        ->and(replicaSaid($transports['db-02'], "ALTER SYSTEM SET max_connections = '\\''{$connections}'\\''"))->toBeTrue()
        ->and($engine->refresh()->max_connections)->toBe($connections);
})->with([
    'more' => [200, ['db-02', 'db-01']],
    'fewer' => [60, ['db-01', 'db-02']],
]);

test('the emails about a server or an engine that is down point at the replica', function () {
    [$server, $other] = replicaServers();
    $owner = replicaOwner($server);
    $engine = DatabaseEngine::factory()->for($server)->create(['trouble_since' => now()]);
    $says = fn(): array => [implode(' ', (new ServerUnreachableNotification($server, 'It timed out.'))->toMail($owner)->introLines), implode(' ', (new EngineTroubleNotification($engine, DatabaseEngine::DOWN))->toMail($owner)->introLines)];
    $line = 'db-02 has a replica of its PostgreSQL databases. Open one of them to switch to it.';

    expect($says()[0])->not->toContain($line);
    replicaOf($server, $other);
    expect($says()[0])->toContain($line)->and($says()[1])->toContain($line);
});
