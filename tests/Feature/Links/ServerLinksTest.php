<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Events\DeploymentSucceeded;
use App\Jobs\CreateDatabase;
use App\Jobs\DeployApplication;
use App\Jobs\LinkServers;
use App\Jobs\MoveApplication;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\AppPause;
use App\Services\Database\DatabaseConnections;
use App\Services\Deployment\AppSettings;
use App\Services\Links\LinkAddresses;
use App\Services\Links\ServerLinks;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeSSHTransport;

function linkedServer(Team $team, string $name, array $attributes = []): Server
{
    return Server::factory()->for($team)->active()->create(['name' => $name, 'os_name' => 'ubuntu', 'ssh_user' => 'root', 'host_key_fingerprint' => null, 'public_addresses' => ['ipv4' => $name === 'db-01' ? '203.0.113.1' : '203.0.113.2', 'ipv6' => []], ...$attributes]);
}

function linkedDatabase(Server $server, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'db_user' => 'shop', 'db_password' => 'sekret', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function linkedApp(Server $server, string $name = 'shop', array $attributes = []): Application
{
    return Application::factory()->for($server)->for($server->team)->create(['name' => $name, 'slug' => $name, 'env_variables' => 'DB_CONNECTION=mysql', ...$attributes]);
}

function linkedMember(Team $team, TeamRole $role = TeamRole::Owner, bool $everything = true): User
{
    $user = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($user, ['role' => $role->value, 'sees_everything' => $everything]);

    return $user->fresh();
}

/**
 * @return array<string, FakeSSHTransport>
 */
function linkedTransports(Server ...$servers): array
{
    $transports = [];

    foreach ($servers as $server) {
        $key = strtoupper(substr($server->name, 0, 3)) . 'KEY=';
        $transports[$server->name] = (new FakeSSHTransport)->respondTo('command -v wg', "/usr/bin/wg\n")->respondTo('wg pubkey', "{$key}\n");
    }

    foreach ($transports as $name => $transport) {
        foreach (array_keys($transports) as $other) {
            $other === $name || $transport->respondTo('latest-handshakes', strtoupper(substr($other, 0, 3)) . "KEY=\t" . now()->getTimestamp() . "\n");
        }
    }

    SSHConnectionManager::createTransportUsing(fn(Server $server): FakeSSHTransport => $transports[$server->name]);

    return $transports;
}

function linkNow(): void
{
    app()->call([new LinkServers(ServerLink::query()->sole()), 'handle']);
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test("a database made for an app on another server goes into the app's variables at its private address, and the servers are linked", function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $shop = linkedApp($apps);

    $this->actingAs(linkedMember($team))->post(route('servers.databases.store', $databases), ['type' => 'postgresql', 'application_id' => $shop->id, 'privilege_level' => 'standard'])->assertSessionHasNoErrors();

    $database = ManagedDatabase::query()->sole();
    $link = ServerLink::query()->sole();
    expect($database->server_id)->toBe($databases->id)
        ->and($databases->fresh()->link_address)->toBe('10.206.0.1')
        ->and($apps->fresh()->link_address)->toBeNull()
        ->and($shop->fresh()->env_variables)->toContain('DB_HOST="10.206.0.1"')->toContain('DB_PORT="5432"')
        ->and($link->only(['database_server_id', 'app_server_id', 'state']))->toBe(['database_server_id' => $databases->id, 'app_server_id' => $apps->id, 'state' => ServerLink::LINKING]);
    Queue::assertPushed(CreateDatabase::class);
    Queue::assertPushed(LinkServers::class, fn(LinkServers $job): bool => $job->link->is($link));
});

test('an app and a database on one server need no link', function () {
    Queue::fake();
    $server = linkedServer(Team::factory()->create(), 'db-01');
    $shop = linkedApp($server);

    app(DatabaseConnections::class)->connect($shop, linkedDatabase($server));

    expect($shop->fresh()->env_variables)->toContain('DB_HOST="127.0.0.1"')
        ->and(ServerLink::query()->count())->toBe(0)
        ->and($server->fresh()->link_address)->toBeNull();
    Queue::assertNotPushed(LinkServers::class);
});

test('a new link needs someone who can change both servers, and one that is there needs no more than before', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $developer = linkedMember($team, TeamRole::Developer, false);
    $database = linkedDatabase($databases, ['created_by' => $developer->id]);
    $links = app(ServerLinks::class);
    $apps->forceFill(['created_by' => $developer->id])->save();

    expect($links->refusal($developer, $databases, $apps->fresh()))->toBe('Coresmith has to link web-01 to db-01 first. Ask someone who can change both servers.')
        ->and($links->refusal(linkedMember($team), $databases, $apps))->toBeNull()
        ->and($links->refusal($developer, $databases, $databases))->toBeNull();

    $this->actingAs($developer)->get(route('servers.applications.create', $apps))->assertInertia(fn(AssertableInertia $page) => $page->where('databases.choices', []));

    ServerLink::query()->create(['database_server_id' => $databases->id, 'app_server_id' => $apps->id, 'state' => ServerLink::LINKED]);
    expect($links->refusal($developer, $databases, $apps))->toBeNull();
    $this->actingAs($developer)->get(route('servers.applications.create', $apps))->assertInertia(fn(AssertableInertia $page) => $page->where('databases.choices', [['value' => "existing:{$database->id}", 'name' => 'shop', 'type' => 'postgresql', 'server' => 'db-01']]));
});

test("an app is offered the team's databases wherever they are, its own server's first, but never a Redis without a password", function () {
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    linkedDatabase($databases, ['name' => 'accounts']);
    linkedDatabase($apps, ['name' => 'local']);
    linkedDatabase($databases, ['type' => DatabaseType::Redis, 'name' => 'shared', 'port' => ManagedDatabase::SHARED_REDIS_PORT, 'db_password' => null]);
    linkedDatabase($databases, ['type' => DatabaseType::Redis, 'name' => 'queue', 'port' => 6380]);
    linkedDatabase($databases, ['name' => 'broken', 'status' => ManagedDatabase::FAILED]);
    linkedDatabase(linkedServer(Team::factory()->create(), 'theirs'), ['name' => 'theirs']);
    linkedDatabase(Server::factory()->for($team)->create(['name' => 'new-01']), ['name' => 'unready']);

    $this->actingAs(linkedMember($team))->get(route('servers.applications.create', $apps))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('databases.choices', fn($choices): bool => collect($choices)->map(fn(array $choice): array => [$choice['name'], $choice['server']])->all() === [['local', null], ['accounts', 'db-01'], ['queue', 'db-01']]));
});

test('both servers get keys, each other as peers, and the database server lets the link in on that port only', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    app(DatabaseConnections::class)->connect(linkedApp($apps), linkedDatabase($databases));
    ['db-01' => $db, 'web-01' => $web] = linkedTransports($databases, $apps);

    linkNow();

    $link = ServerLink::query()->sole();
    $said = fn(FakeSSHTransport $transport): string => implode("\n", $transport->commands());
    expect($link->state)->toBe(ServerLink::LINKED, (string) $link->error)
        ->and($link->linked_at)->not->toBeNull()
        ->and($databases->fresh()->link_key)->toBe('DB-KEY=')
        ->and($apps->fresh()->link_address)->toBe('10.206.0.2')
        ->and($said($db))->toContain("'10.206.0.1' '51872' 'WEBKEY= 10.206.0.2 203.0.113.2:51872'")
        ->and($said($web))->toContain("'10.206.0.2' '51872' 'DB-KEY= 10.206.0.1 203.0.113.1:51872'")
        ->and($said($db))->toContain("'10.206.0.1' '5432'")->toContain('ufw allow 51872/udp')->toContain('ufw allow in on coresmith-link to any port 5432 proto tcp')
        ->and($said($web))->not->toContain('to any port 5432')->toContain('/dev/tcp/10.206.0.1/5432');
});

test('a second database on servers that are linked already waits for its own port', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $shop = linkedApp($apps);
    $links = app(ServerLinks::class);
    app(DatabaseConnections::class)->connect($shop, linkedDatabase($databases));
    linkedTransports($databases, $apps);
    expect($links->unready($shop))->toHaveCount(1);

    linkNow();
    expect($links->unready($shop))->toBeEmpty()->and(ServerLink::query()->sole()->ports)->toBe([5432]);

    app(DatabaseConnections::class)->connect($shop, linkedDatabase($databases, ['type' => DatabaseType::Redis, 'name' => 'cache', 'port' => 6390]));
    expect($links->unready($shop))->toHaveCount(1)->and($links->bring($shop))->toBeNull()->and($links->unready($shop))->toBeEmpty()->and(ServerLink::query()->sole()->ports)->toBe([5432, 6390]);

    ServerLink::query()->update(['ports' => null]);
    expect($links->unready($shop))->toBeEmpty();
});

test('a link that fails says what to do, and trying again needs someone who can change both servers', function (Closure $break, string $error) {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $database = linkedDatabase($databases);
    app(DatabaseConnections::class)->connect(linkedApp($apps), $database);
    $transports = linkedTransports($databases, $apps);
    $break($transports, $databases, $apps);

    linkNow();

    $link = ServerLink::query()->sole();
    expect($link->state)->toBe(ServerLink::FAILED)->and($link->error)->toBe($error);

    $owner = linkedMember($team);
    $this->actingAs($owner)->get(route('servers.databases.show', [$databases, $database]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('connected.0.server', 'web-01')
        ->where('connected.0.link', ['state' => 'failed', 'error' => $error, 'retry' => route('servers.links.retry', [$databases, $link])])->etc());
    $this->actingAs(linkedMember($team, TeamRole::Member))->post(route('servers.links.retry', [$databases, $link]))->assertForbidden();
    $this->actingAs($owner)->post(route('servers.links.retry', [$apps, $link]))->assertNotFound();
    $this->actingAs($owner)->post(route('servers.links.retry', [$databases, $link]))->assertSessionHas('success', 'Linking web-01 to db-01.');
    expect($link->fresh()->only(['state', 'error']))->toBe(['state' => ServerLink::LINKING, 'error' => null]);
})->with([
    'no handshake' => [fn(array $transports) => $transports['web-01']->respondTo('latest-handshakes', "DB-KEY=\t0\n"), "web-01 and db-01 can't reach each other. Allow UDP 51872 into one of them in your provider's firewall, then try again."],
    'a closed port' => [fn(array $transports) => $transports['web-01']->respondTo('/dev/tcp/', '', 1), 'web-01 reaches db-01, but not its port 5432. Try again, and check the firewall on db-01 if it keeps happening.'],
    'a system it does not know' => [function (array $transports, Server $databases) {
        $databases->forceFill(['os_name' => 'arch'])->save();
        $transports['db-01']->respondTo('command -v wg', '');
    }, 'Servers can be linked on Ubuntu, Debian, Rocky Linux, AlmaLinux, Fedora and Amazon Linux, and one of these runs something else.'],
    'a command that fails' => [fn(array $transports) => $transports['db-01']->respondTo('systemd-socket-proxyd', 'Failed to start the socket', 1), "Coresmith couldn't finish linking web-01 to db-01. Failed to start the socket"],
]);

test('the last app to go takes the link with it, and one that stays keeps it', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $database = linkedDatabase($databases);
    [$shop, $admin] = [linkedApp($apps), linkedApp($apps, 'admin')];
    $connections = app(DatabaseConnections::class);
    $connections->connect($shop, $database);
    $connections->connect($admin, $database);
    $transports = linkedTransports($databases, $apps);
    linkNow();

    $connections->disconnect($shop, $database);
    linkNow();
    expect(ServerLink::query()->sole()->state)->toBe(ServerLink::LINKED);

    $transports['db-01']->respondTo("'link' '-'", "closed 5432\n");
    $connections->disconnect($admin, $database);
    Application::query()->update(['env_variables' => null]);
    linkNow();
    expect(ServerLink::query()->count())->toBe(0);

    foreach ($transports as $transport) {
        expect(implode("\n", $transport->commands()))->toContain("systemctl disable --now 'wg-quick@coresmith-link'")->toContain('ufw delete allow 51872/udp');
    }

    expect(implode("\n", $transports['db-01']->commands()))->toContain('ufw delete allow in on coresmith-link to any port 5432 proto tcp');
});

test('an hourly check makes a missing link, repairs the ones there are, and drops one nothing uses', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps, $idle] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01'), linkedServer($team, 'web-02')];
    linkedApp($apps)->databases()->attach(linkedDatabase($databases));
    $removed = linkedApp($idle, 'gone');
    $removed->databases()->attach(ManagedDatabase::query()->sole());
    $removed->delete();
    $unused = ServerLink::query()->create(['database_server_id' => $databases->id, 'app_server_id' => $idle->id, 'state' => ServerLink::LINKED]);

    app(ServerLinks::class)->sweep();

    expect(ServerLink::query()->count())->toBe(2)
        ->and(app(ServerLinks::class)->wanted($unused))->toBeFalse()
        ->and(app(ServerLinks::class)->wanted(ServerLink::between($databases, $apps)))->toBeTrue()
        ->and(app(ServerLinks::class)->ports($databases))->toBe([5432]);
    Queue::assertPushed(LinkServers::class, 2);
});

test('an app that still runs with the database it left keeps the link until it runs with the new one', function (string $framework, string $runs) {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $left = linkedDatabase($databases);
    $next = linkedDatabase($apps, ['name' => 'shop_new']);
    $shop = linkedApp($apps, 'shop', ['framework' => $framework, 'current_release' => '20261217-100000', 'env_variables' => 'APP_NAME=shop']);
    $connections = app(DatabaseConnections::class);
    $connections->connect($shop, $left);
    app(AppSettings::class)->started($shop, (string) $shop->env_variables);
    linkedTransports($databases, $apps);
    linkNow();

    $connections->disconnect($shop, $left);
    $connections->connect($shop, $next);
    linkNow();

    expect((string) $shop->fresh()->running_env)->toContain($runs)
        ->and(ServerLink::query()->sole()->state)->toBe(ServerLink::LINKED)
        ->and(app(ServerLinks::class)->ports($databases, $apps))->toBe([5432]);

    $this->actingAs(linkedMember($team))->delete(route('servers.destroy', $databases))->assertSessionHas('error', 'shop still runs with a database on db-01. Restart it with its new variables first.');

    Queue::fake();
    app(ServerLinks::class)->tidy($shop);
    Queue::assertNotPushed(LinkServers::class);

    app(AppSettings::class)->started($shop, (string) $shop->env_variables);
    event(new DeploymentSucceeded(Deployment::factory()->for($shop)->create(['server_id' => $apps->id, 'release' => $shop->current_release])));
    Queue::assertPushed(LinkServers::class, 1);
    linkNow();

    expect(ServerLink::query()->count())->toBe(0)->and(app(ServerLinks::class)->removal($databases))->toBeNull();
})->with([
    'a host and a port' => ['laravel', 'DB_HOST="10.206.0.1"'],
    'one address' => ['express', '@10.206.0.1:5432/shop'],
]);

test('an app whose variables still name the database it left keeps the link', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $database = linkedDatabase($databases);
    linkedDatabase($databases, ['name' => 'cache', 'type' => DatabaseType::Redis, 'port' => 6380]);
    $shop = linkedApp($apps, 'shop', ['current_release' => '20261217-100000']);
    $fresh = linkedApp($apps, 'fresh');
    $connections = app(DatabaseConnections::class);
    $connections->connect($shop, $database);
    $connections->connect($fresh, $database);
    linkedTransports($databases, $apps);
    $connections->disconnect($fresh, $database);
    $connections->disconnect($shop, $database);
    $fresh->update(['env_variables' => "DB_HOST=127.0.0.1\nDB_PORT=6380"]);
    linkNow();

    expect(ServerLink::query()->sole()->state)->toBe(ServerLink::LINKED)
        ->and(app(ServerLinks::class)->ports($databases))->toBe([5432])
        ->and(app(ServerLinks::class)->removal($databases))->toBe("shop's variables still point at a database on db-01. Change them first.");

    $databases->forceFill(['unreachable_since' => now()])->save();
    expect(app(ServerLinks::class)->removal($databases->fresh()))->toBeNull();
    $databases->forceFill(['unreachable_since' => null])->save();

    $database->delete();
    linkNow();
    expect(ServerLink::query()->count())->toBe(0);
});

test('each server in a team gets its own private address, and the way to reach it suits both ends', function () {
    $team = Team::factory()->create();
    $first = linkedServer($team, 'db-01');
    $second = linkedServer($team, 'web-01');
    $elsewhere = linkedServer(Team::factory()->create(), 'theirs');

    expect([LinkAddresses::of($first), LinkAddresses::of($second), LinkAddresses::of($first->fresh()), LinkAddresses::of($elsewhere)])->toBe(['10.206.0.1', '10.206.0.2', '10.206.0.1', '10.206.0.1']);

    $ends = fn(array $of, array $for): ?string => LinkAddresses::endpoint(
        new Server(['ip_address' => $of[0], 'public_addresses' => ['ipv4' => $of[1], 'ipv6' => $of[2]]]),
        new Server(['ip_address' => $for[0], 'public_addresses' => ['ipv4' => $for[1], 'ipv6' => $for[2]]]),
    );

    expect($ends(['203.0.113.1', '203.0.113.1', []], ['203.0.113.2', '203.0.113.2', []]))->toBe('203.0.113.1:51872')
        ->and($ends(['2001:db8::1', null, ['2001:db8::1']], ['2001:db8::2', null, ['2001:db8::2']]))->toBe('[2001:db8::1]:51872')
        ->and($ends(['203.0.113.1', '203.0.113.1', ['2001:db8::1']], ['2001:db8::2', null, ['2001:db8::2']]))->toBe('[2001:db8::1]:51872')
        ->and($ends(['192.168.0.10', '198.51.100.7', []], ['192.168.0.11', '198.51.100.7', []]))->toBe('192.168.0.10:51872')
        ->and($ends(['127.0.0.1', null, []], ['203.0.113.2', '203.0.113.2', []]))->toBeNull();
});

test('a restore can stop the apps connected from other servers, and no others', function () {
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $database = linkedDatabase($databases);
    [$shop, $other, $beside] = [linkedApp($apps, 'shop', ['current_release' => '20261201-090000']), linkedApp($apps, 'other', ['current_release' => '20261201-090000']), linkedApp($databases, 'beside', ['current_release' => '20261201-090000'])];
    $shop->databases()->attach($database);
    $owner = linkedMember($team);

    $this->actingAs($owner)->get(route('servers.databases.show', [$databases, $database]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('apps', fn($listed): bool => collect($listed)->pluck('name')->all() === ['beside', 'shop on web-01'])->etc());

    expect(AppPause::of($databases->id, [$shop->id, $other->id, $beside->id]))->isEmpty()->toBeFalse()
        ->and(Application::query()->near($databases->id, $database->id)->pluck('name')->sort()->values()->all())->toBe(['beside', 'shop'])
        ->and(Application::query()->near($databases->id)->whereKey($other->id)->exists())->toBeFalse();
});

test("a moving app's link stays on the server it leaves until it has left, and its variables follow it", function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $from, $to] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01'), linkedServer($team, 'web-02')];
    $shop = linkedApp($from);
    $database = linkedDatabase($databases);
    $connections = app(DatabaseConnections::class);
    $connections->connect($shop, $database);
    $links = app(ServerLinks::class);
    $old = ServerLink::query()->sole();

    $move = ApplicationMove::query()->create(['application_id' => $shop->id, 'team_id' => $team->id, 'from_server_id' => $from->id, 'to_server_id' => $to->id, 'state' => ApplicationMove::DEPLOYING, 'snapshot' => []]);
    $shop->forceFill(['server_id' => $to->id])->save();
    $connections->follow($shop->fresh(), $from);

    $new = ServerLink::between($databases, $to);
    expect($new)->not->toBeNull()->and($links->wanted($new))->toBeTrue()->and($links->wanted($old))->toBeTrue()
        ->and($shop->fresh()->env_variables)->toContain('DB_HOST="10.206.0.1"');

    $shop->delete();
    expect($links->wanted($old))->toBeFalse()->and($links->wanted($new))->toBeFalse()->and($links->removal($databases))->toBeNull();
    $shop->restore();

    $move->forceFill(['state' => ApplicationMove::FINISHED, 'finished_at' => now()])->save();
    expect($links->wanted($old))->toBeFalse()->and($links->wanted($new))->toBeTrue();

    $shop->forceFill(['server_id' => $databases->id])->save();
    $connections->follow($shop->fresh());
    expect($shop->fresh()->env_variables)->toContain('DB_HOST="127.0.0.1"')->and($links->wanted($new))->toBeFalse();
});

test('the move dialog says which databases stay on other servers', function () {
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    linkedServer($team, 'web-02');
    [$shop, $local] = [linkedApp($apps), linkedApp($apps, 'local')];
    $shop->databases()->attach([linkedDatabase($databases)->id, linkedDatabase($databases, ['type' => DatabaseType::Redis, 'name' => 'shop_redis', 'port' => 6380])->id]);
    $local->databases()->attach(linkedDatabase($apps, ['name' => 'local']));
    $this->actingAs(linkedMember($team));
    linkedTransports($databases, $apps);

    $this->getJson(route('servers.applications.move.check', [$apps, $shop]))->assertJsonPath('stays', ['shop and shop_redis stay on db-01. shop keeps using them.'])->assertJsonPath('copies', []);
    $this->getJson(route('servers.applications.move.check', [$apps, $local]))->assertJsonPath('stays', []);

    $shop->databases()->detach(ManagedDatabase::query()->where('name', 'shop_redis')->sole());
    $this->getJson(route('servers.applications.move.check', [$apps, $shop]))->assertJsonPath('stays', ['shop stays on db-01. shop keeps using it.']);
});

test('a move waits for the new server to be linked, and goes back when it cannot be', function (bool $reaches) {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $from, $to] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01'), linkedServer($team, 'web-02')];
    $shop = linkedApp($to);
    $shop->databases()->attach(linkedDatabase($databases));
    $move = ApplicationMove::query()->create(['application_id' => $shop->id, 'team_id' => $team->id, 'from_server_id' => $from->id, 'to_server_id' => $to->id, 'state' => ApplicationMove::DEPLOYING, 'snapshot' => ['server_id' => $from->id, 'slug' => 'shop', 'base_port' => 8000]]);
    $transports = linkedTransports($databases, $from, $to);
    $transports['web-02']->respondTo('latest-handshakes', "DB-KEY=\t" . ($reaches ? now()->getTimestamp() : 0) . "\n");

    app()->call([new MoveApplication($move), 'handle']);

    expect($move->fresh()->state)->toBe($reaches ? ApplicationMove::DEPLOYING : ApplicationMove::FAILED)
        ->and($move->fresh()->failure)->toBe($reaches ? null : "web-02 and db-01 can't reach each other. Allow UDP 51872 into one of them in your provider's firewall, then try again.")
        ->and($shop->fresh()->server_id)->toBe($reaches ? $to->id : $from->id);
    $reaches ? Queue::assertPushed(DeployApplication::class) : Queue::assertNotPushed(DeployApplication::class);
})->with([true, false]);

test("a server whose databases other servers' apps use can't be removed, and deleting the database frees it", function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $database = linkedDatabase($databases);
    app(DatabaseConnections::class)->connect(linkedApp($apps), $database);
    linkedTransports($databases, $apps);
    $this->actingAs(linkedMember($team));

    $this->delete(route('servers.destroy', $databases))->assertSessionHas('error', 'Apps on web-01 use a database on db-01. Connect them to another one first.');
    expect($databases->fresh()->trashed())->toBeFalse();

    Queue::fake();
    $this->delete(route('servers.databases.destroy', [$databases, $database]), ['confirm' => 'shop'])->assertSessionHas('success');
    Queue::assertPushed(LinkServers::class);
    expect(app(ServerLinks::class)->removal($databases))->toBeNull();
    linkNow();
    expect(ServerLink::query()->count())->toBe(0);
});

test('a working link stays as it was when Coresmith only lost touch with a server', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    app(DatabaseConnections::class)->connect(linkedApp($apps), linkedDatabase($databases));
    $transports = linkedTransports($databases, $apps);
    linkNow();
    $transports['web-01']->refuseConnections();

    linkNow();

    expect(ServerLink::query()->sole()->only(['state', 'error']))->toBe(['state' => ServerLink::LINKED, 'error' => null]);
});

test('a check that never got its turn leaves a working link alone, and ends one that was being made', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $link = ServerLink::query()->create(['database_server_id' => $databases->id, 'app_server_id' => $apps->id, 'state' => ServerLink::LINKED]);

    (new LinkServers($link))->failed(null);
    expect($link->fresh()->only(['state', 'error']))->toBe(['state' => ServerLink::LINKED, 'error' => null]);

    $link->forceFill(['state' => ServerLink::LINKING])->save();
    (new LinkServers($link))->failed(null);
    expect($link->fresh()->only(['state', 'error']))->toBe(['state' => ServerLink::FAILED, 'error' => 'Linking the servers stopped before it finished. Try again.']);
});

test('a server that can\'t be reached keeps its link on the list until it has been cleaned up', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $database = linkedDatabase($databases);
    $shop = linkedApp($apps);
    app(DatabaseConnections::class)->connect($shop, $database);
    $transports = linkedTransports($databases, $apps);
    linkNow();
    $transports['web-01']->refuseConnections();

    app(DatabaseConnections::class)->disconnect($shop, $database);
    $shop->update(['env_variables' => null]);
    linkNow();

    $gone = "systemctl disable --now 'wg-quick@coresmith-link'";
    expect(ServerLink::query()->count())->toBe(1)
        ->and(app(ServerLinks::class)->removal($databases))->toBeNull()
        ->and(implode("\n", $transports['db-01']->commands()))->toContain($gone);

    $again = linkedTransports($databases, $apps);
    linkNow();
    expect(ServerLink::query()->count())->toBe(0)->and(implode("\n", $again['web-01']->commands()))->toContain($gone);
});

test('a link that is needed now waits its turn on both servers', function () {
    Queue::fake();
    Sleep::fake(syncWithCarbon: true);
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    $shop = linkedApp($apps);
    app(DatabaseConnections::class)->connect($shop, linkedDatabase($databases));
    linkedTransports($databases, $apps);
    $job = new LinkServers(ServerLink::query()->sole());
    $busy = Cache::lock($job->middleware()[1]->getLockKey($job), 3600);
    $busy->get();

    expect(app(ServerLinks::class)->bring($shop))->toBe('Coresmith is still working on the links of web-01 or db-01. Try again in a few minutes.')
        ->and(ServerLink::query()->sole()->state)->toBe(ServerLink::LINKING);

    $busy->release();
    linkedTransports($databases, $apps);
    expect(app(ServerLinks::class)->bring($shop))->toBeNull()
        ->and(ServerLink::query()->sole()->state)->toBe(ServerLink::LINKED)
        ->and($busy->get())->toBeTrue();
});

test('servers with no kind of address in common say so', function () {
    Queue::fake();
    $team = Team::factory()->create();
    $databases = linkedServer($team, 'db-01');
    $apps = linkedServer($team, 'web-01', ['ip_address' => '2001:db8::2', 'public_addresses' => ['ipv4' => null, 'ipv6' => ['2001:db8::2']]]);
    app(DatabaseConnections::class)->connect(linkedApp($apps), linkedDatabase($databases));
    linkedTransports($databases, $apps)['web-01']->respondTo('latest-handshakes', "DB-KEY=\t0\n");

    linkNow();

    expect(ServerLink::query()->sole()->error)->toBe("web-01 and db-01 can't reach each other, because one has only IPv4 and the other only IPv6. Give one of them both, then try again.");
});

test('the hourly check leaves a server alone until it is ready', function () {
    Queue::fake();
    $team = Team::factory()->create();
    [$databases, $apps] = [linkedServer($team, 'db-01'), linkedServer($team, 'web-01')];
    linkedApp($apps)->databases()->attach(linkedDatabase($databases));
    $apps->forceFill(['status' => ServerStatus::Moving])->save();

    app(ServerLinks::class)->sweep();
    expect(ServerLink::query()->count())->toBe(0);
    Queue::assertNotPushed(LinkServers::class);

    $apps->forceFill(['status' => ServerStatus::Active])->save();
    app(ServerLinks::class)->sweep();
    expect(ServerLink::query()->sole()->state)->toBe(ServerLink::LINKING);
    Queue::assertPushed(LinkServers::class, 1);
});
