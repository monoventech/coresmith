<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\ApplyEngineSettings;
use App\Jobs\BackupDatabase;
use App\Jobs\EndReplica;
use App\Jobs\KeepReplica;
use App\Jobs\LinkServers;
use App\Jobs\RenewApplication;
use App\Jobs\StartReplica;
use App\Jobs\SwitchToReplica;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\Team;
use App\Models\User;
use App\Notifications\EngineTroubleNotification;
use App\Notifications\ReplicaNotification;
use App\Notifications\ServerUnreachableNotification;
use App\Services\Database\EngineSettings;
use App\Services\Links\ServerLinks;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const REPLICA_FACTS = "@@facts x86_64 2.39\n@@disk 107374182400 10737418240\n@@engine 18 0 1073741824 0 replica\n@@least max_connections 150\n@@least max_worker_processes 8\n@@extension plpgsql\n@@extension vector\n";

const REPLICA_THERE = "@@facts x86_64 2.39\n@@disk 107374182400 10737418240\n";

/**
 * @return array{0: Server, 1: Server}
 */
function replicaServers(array $other = []): array
{
    $team = Team::factory()->create();
    $make = fn(string $name, string $address, array $more = []): Server => Server::factory()->for($team)->active()->create(['name' => $name, 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'os_version' => '24.04', 'public_addresses' => ['ipv4' => $address, 'ipv6' => []], 'link_address' => null, ...$more]);

    return [$make('db-01', '203.0.113.1'), $make('db-02', '203.0.113.2', $other)];
}

function replicaDatabase(Server $server, string $name = 'shop'): ManagedDatabase
{
    return ManagedDatabase::factory()->postgres()->for($server)->for($server->team)->create(['name' => $name, 'db_user' => "{$name}_app", 'db_password' => 'S3cretPassw0rd', 'host' => '127.0.0.1', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false]);
}

function replicaOwner(Server $server, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $server->team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $server->team_id])->save();

    return $user->fresh();
}

function replicaOf(Server $server, Server $other, array $attributes = []): DatabaseReplica
{
    foreach ([[$server, '10.206.0.1'], [$other, '10.206.0.2']] as [$each, $address]) {
        $each->forceFill(['link_address' => $address, 'link_key' => base64_encode(str_pad($each->name, 32, '='))])->save();
    }

    foreach ([[$server, $other], [$other, $server]] as [$databases, $apps]) {
        ServerLink::query()->updateOrCreate(['database_server_id' => $databases->id, 'app_server_id' => $apps->id], ['state' => ServerLink::LINKED, 'linked_at' => now()]);
    }

    return DatabaseReplica::factory()->create(['server_id' => $server->id, 'replica_server_id' => $other->id, ...$attributes]);
}

/**
 * @param  array<string, FakeSSHTransport>  $transports
 */
function replicaReach(array $transports): void
{
    $key = fn(string $name): string => base64_encode(str_pad($name, 32, '='));

    foreach ($transports as $name => $transport) {
        $transport->respondTo('wg pubkey', $key($name) . "\n")->respondTo('latest-handshakes', implode('', array_map(fn(string $other): string => "{$key($other)}\t" . now()->getTimestamp() . "\n", array_keys($transports))));
    }

    SSHConnectionManager::createTransportUsing(fn(Server $server): FakeSSHTransport => $transports[$server->name] ?? new FakeSSHTransport);
}

function replicaSaid(FakeSSHTransport $transport, string $needle): bool
{
    return str_contains(implode("\n", $transport->commands()), $needle);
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
    $this->get(route('servers.databases.create', $other))->assertInertia(fn(AssertableInertia $page) => $page->where('holds', ['server' => 'db-01', 'href' => route('servers.databases.index', $server), 'create_href' => route('servers.databases.create', $server)]));
    $this->get(route('servers.databases.index', $other))->assertInertia(fn(AssertableInertia $page) => $page->where('holds.server', 'db-01'));
    $this->get(route('servers.databases.index', $server))->assertInertia(fn(AssertableInertia $page) => $page->where('holds', null));

    expect(app(ServerLinks::class)->removal($other))->toBe('db-02 holds the replica of PostgreSQL on db-01. Remove the replica first.')
        ->and(app(ServerLinks::class)->removal($server))->toBe('PostgreSQL on db-01 has a replica on db-02. Remove the replica first.')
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
    $live = (new FakeSSHTransport)->respondTo('say "stopped', "coresmith-replica: stopped 0/D257098\n")->respondTo('say follows', "coresmith-replica: follows\n");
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
    $near->forceFill(['settings_at' => now()->addSecond()])->save();
    $far->forceFill(['settings_at' => now()->addSecond()])->save();
    $this->get(route('servers.databases.show', [$other, $shop]))->assertInertia(fn(AssertableInertia $page) => $page->where('replica.apps', []));
});

test('a replica that lacks the last changes never takes over: the first server starts again', function () {
    Queue::fake();
    [$server, $other] = replicaServers();
    $shop = replicaDatabase($server);
    $owner = replicaOwner($server);
    $replica = replicaOf($server, $other, ['state' => DatabaseReplica::SWITCHING]);
    $live = (new FakeSSHTransport)->respondTo('say "stopped', "coresmith-replica: stopped 0/D257098\n");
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

    $switch(true)->assertSessionHas('success', 'Switching to db-02.');
    $replica->refresh()->forceFill(['state' => DatabaseReplica::FOLLOWING])->save();
    $move->forceFill(['state' => ApplicationMove::CUT_OVER])->save();
    $switch(false)->assertSessionHas('success', 'Switching to db-02.');
});

test('removing it clears the second server and what the first kept for it', function () {
    Queue::fake();
    [$server, $other] = replicaServers(['meta' => ['installed_databases' => ['postgresql', 'mysql']]]);
    $shop = replicaDatabase($server);
    $replica = replicaOf($server, $other);
    [$live, $there] = [new FakeSSHTransport, new FakeSSHTransport];
    replicaReach(['db-01' => $live, 'db-02' => $there]);

    $this->actingAs(replicaOwner($server))->delete(route('servers.databases.replica.destroy', [$server, $shop]))->assertSessionHas('success', 'Removing the replica from db-02.');
    app()->call([new EndReplica($replica), 'handle']);

    expect(DatabaseReplica::query()->exists())->toBeFalse()
        ->and(replicaSaid($there, 'uninstalls "$major"'))->toBeTrue()
        ->and(replicaSaid($live, 'DROP ROLE IF EXISTS coresmith_replica'))->toBeTrue()
        ->and(replicaSaid($live, "'replica' '18' '0'"))->toBeTrue()
        ->and(replicaSaid($live, 'uninstalls "$major"'))->toBeFalse()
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
