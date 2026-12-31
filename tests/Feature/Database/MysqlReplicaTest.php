<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Jobs\EndReplica;
use App\Jobs\KeepReplica;
use App\Jobs\LinkServers;
use App\Jobs\RenewApplication;
use App\Jobs\StartReplica;
use App\Jobs\SwitchToReplica;
use App\Models\Application;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Notifications\ServerUnreachableNotification;
use App\Services\Database\History\HistoryBucket;
use App\Services\Database\MysqlVersions;
use App\Services\Database\Replica\MysqlReplica;
use App\Services\Links\ServerLinks;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

require_once __DIR__ . '/ReplicaHelpers.php';

const MYSQL_REPLICA_FACTS = "@@facts x86_64 2.39\n@@disk 107374182400 10737418240\n@@engine 800 0 1073741824 0 ROW\n@@least max_connections 180\n@@least server_id 1\n@@note release 8.0.44\n@@note events ON\n@@note settings c3FsX21vZGUgPSAiTk9fRU5HSU5FX1NVQlNUSVRVVElPTiIK\n";

const MYSQL_REPLICA_THERE = "@@facts x86_64 2.39\n@@disk 107374182400 10737418240\n";

const MYSQL_REPLICA_FOLLOWED = "@@live 1 800\n@@follows streaming 0 0\n";

/**
 * @return array{0: Server, 1: Server, 2: ManagedDatabase}
 */
function mysqlReplicaServers(string $system = 'ubuntu'): array
{
    [$server, $other] = replicaServers();
    collect([$server, $other])->each(fn(Server $each) => $each->forceFill(['os_name' => $system, 'os_version' => $system === 'debian' ? '13' : '24.04'])->save());

    return [$server, $other, ManagedDatabase::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'db_user' => 'shop_app', 'db_password' => 'S3cretPassw0rd', 'host' => '127.0.0.1', 'status' => ManagedDatabase::READY, 'is_external' => false])];
}

function mysqlReplicaOf(Server $server, Server $other, array $attributes = []): DatabaseReplica
{
    return replicaOf($server, $other, ['type' => DatabaseType::Mysql, 'major' => 800, ...$attributes]);
}

beforeEach(fn() => Notification::fake());

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('making one copies MySQL or MariaDB with a password that never shows in a command', function (string $system, string $facts, array $copies, bool $restarts) {
    Queue::fake([KeepReplica::class, LinkServers::class]);
    [$server, $other] = mysqlReplicaServers($system);
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::STARTING, 'password' => null, 'major' => null, 'copied_at' => null]);
    $live = (new FakeSSHTransport)->respondTo('@@facts', $facts)->respondTo('say "allowed', "coresmith-replica: allowed 1\n");
    $there = (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE);
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new StartReplica($replica), 'handle']);

    $replica->refresh();
    expect($replica->error)->toBeNull()
        ->and($replica->state)->toBe(DatabaseReplica::COPYING)
        ->and($replica->password)->toMatch(DatabaseReplica::PASSWORD)->toHaveLength(32)
        ->and(replicaSaid($live, $replica->password))->toBeFalse()
        ->and(replicaSaid($there, $replica->password))->toBeFalse()
        ->and($live->inputFor('say "allowed'))->toContain("CREATE USER IF NOT EXISTS 'coresmith_replica'@'127.0.0.1'")
        ->and(implode("\n", $there->uploads()))->toContain("user=coresmith_replica\npassword=\"{$replica->password}\"", 'sql_mode = "NO_ENGINE_SUBSTITUTION"')
        ->and(implode("\n", preg_grep('/--unit=coresmith-replica-mysql/', $there->commands()) ?: []))->toContain(implode(' ', array_map(escapeshellarg(...), $copies)))
        ->and(replicaSaid($live, "'10.206.0.2'"))->toBeTrue()
        ->and(replicaSaid($live, 'SELECT @@log_bin'))->toBe($restarts)
        ->and(array_key_first(preg_grep('/bind-address/', $there->commands()) ?: []))->toBeLessThan(array_key_first(preg_grep('/systemctl enable --now/', $there->commands()) ?: []));
})->with([
    'MySQL' => ['ubuntu', MYSQL_REPLICA_FACTS, ['mysql', '/etc/mysql/mysql.conf.d/zz-coresmith-replica.cnf', '10.206.0.1', '0', '0', '2', 'ON', '1073741824', '/etc/mysql/conf.d/coresmith-carried.cnf'], false],
    'MariaDB, whose log is off' => ['debian', str_replace(['800 0', ' ROW', '8.0.44'], ['1108 0', ' off', '11.8.3-MariaDB'], MYSQL_REPLICA_FACTS), ['mysql', '/etc/mysql/mariadb.conf.d/zz-coresmith-replica.cnf', '10.206.0.1', '0', '0', '2', 'ON', '1073741824', '/etc/mysql/mariadb.conf.d/coresmith-carried.cnf'], true],
]);

test('a replica of MySQL 8.4 on Rocky or Alma 9 turns on the same stream before it installs and brings an older one up to it, and one of 8.0 goes back to the usual', function (string $release, bool $stream) {
    Queue::fake([KeepReplica::class, LinkServers::class]);
    [$server, $other] = mysqlReplicaServers('rocky');
    collect([$server, $other])->each(fn(Server $each) => $each->forceFill(['os_version' => '9.8'])->save());
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::STARTING, 'password' => null, 'major' => null, 'copied_at' => null]);
    $live = (new FakeSSHTransport)->respondTo('@@facts', str_replace('release 8.0.44', "release {$release}", MYSQL_REPLICA_FACTS))->respondTo('say "allowed', "coresmith-replica: allowed 1\n");
    $there = (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE);
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new StartReplica($replica), 'handle']);

    $enable = array_key_first(preg_grep('/module enable/', $there->commands()) ?: []);
    $reset = array_key_first(preg_grep('/module reset mysql/', $there->commands()) ?: []);
    $install = array_key_first(preg_grep('/install.*mysql-server/', $there->commands()) ?: []);
    expect($enable !== null)->toBe($stream)->and($reset !== null)->toBe(!$stream)->and($install)->not->toBeNull()
        ->and($stream ? $enable < $install && str_contains($there->commands()[$enable], "'mysql:8.4'") : $reset < $install)->toBeTrue()
        ->and(str_contains($there->commands()[$install], 'distro-sync ' . MysqlVersions::PACKAGES))->toBe($stream);
})->with(['8.4' => ['8.4.13', true], '8.0' => ['8.0.44', false]]);

test("after a switch, what MySQL kept from before an upgrade goes from the old server with MySQL's own steps", function () {
    Queue::fake();
    [$server, $other] = mysqlReplicaServers('rocky');
    collect([$server, $other])->each(fn(Server $each) => $each->forceFill(['os_version' => '9.8'])->save());
    $replica = mysqlReplicaOf($server, $other, ['major' => 804, 'switch' => ['step' => null, 'stopped' => false, 'old' => 800]]);
    [$live, $there] = [(new FakeSSHTransport)->respondTo('@@live', "@@live 1 804\n@@follows streaming 0 0\n"), new FakeSSHTransport];
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new KeepReplica($replica), 'handle']);

    expect(replicaSaid($there, 'rm -rf "${kept:?}$old"'))->toBeTrue()
        ->and(replicaSaid($there, "'upgrade' '800'"))->toBeTrue()
        ->and(replicaSaid($there, 'pg_lsclusters'))->toBeFalse()
        ->and($replica->refresh()->switch['old'])->toBeNull();
});

test('the second port is open only while MariaDB is copied', function () {
    Queue::fake();
    [$server, $other] = mysqlReplicaServers('debian');
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::STARTING]);
    $links = app(ServerLinks::class);

    expect($links->ports($server, $other))->toBe([3306, 3309])->and($links->ports($other, $server))->toBe([3306]);
    $replica->forceFill(['state' => DatabaseReplica::FOLLOWING])->save();
    expect($links->ports($server, $other))->toBe([3306]);
});

test('the card offers a replica for either engine, and says that MariaDB restarts once', function (string $system, string $engine, bool $restarts) {
    [$server, $other, $database] = mysqlReplicaServers($system);

    $this->actingAs(replicaOwner($server))->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('replica.state', 'off')
        ->where('replica.engine', $engine)
        ->where('replica.restarts', $restarts)
        ->where('replica.places', [['id' => $other->id, 'name' => 'db-02', 'reason' => null]]));
})->with([['ubuntu', 'MySQL', false], ['debian', 'MariaDB', true]]);

test("a MySQL replica's checks each minute, of the live server and of the copy, leave nothing in the audit log", function () {
    Queue::fake();
    [$server, $other] = mysqlReplicaServers();
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::COPYING, 'copied_at' => null, 'current_until' => null, 'bytes' => 1000]);
    $live = (new FakeSSHTransport)->respondTo('@@live', "@@live 1 800\n");
    $there = (new FakeSSHTransport)->respondTo('@@copying', "@@copying\n@@copied 420 1000\n@@down\n");
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new KeepReplica($replica), 'handle']);

    expect(replicaSaid($live, '@@live'))->toBeTrue()
        ->and(replicaSaid($there, '@@copying'))->toBeTrue()
        ->and(Activity::query()->where('description', SSHConnection::COMMAND_ACTIVITY)->get()->map(fn(Activity $activity): string => (string) $activity->properties['command'])->all())->toBe([]);
});

test('the copy shows how far it is, and then follows', function () {
    Queue::fake();
    [$server, $other, $database] = mysqlReplicaServers();
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::COPYING, 'copied_at' => null, 'current_until' => null, 'bytes' => 1000]);
    $run = function (string $live, string $there) use ($replica): DatabaseReplica {
        replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@live', $live), 'db-02' => (new FakeSSHTransport)->respondTo('@@copying', $there)]);
        app()->call([new KeepReplica($replica), 'handle']);

        return $replica->refresh();
    };

    $run("@@live 1 800\n", "@@copying\n@@copied 420 1000\n@@down\n");
    $this->actingAs(replicaOwner($server))->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.state', 'copying')->where('replica.progress', 42));

    expect($run(MYSQL_REPLICA_FOLLOWED, "@@copy done 1797490000\n@@replica 1 1797490000 1\n")->only(['state', 'behind', 'error']))->toBe(['state' => DatabaseReplica::FOLLOWING, 'behind' => 0, 'error' => null]);
    $this->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.address', ['here' => '127.0.0.1:3306', 'elsewhere' => '10.206.0.2:3306']));
});

test('a switch moves everything across, and the old server follows from where the new one began', function () {
    Queue::fake();
    [$server, $other, $shop] = mysqlReplicaServers();
    $app = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'env_variables' => "DB_CONNECTION=mysql\nDB_HOST=127.0.0.1", 'current_release' => '20261216-090000']);
    $shop->applications()->attach($app);
    DatabaseEngine::factory()->for($server)->create(['type' => DatabaseType::Mysql, 'version' => '8.0.44', 'max_connections' => 180, 'memory_mb' => 512]);
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::ON, 'line' => 'line', 'bucket' => 'bucket', 'folder' => 'folder']);
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $live = (new FakeSSHTransport)->respondTo('@@live', MYSQL_REPLICA_FOLLOWED)->respondTo('say "stopped', "coresmith-replica: stopped binlog.000012:4711\n")->respondTo('say follows', "coresmith-replica: follows\n");
    $there = (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE)->respondTo('RESET $word ALL', "coresmith-replica: live 1797490000 binlog.000002:157\n");
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new SwitchToReplica($replica, false), 'handle']);

    $replica->refresh();
    expect($replica->switch['error'])->toBeNull()
        ->and($replica->only(['server_id', 'replica_server_id', 'state']))->toBe(['server_id' => $other->id, 'replica_server_id' => $server->id, 'state' => DatabaseReplica::FOLLOWING])
        ->and(replicaSaid($there, "'binlog.000012:4711'"))->toBeTrue()
        ->and(replicaSaid($live, "'10.206.0.2' 'binlog.000002:157'"))->toBeTrue()
        ->and($shop->refresh()->server_id)->toBe($other->id)
        ->and($app->refresh()->env_variables)->toContain('DB_HOST="10.206.0.2"')
        ->and(DatabaseEngine::query()->where('type', DatabaseType::Mysql)->sole()->only(['server_id', 'version', 'max_connections']))->toBe(['server_id' => $other->id, 'version' => '8.0.44', 'max_connections' => 180])
        ->and($history->refresh()->server_id)->toBe($other->id);
    Queue::assertPushed(RenewApplication::class, 1);
});

test('with history on, a switch links the old stretch at the point the replica reached, and the new one starts at the file the new server began', function (string $said, ?string $cut) {
    Queue::fake();
    [$server, $other] = mysqlReplicaServers();
    $destination = BackupDestination::factory()->for($server->team)->create();
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::ON, 'line' => 'line', 'bucket' => HistoryBucket::mark($destination), 'folder' => 'folder', 'last_piece' => '0000000012.0000000009.000000000600-000000004711']);
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $live = (new FakeSSHTransport)->respondTo('@@live', MYSQL_REPLICA_FOLLOWED)->respondTo('say "stopped', "coresmith-replica: stopped binlog.000012:4711\n")->respondTo('say follows', "coresmith-replica: follows\n");
    $there = (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE)->respondTo('RESET $word ALL', "coresmith-replica: live 1797490000 binlog.000002:157{$said}\n")->respondTo('echo "@@log $(value log_bin)', "@@log ON ROW\n");
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new SwitchToReplica($replica, false), 'handle']);

    $link = $history->refresh()->successors['line'] ?? [];
    expect($replica->refresh()->switch['error'])->toBeNull()
        ->and([$link['start'] ?? null, $link['cut'] ?? null, $link['last'] ?? null])->toBe([$cut === null ? null : 'binlog.000002', $cut, '0000000012.0000000009.000000000600-000000004711'])
        ->and(replicaSaid($there, "'binlog.000002'"))->toBe($cut !== null);
})->with(['it says where it got to' => [' binlog.000012:4711', 'binlog.000012:4711'], 'an older replica that does not' => ['', null], 'one that could not start a new file' => [' -', null]]);

test('a takeover starts the next stretch of history without joining it to the old one', function () {
    Queue::fake();
    [$server, $other] = mysqlReplicaServers();
    $destination = BackupDestination::factory()->for($server->team)->create();
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::ON, 'line' => 'line', 'bucket' => HistoryBucket::mark($destination), 'folder' => 'folder', 'last_piece' => '0000000012.0000000009.000000000600-000000004711']);
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $server->forceFill(['unreachable_since' => now()->subMinutes(4)])->save();
    replicaReach(['db-01' => (new FakeSSHTransport)->refuseConnections(), 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE)->respondTo('RESET $word ALL', "coresmith-replica: live 1797490000 binlog.000002:157 binlog.000012:4711\n")->respondTo('echo "@@log $(value log_bin)', "@@log ON ROW\n")]);

    app()->call([new SwitchToReplica($replica, true), 'handle']);

    expect($history->refresh()->server_id)->toBe($other->id)->and($history->line)->not->toBe('line')->and($history->successors)->toBeNull();
});

test('a replica that lacks the last changes never takes over: the first server takes writes again', function () {
    Queue::fake();
    [$server, $other, $shop] = mysqlReplicaServers();
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $live = (new FakeSSHTransport)->respondTo('@@live', MYSQL_REPLICA_FOLLOWED)->respondTo('say "stopped', "coresmith-replica: behind\n", 3);
    $there = (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE);
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new SwitchToReplica($replica, false), 'handle']);

    expect($replica->refresh()->only(['server_id', 'state']))->toBe(['server_id' => $server->id, 'state' => DatabaseReplica::FOLLOWING])
        ->and($replica->switch['error'])->toBe("The replica didn't get the last changes within a minute, so nothing changed.")
        ->and($shop->refresh()->server_id)->toBe($server->id)
        ->and(replicaSaid($there, 'RESET $word ALL'))->toBeFalse();
});

test('without its server the replica takes over with what it has, and the old server is copied afresh', function () {
    Queue::fake();
    [$server, $other, $shop] = mysqlReplicaServers();
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $server->forceFill(['unreachable_since' => now()->subMinutes(4)])->save();
    replicaReach(['db-01' => (new FakeSSHTransport)->refuseConnections(), 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE)->respondTo('RESET $word ALL', "coresmith-replica: live 1797490000 binlog.000002:157\n")]);

    app()->call([new SwitchToReplica($replica, true), 'handle']);

    expect($replica->refresh()->only(['server_id', 'replica_server_id', 'state']))->toBe(['server_id' => $other->id, 'replica_server_id' => $server->id, 'state' => DatabaseReplica::RETURNING])
        ->and($replica->current_until->getTimestamp())->toBe(1797490000)
        ->and($shop->refresh()->server_id)->toBe($other->id);

    $back = (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE)->respondTo('@@copying', "@@down\n");
    replicaReach(['db-01' => $back, 'db-02' => (new FakeSSHTransport)->respondTo('@@facts', str_replace('server_id 1', 'server_id 2', MYSQL_REPLICA_FACTS))->respondTo('say "allowed', "coresmith-replica: allowed 2\n")]);
    app()->call([new KeepReplica($replica), 'handle']);
    app()->call([new StartReplica($replica, true), 'handle']);
    expect($replica->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseReplica::COPYING, 'error' => null])
        ->and(replicaSaid($back, "'10.206.0.2' '1' '0' '3'"))->toBeTrue()
        ->and(replicaSaid($back, 'say taken'))->toBeFalse();
});

test('databases that Coresmith did not make are never copied over', function () {
    [$server, $other] = mysqlReplicaServers();
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::STARTING, 'password' => null, 'copied_at' => null]);
    $there = (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE)->respondTo('say taken', "coresmith-replica: taken\n", 3);
    replicaReach(['db-01' => (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_FACTS)->respondTo('say "allowed', "coresmith-replica: allowed 1\n"), 'db-02' => $there]);

    app()->call([new StartReplica($replica), 'handle']);

    expect($replica->refresh()->only(['state', 'error']))->toBe(['state' => DatabaseReplica::FAILED, 'error' => "MySQL on db-02 wasn't installed by Coresmith or already holds databases, so db-02 can't keep a replica. Pick another server."])
        ->and(replicaSaid($there, '--unit=coresmith-replica-mysql'))->toBeFalse();
});

test('removing it clears the second server, and MariaDB keeps no log that nothing needs', function (string $system, bool $handed) {
    Queue::fake();
    [$server, $other, $shop] = mysqlReplicaServers($system);
    $replica = mysqlReplicaOf($server, $other);
    $live = (new FakeSSHTransport)->respondTo('@@live', MYSQL_REPLICA_FOLLOWED)->respondTo('say handed', $handed ? "coresmith-replica: handed\n" : '');
    $there = new FakeSSHTransport;
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    $this->actingAs(replicaOwner($server))->delete(route('servers.databases.replica.destroy', [$server, $shop]))->assertSessionHas('success', 'Removing the replica from db-02.');
    app()->call([new EndReplica($replica), 'handle']);

    expect(DatabaseReplica::query()->exists())->toBeFalse()
        ->and(replicaSaid($there, 'autoremove --purge'))->toBeTrue()
        ->and(replicaSaid($live, "DROP USER IF EXISTS 'coresmith_replica'"))->toBeFalse()
        ->and(replicaSaid($live, 'coresmith_replica'))->toBeTrue()
        ->and(replicaSaid($live, 'binlog_expire_logs_seconds = 3600'))->toBe($handed);
})->with([['ubuntu', false], ['debian', true]]);

test('one pair of servers can hold a replica of each kind', function () {
    Queue::fake();
    [$server, $other, $shop] = mysqlReplicaServers();
    $blog = ManagedDatabase::factory()->postgres()->for($server)->for($server->team)->create(['name' => 'blog', 'status' => ManagedDatabase::READY]);
    $owner = replicaOwner($server);
    $postgres = replicaOf($server, $other);
    $mysql = mysqlReplicaOf($server, $other);
    $links = app(ServerLinks::class);

    expect($links->ports($server, $other))->toEqualCanonicalizing([3306, 5432])
        ->and((new ServerUnreachableNotification($server, 'Connection refused.'))->toMail($owner)->render()->toHtml())->toContain('db-02 has a replica of its MySQL and PostgreSQL databases. Open one of them to switch to it.');

    $postgres->forceFill(['replica_server_id' => tap(Server::factory()->for($server->team)->active()->create(['name' => 'db-03']))->delete()->id])->save();
    expect($links->removal($server))->toBe('MySQL on db-01 has a replica on db-02. Switch to it, or remove the replica first.');

    collect([$postgres, $mysql])->each(fn(DatabaseReplica $replica) => $replica->forceFill(['server_id' => $other->id, 'replica_server_id' => $server->id, 'switched_at' => now()])->save());
    collect([$shop, $blog])->each(fn(ManagedDatabase $database) => $database->forceFill(['server_id' => $other->id])->save());
    $this->actingAs($owner);
    $this->get(route('servers.databases.show', [$server, 'shop']))->assertRedirect(route('servers.databases.show', [$other, $shop]));
    $this->get(route('servers.databases.show', [$server, 'blog']))->assertRedirect(route('servers.databases.show', [$other, $blog]));
});

test("a replica on Ubuntu of a server on Oracle's 8.4 gets Oracle's 8.4, kept to this machine before it starts, and one of 8.0 gets Ubuntu's own with Oracle's repository cleared", function (string $release, bool $oracle) {
    Queue::fake([KeepReplica::class, LinkServers::class]);
    [$server, $other] = mysqlReplicaServers('ubuntu');
    $replica = mysqlReplicaOf($server, $other, ['state' => DatabaseReplica::STARTING, 'password' => null, 'major' => null, 'copied_at' => null]);
    $live = (new FakeSSHTransport)->respondTo('@@facts', str_replace('release 8.0.44', "release {$release}", MYSQL_REPLICA_FACTS))->respondTo('say "allowed', "coresmith-replica: allowed 1\n");
    $there = (new FakeSSHTransport)->respondTo('@@facts', MYSQL_REPLICA_THERE);
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    app()->call([new StartReplica($replica), 'handle']);

    $install = (string) collect($there->commands())->first(fn(string $command): bool => str_contains($command, 'repo.mysql.com') || str_contains($command, "install -y --no-install-recommends 'mysql-server'"));
    expect(str_contains($install, 'fetch 804 && onto 804'))->toBe($oracle)
        ->and(str_contains($install, 'dpkg --print-architecture'))->toBe($oracle)
        ->and(str_contains($install, "install -y --no-install-recommends 'mysql-server'"))->toBe(!$oracle)
        ->and(collect($there->commands())->contains(fn(string $command): bool => str_contains($command, 'dnf -y -q module')))->toBeFalse();
})->with(['8.4' => ['8.4.13', true], '8.0' => ['8.0.44', false]]);

test("removing a replica that ran Oracle's 8.4 also removes Oracle's packages and repository, and leaves other systems as they were", function (string $version, bool $oracle) {
    [$server, $other] = mysqlReplicaServers('ubuntu');
    $other->forceFill(['os_version' => $version])->save();
    $transport = new FakeSSHTransport;

    app(MysqlReplica::class)->forget((new SSHConnection($other->fresh(), $transport))->connect(), 804, true);

    $command = (string) collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'autoremove --purge'));
    expect(str_contains($command, 'leave() {'))->toBe($oracle)->and($command)->toContain('! declare -F leave > /dev/null || leave');
})->with(['Ubuntu 24.04' => ['24.04', true], 'Ubuntu 26.04' => ['26.04', false]]);
