<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\ChangeEngineVersion;
use App\Jobs\RemoveOldEngine;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\DatabasePool;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\EngineUpgradeNotification;
use App\Services\Database\AppPause;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\EngineWatch;
use App\Services\Database\MysqlOracle;
use App\Services\Database\MysqlUpgrade;
use App\Services\Database\MysqlVersions;
use App\Services\Database\PostgresDriver;
use App\Services\Database\PostgresExtensions;
use App\Services\Database\PostgresRedHat;
use App\Services\Database\PostgresRepository;
use App\Services\Database\PostgresUpgrade;
use App\Services\Database\PostgresVersions;
use App\Services\Database\Replica\MysqlReplicaScripts;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

function versionedServer(array $attributes = []): Server
{
    return Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'os_version' => '24.04', ...$attributes]);
}

function versionedDatabase(Server $server, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->postgres()->for($server)->for($server->team)->create(['name' => 'shop', 'db_user' => 'shop_app', 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function versionedEngine(Server $server, array $upgrade = [], string $version = '16.11'): DatabaseEngine
{
    return DatabaseEngine::factory()->for($server)->create(['version' => $version, 'isolated' => true, 'restarts_itself' => true, 'upgrade' => $upgrade === [] ? null : $upgrade]);
}

function versionedOwner(Server $server, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $server->team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $server->team_id])->save();

    return $user->fresh();
}

function versionedTransport(FakeSSHTransport $transport): FakeSSHTransport
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('the versions offered are the ones newer than what runs, on the systems they were tried on', function () {
    expect(PostgresVersions::newerThan('16.11'))->toBe([19, 18, 17])
        ->and(PostgresVersions::newerThan('19.0'))->toBe([])
        ->and(PostgresVersions::newerThan(null))->toBe([])
        ->and(PostgresVersions::canChangeOn(versionedServer()))->toBeTrue()
        ->and(PostgresVersions::canChangeOn(versionedServer(['os_name' => 'debian', 'os_version' => '11'])))->toBeFalse()
        ->and(PostgresVersions::canChangeOn(versionedServer(['os_name' => 'rocky', 'os_version' => '9.8'])))->toBeTrue()
        ->and(PostgresVersions::canChangeOn(versionedServer(['os_name' => 'amzn', 'os_version' => '2023'])))->toBeTrue()
        ->and(PostgresVersions::canChangeOn(versionedServer(['os_name' => 'fedora', 'os_version' => '44'])))->toBeFalse();
});

test('a new server starts on the version its system ships, unless that one is too old', function (string $system, string $version, array $offered, int $shipped) {
    $server = versionedServer(['os_name' => $system, 'os_version' => $version]);

    expect(PostgresVersions::toStartOn($server))->toBe($offered)->and(PostgresVersions::shippedOn($server))->toBe($shipped);

    foreach ($offered as $at => $major) {
        DatabaseEngine::startOn($server, $major);
        expect(DatabaseEngine::of($server, DatabaseType::Postgresql)->starts_on)->toBe($at === 0 ? null : $major);
    }
})->with([
    'Ubuntu 22.04' => ['ubuntu', '22.04', [14, 16, 17, 18, 19], 14],
    'Debian 13' => ['debian', '13', [17, 18, 19], 17],
    'Rocky 9' => ['rocky', '9.8', [18, 13, 16, 17, 19], 13],
    'AlmaLinux 10' => ['almalinux', '10.1', [16, 17, 18, 19], 16],
    'Amazon Linux' => ['amzn', '2023', [17, 18, 19], 17],
]);

test("a database's page shows the version it runs and what is newer, only where it can be changed", function () {
    Queue::fake();
    $server = versionedServer();
    $database = versionedDatabase($server);
    $app = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'power_state' => PowerState::Active]);
    $app->databases()->attach($database);
    Application::factory()->for($server)->for($server->team)->create(['name' => 'docs', 'power_state' => PowerState::Active]);
    $owner = versionedOwner($server);
    $this->actingAs($owner);

    $this->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('version', null));
    versionedEngine($server);

    $this->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('version.current', '16.11')->where('version.newer', [19, 18, 17])->where('version.state', null)->where('version.can_change', true)
        ->where('version.apps.0.name', 'docs')->where('version.apps.0.uses', false)->where('version.apps.1.uses', true));

    $this->actingAs(versionedOwner($server, TeamRole::Member))->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('version.can_change', false)->where('version.apps', []));
    $this->actingAs($owner)->get(route('servers.databases.show', [$server, versionedDatabase($server, ['name' => 'other', 'is_external' => true])]))->assertInertia(fn(AssertableInertia $page) => $page->where('version', null));
    $this->get(route('servers.databases.show', [$server, versionedDatabase($server, ['name' => 'words', 'type' => DatabaseType::Mysql])]))->assertInertia(fn(AssertableInertia $page) => $page->where('version', null));
});

test('an upgrade starts once, with the apps to stop, and says what it is doing', function () {
    Queue::fake();
    $server = versionedServer();
    $database = versionedDatabase($server);
    $app = Application::factory()->for($server)->for($server->team)->create();
    $engine = versionedEngine($server);
    $owner = versionedOwner($server);
    $address = route('servers.databases.engine.version.update', [$server, $database]);

    $this->actingAs($owner)->put($address, ['to' => 19, 'stop' => [$app->id]])->assertSessionHas('success', 'Upgrading PostgreSQL to 19.');
    Queue::assertPushed(ChangeEngineVersion::class, fn(ChangeEngineVersion $job): bool => [$job->from, $job->to, $job->back, $job->stop] === [16, 19, false, [$app->id]]);
    expect($engine->refresh()->upgrade)->toMatchArray(['state' => 'running', 'step' => 'queued', 'from' => 16, 'to' => 19, 'by' => $owner->id])->and($engine->changing())->toBeTrue();

    $this->put($address, ['to' => 19])->assertSessionHas('error', 'PostgreSQL on forge-01 is busy with something else. Try again once it\'s done.');
    Queue::assertPushed(ChangeEngineVersion::class, 1);
    $this->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page->where('version.state', 'running')->where('engine', fn($engine): bool => $engine === null || ($engine['changing'] === false && $engine['upgrading'] === true)));
});

test('an upgrade is refused for a version that is not newer, while a restore runs, or to someone who may not change the server', function () {
    Queue::fake();
    $server = versionedServer();
    $database = versionedDatabase($server);
    versionedEngine($server);
    $address = route('servers.databases.engine.version.update', [$server, $database]);

    $this->actingAs(versionedOwner($server, TeamRole::Member))->put($address, ['to' => 19])->assertForbidden();
    $this->actingAs(versionedOwner($server))->put($address, ['to' => 16])->assertSessionHasErrors(['to' => 'Pick one of the newer versions.']);
    $this->put($address, ['to' => 19, 'stop' => [Application::factory()->create()->id]])->assertSessionHasErrors('stop.0');
    $this->post(route('servers.databases.engine.version.back', [$server, $database]), ['name' => 'forge-01'])->assertNotFound();
    $database->forceFill(['restore' => ['state' => 'running']])->save();
    $this->put($address, ['to' => 19])->assertSessionHas('error');

    Queue::assertNothingPushed();
});

test('the upgrade installs, backs up, stops apps, switches and starts them again', function () {
    Notification::fake();
    $server = versionedServer();
    versionedDatabase($server);
    $app = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'power_state' => PowerState::Active, 'current_release' => '20261216-090000']);
    $owner = versionedOwner($server);
    $engine = versionedEngine($server);
    EngineUpgrade::claim($engine, 16, 19, false, (string) $owner->id);
    $transport = versionedTransport((new FakeSSHTransport)->respondTo('pg_upgradecluster', "coresmith-upgrade: done 19.0\n")->respondTo('engine postgresql', "engine postgresql up 2 100 19.0\n"));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 16, 19, false, [$app->id]);

    $order = array_values(array_filter(array_map(fn(string $command): ?string => match (true) {
        str_contains($command, 'apt-get') && str_contains($command, 'coresmith-postgresql') => 'install',
        str_contains($command, 'pg_dump') => 'back up',
        str_contains($command, 'pg_upgradecluster') => 'switch',
        default => null,
    }, $transport->commands())));
    $upgrade = $engine->refresh()->upgrade;

    expect($order)->toBe(['install', 'back up', 'switch'])
        ->and(collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'pg_upgradecluster')))->toContain('[ -z "$planted" ] || continue')->toContain(escapeshellarg(PostgresExtensions::SHADOWED))
        ->and($engine->version)->toBe('19.0')
        ->and($upgrade)->toMatchArray(['state' => 'done', 'error' => null, 'kept' => 16, 'step' => null, 'steps' => ['installing' => 'done', 'backing_up' => 'done', 'stopping' => 'done', 'switching' => 'done', 'starting' => 'done']])
        ->and(now()->diffInDays($upgrade['kept_until']))->toEqualWithDelta(7, 0.01)
        ->and($app->refresh()->power_state)->toBe(PowerState::Active)
        ->and(Activity::query()->where('description', 'engine_upgraded')->sole()->causer_id)->toBe($owner->id);
    Notification::assertSentTo($owner, EngineUpgradeNotification::class, fn(EngineUpgradeNotification $notification): bool => $notification->toMail($owner)->subject === 'PostgreSQL on forge-01 now runs 19.0' || $notification->toMail($owner)->subject === 'PostgreSQL on forge-01 now runs 19');
});

test('an engine change keeps sleeping apps that use its databases asleep until it is done, even with no running app to stop', function () {
    Notification::fake();
    $server = versionedServer();
    $database = versionedDatabase($server);
    $sleeper = Application::factory()->for($server)->for($server->team)->create(['name' => 'sleeper', 'power_state' => PowerState::Sleeping, 'current_release' => '20261216-090000']);
    $sleeper->databases()->attach($database->getKey());
    $owner = versionedOwner($server);
    $engine = versionedEngine($server);
    EngineUpgrade::claim($engine, 16, 19, false, (string) $owner->id);
    $transport = versionedTransport((new FakeSSHTransport)->respondTo('pg_upgradecluster', "coresmith-upgrade: done 19.0\n")->respondTo('engine postgresql', "engine postgresql up 2 100 19.0\n"));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 16, 19, false, []);

    $commands = collect($transport->commands());
    $disarmed = $commands->search("rm -f '/var/lib/coresmith-wake/{$sleeper->slug}'");
    $switched = $commands->search(fn(string $command): bool => str_contains($command, 'pg_upgradecluster'));
    $armed = $commands->keys()->last(fn(int $at): bool => str_starts_with($commands[$at], 'bash -c ') && str_contains($commands[$at], 'coresmith-wake'));

    expect($disarmed)->not->toBeFalse()
        ->and($disarmed)->toBeLessThan($switched)
        ->and($armed)->toBeGreaterThan($switched)
        ->and($engine->refresh()->upgrade)->toMatchArray(['state' => 'done', 'error' => null])
        ->and(array_keys($engine->upgrade['steps']))->not->toContain('stopping')
        ->and(AppPause::holds($sleeper))->toBeFalse()
        ->and($sleeper->fresh()->power_state)->toBe(PowerState::Sleeping);
});

test('an upgrade that is refused says why, and nothing after it runs', function (string $output, string $error) {
    Notification::fake();
    $server = versionedServer();
    versionedDatabase($server);
    $owner = versionedOwner($server);
    $engine = versionedEngine($server, ['kept' => 15, 'kept_until' => now()->addDay()->toIso8601String(), 'state' => 'done', 'back' => false]);
    EngineUpgrade::claim($engine, 16, 19, false, (string) $owner->id);
    $transport = versionedTransport((new FakeSSHTransport)->respondTo('coresmith-postgresql', $output, 3));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 16, 19, false, []);

    expect($engine->refresh()->upgrade)->toMatchArray(['state' => 'failed', 'error' => $error, 'kept' => 15])
        ->and($engine->version)->toBe('16.11')
        ->and(implode("\n", $transport->commands()))->not->toContain('pg_dump');
    Notification::assertSentTo($owner, EngineUpgradeNotification::class, fn(EngineUpgradeNotification $notification): bool => $notification->toMail($owner)->subject === 'Upgrading PostgreSQL on forge-01 failed');
})->with([
    'too little room' => ["coresmith-upgrade: room 5368709120 1073741824\n", "The upgrade needs 5\u{00A0}GB free on forge-01, for a second copy of the data, and 1\u{00A0}GB is free below the 85% where Coresmith stops. Free some space first."],
    'an extension it lacks' => ["coresmith-upgrade: missing timescaledb hll\n", "PostgreSQL 19 doesn't have timescaledb, hll, which databases here use. Nothing changed."],
    'no packages' => ["E: Failed to fetch\ncoresmith-upgrade: install E: Failed to fetch https://apt.postgresql.org\n", "Coresmith couldn't install PostgreSQL 19 on forge-01, so nothing changed. It said: Failed to fetch https://apt.postgresql.org"],
    'another 19 there' => ["coresmith-upgrade: taken\n", "forge-01 already has a PostgreSQL 19 that Coresmith didn't install, so Coresmith left everything as it was."],
    'data in other folders' => ["coresmith-upgrade: folders\n", "PostgreSQL on forge-01 keeps some of its data in other folders, and Coresmith can't move those to another version yet. Nothing changed."],
    'nothing starts again' => ["coresmith-upgrade: down\ncoresmith-upgrade: refused FATAL: the disk is full\n", "PostgreSQL on forge-01 couldn't be changed to 19 and didn't start again, so its databases are down. Choose Start on the database's page, or read its log on forge-01. It said: the disk is full"],
]);

test('an upgrade from a version that was itself an upgrade clears the copy from before', function () {
    Notification::fake();
    $server = versionedServer();
    versionedDatabase($server);
    $owner = versionedOwner($server);
    $engine = versionedEngine($server, ['state' => 'done', 'back' => false, 'from' => 16, 'to' => 18, 'kept' => 16, 'kept_until' => now()->addDays(3)->toIso8601String()], '18.1');
    EngineUpgrade::claim($engine, 18, 19, false, (string) $owner->id);
    $transport = versionedTransport((new FakeSSHTransport)->respondTo('pg_upgradecluster', "coresmith-upgrade: done 19.0\n"));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 18, 19, false, []);

    expect($engine->refresh()->upgrade)->toMatchArray(['state' => 'done', 'kept' => 18])
        ->and(collect($transport->commands())->last(fn(string $command): bool => str_contains($command, 'coresmith-upgrade')))->toContain("'upgrade' '16'");
});

test('a change that went through after Coresmith lost touch counts, with its week to go back', function (string $state, string $runs, array $expected, string $reached = 'switching', int $hours = 1) {
    $engine = versionedEngine(versionedServer(), ['state' => $state, 'back' => false, 'from' => 13, 'to' => 18, 'step' => null, 'steps' => [$reached => 'failed'], 'kept' => null, 'kept_until' => null, 'error' => 'Coresmith lost touch with forge-01.', 'started_at' => now()->subHours($hours)->toIso8601String()], '13.23');
    DatabaseEngine::query()->whereKey($engine)->update(['updated_at' => now()->subHour()]);

    app(EngineWatch::class)->judge($engine->server, DatabaseType::Postgresql, 'up', 2, 100, $runs);

    expect($engine->refresh()->upgrade)->toMatchArray($expected);
})->with([
    'the job failed, 18 runs' => ['failed', '18.7', ['state' => 'done', 'kept' => 13, 'error' => null]],
    'the worker died, 18 runs' => ['running', '18.7', ['state' => 'done', 'kept' => 13, 'error' => null]],
    'it was put back' => ['failed', '13.23', ['state' => 'failed', 'kept' => null, 'error' => 'Coresmith lost touch with forge-01.']],
    'it never got to the switch, and someone upgraded by hand' => ['failed', '18.7', ['state' => 'failed', 'kept' => null], 'installing'],
    'someone upgraded by hand days later' => ['failed', '18.7', ['state' => 'failed', 'kept' => null], 'switching', 48],
]);

test('going back asks for the server by name, skips the install, and puts the old version in charge', function () {
    Notification::fake();
    $server = versionedServer();
    $database = versionedDatabase($server);
    $owner = versionedOwner($server);
    $engine = versionedEngine($server, ['state' => 'done', 'back' => false, 'from' => 16, 'to' => 19, 'kept' => 16, 'kept_until' => now()->addDays(3)->toIso8601String()], '19.0');
    $transport = versionedTransport((new FakeSSHTransport)->respondTo('pg_conftool', "coresmith-upgrade: done 16.11\n")->respondTo('engine postgresql', "engine postgresql up 2 100 16.11\n"));
    $address = route('servers.databases.engine.version.back', [$server, $database]);

    $this->actingAs($owner)->post($address, ['name' => 'shop'])->assertSessionHasErrors(['name' => 'Type forge-01 to confirm.']);
    $this->post($address, ['name' => 'forge-01'])->assertSessionHas('success', 'Going back to PostgreSQL 16.');
    ChangeEngineVersion::dispatchSync($engine->refresh(), 19, 16, true, []);

    expect($engine->refresh()->version)->toBe('16.11')
        ->and($engine->upgrade)->toMatchArray(['state' => 'done', 'back' => true, 'kept' => 19])
        ->and(implode("\n", $transport->commands()))->not->toContain('pg_dump')->not->toContain('apt-get -o')
        ->and(Activity::query()->where('description', 'engine_went_back')->exists())->toBeTrue();
    Notification::assertSentTo($owner, EngineUpgradeNotification::class, fn(EngineUpgradeNotification $notification): bool => $notification->toMail($owner)->subject === 'PostgreSQL on forge-01 is back on 16');
});

test('connection pooling is put back on the version that took over, before the apps start', function () {
    Notification::fake();
    $server = versionedServer();
    $database = versionedDatabase($server);
    DatabasePool::factory()->for($database, 'database')->create();
    $app = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'slug' => 'storefront', 'power_state' => PowerState::Active, 'current_release' => '20261216-090000']);
    versionedOwner($server);
    $engine = versionedEngine($server, ['state' => 'done', 'back' => false, 'from' => 16, 'to' => 19, 'kept' => 16, 'kept_until' => now()->addDays(3)->toIso8601String()], '19.0');
    $transport = versionedTransport((new FakeSSHTransport)->respondTo('pg_conftool', "coresmith-upgrade: done 16.11\n"));

    ChangeEngineVersion::dispatchSync($engine, 19, 16, true, [$app->id]);

    $commands = collect($transport->commands());
    $last = fn(Closure $is): int => (int) $commands->keys()->last(fn(int $key): bool => $is($commands[$key]));
    $pool = $last(fn(string $command): bool => str_contains($command, 'password_of(wanted text)'));

    expect($pool)->toBeGreaterThan($last(fn(string $command): bool => str_contains($command, 'pg_conftool')))
        ->and($pool)->toBeLessThan($last(fn(string $command): bool => str_contains($command, 'storefront')));
});

test('the old version goes after a week, and only then', function () {
    Queue::fake();
    $week = versionedEngine(versionedServer(), ['state' => 'done', 'kept' => 16, 'kept_until' => now()->subHour()->toIso8601String()], '19.0');
    versionedEngine(versionedServer(), ['state' => 'done', 'kept' => 16, 'kept_until' => now()->addHour()->toIso8601String()], '19.0');
    versionedEngine(versionedServer());

    $this->artisan('schedule:test', ['--name' => 'coresmith:remove-old-engines']);

    Queue::assertPushed(RemoveOldEngine::class, 1);
    Queue::assertPushed(RemoveOldEngine::class, fn(RemoveOldEngine $job): bool => $job->engine->is($week));

    $transport = versionedTransport(new FakeSSHTransport);
    app()->call([new RemoveOldEngine($week), 'handle']);
    expect(implode("\n", $transport->commands()))->toContain("'upgrade' '16'")->and($week->refresh()->upgrade['kept'])->toBeNull();

    $back = versionedEngine(versionedServer(), ['state' => 'failed', 'from' => 19, 'to' => 16, 'kept' => 16, 'kept_until' => now()->subHour()->toIso8601String()], '16.11');
    $transport = versionedTransport(new FakeSSHTransport);
    app()->call([new RemoveOldEngine($back), 'handle']);
    expect($transport->commands())->toBe([])->and($back->refresh()->upgrade['kept'])->toBeNull();
});

test('the watch keeps the version up to date and leaves an engine alone while it changes', function () {
    Notification::fake();
    $server = versionedServer();
    versionedDatabase($server);
    $engine = versionedEngine($server);
    $owner = versionedOwner($server);
    $check = fn(string $said) => app(EngineWatch::class)->check((new SSHConnection($server, (new FakeSSHTransport)->respondTo('engine postgresql', $said)))->connect());

    $check("engine postgresql up 2 100 16.12\n");
    expect($engine->refresh()->version)->toBe('16.12');

    EngineUpgrade::claim($engine, 16, 19, false, (string) $owner->id);
    $check("engine postgresql down\n");
    $check("engine postgresql down\n");
    expect($engine->refresh()->trouble)->toBeNull();
});

test('the first PostgreSQL database on a server picks its version, and later ones take the one that runs', function () {
    Queue::fake();
    $server = versionedServer();
    $app = Application::factory()->for($server)->for($server->team)->create(['name' => 'shop', 'slug' => 'shop']);
    $this->actingAs(versionedOwner($server));
    $create = route('servers.databases.create', $server);

    $this->get($create)->assertInertia(fn(AssertableInertia $page) => $page->where('postgres', ['versions' => [16, 17, 18, 19], 'shipped' => 16, 'system' => 'Ubuntu']));
    $this->post(route('servers.databases.store', $server), ['type' => 'postgresql', 'application_id' => $app->id, 'privilege_level' => 'standard', 'version' => 12])->assertSessionHasErrors(['version' => 'Pick one of the versions listed.']);
    $this->post(route('servers.databases.store', $server), ['type' => 'postgresql', 'application_id' => $app->id, 'privilege_level' => 'standard', 'version' => 18])->assertSessionHasNoErrors();

    expect(DatabaseEngine::of($server, DatabaseType::Postgresql)->starts_on)->toBe(18);
    $this->get($create)->assertInertia(fn(AssertableInertia $page) => $page->where('postgres.versions', []));
});

test("a system's own version leaves nothing to remember, and a system that can't change has no choice", function () {
    $server = versionedServer();
    DatabaseEngine::startOn($server, 16);
    DatabaseEngine::startOn($fedora = versionedServer(['os_name' => 'fedora', 'os_version' => '44']), 18);

    expect(DatabaseEngine::of($server, DatabaseType::Postgresql)->starts_on)->toBeNull()
        ->and(DatabaseEngine::query()->where('server_id', $fedora->getKey())->exists())->toBeFalse()
        ->and(PostgresVersions::toStartOn($fedora))->toBe([]);
});

test('the chosen version is installed, and any PostgreSQL that is already there is left as it is', function (?int $chosen, string $installs, string $not) {
    $server = versionedServer();
    DatabaseEngine::of($server, DatabaseType::Postgresql)->forceFill(['starts_on' => $chosen])->save();
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);

    app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($server, $transport))->connect(), DatabaseType::Postgresql);

    $command = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'bin/postgres'));
    expect($command)->toStartWith('ls /usr/lib/postgresql/*/bin/postgres >/dev/null 2>&1 || { ')->toContain($installs)->not->toContain($not);
})->with([
    'one that was picked' => [18, 'packages postgresql-18', "install -y --no-install-recommends 'postgresql'"],
    "the system's own" => [null, "'postgresql'", 'apt.postgresql.org'],
]);

test("on Red Hat's systems a version comes from the system or from PostgreSQL's own repository", function (string $system, string $version, ?int $chosen, string $installs, string $not) {
    $server = versionedServer(['os_name' => $system, 'os_version' => $version]);
    DatabaseEngine::of($server, DatabaseType::Postgresql)->forceFill(['starts_on' => $chosen])->save();
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);

    app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($server, $transport))->connect(), DatabaseType::Postgresql);

    $commands = collect($transport->commands());
    $install = $commands->first(fn(string $command): bool => str_contains($command, 'ls ' . PostgresRedHat::MADE . '; }'));
    expect($install)->toContain($installs)->not->toContain($not)
        ->and($commands->first(fn(string $command): bool => str_contains($command, 'postgresql-setup --initdb')))->toStartWith('if [ -L /etc/systemd/system/postgresql.service ]; then systemctl start postgresql; else ')
        ->and($commands->first(fn(string $command): bool => str_contains($command, '-contrib') && !str_contains($command, PostgresRedHat::MADE)))->toStartWith('[ -L /etc/systemd/system/postgresql.service ] || ');
})->with([
    'Rocky 9, nothing picked' => ['rocky', '9.8', null, 'packages postgresql18-server postgresql18-contrib || exit 3', "install -y 'postgresql-server'"],
    'Rocky 9, the old one it ships' => ['rocky', '9.8', 13, "install -y 'postgresql-server'", 'download.postgresql.org'],
    'Rocky 10, nothing picked' => ['rocky', '10.3', null, "install -y 'postgresql-server'", 'download.postgresql.org'],
    'Amazon Linux, a newer one' => ['amzn', '2023', 19, 'major=19', "install -y 'postgresql17-server'"],
]);

test("on Red Hat's systems an upgrade uses its own steps, and the rest of the page works the same", function () {
    $server = versionedServer(['os_name' => 'almalinux', 'os_version' => '9.8']);
    $transport = (new FakeSSHTransport)->respondTo("'upgrade' '13' '18' '/", "coresmith-upgrade: done 18.7\n");
    $ssh = (new SSHConnection($server, $transport))->connect();
    $upgrade = app(PostgresUpgrade::class);

    $upgrade->prepare($ssh, 13, 18);
    expect($upgrade->upgrade($ssh, 13, 18))->toBe('18.7');
    $upgrade->goBack($ssh, 18, 13);
    $upgrade->forget($ssh, 13);

    [$prepare, $switch, $back, $forget] = $transport->commands();
    expect(implode("\n", $transport->commands()))->not->toContain('pg_lsclusters')->not->toContain('apt-get')
        ->and($prepare)->toContain('packages="postgresql$new-server postgresql$new-contrib"')->toContain('skip_if_unavailable=1')
        ->and($switch)->toContain('/pg_upgrade" -b "$(bins "$old")" -B "$(bins "$new")"')->toContain('--no-data-checksums')->not->toContain('--link')
        ->and($prepare)->toContain('module_hotfixes=1')->toContain('/etc/systemd/system/$unit.service.d/coresmith-postgresql.conf')->toContain('/etc/ld.so.conf.d/00-coresmith-libpq.conf')
        ->and($back)->toContain('begins "$back"')
        ->and($forget)->toContain("'upgrade' '13' '/var/coresmith/backups/.backup.lock'");
});

test('Coresmith notes which PostgreSQL it installed, so pgvector can come with the first database', function () {
    $server = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']);
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3)->respondTo("'runs '", "runs 18.7\n");

    expect(PostgresExtensions::installableOn($server))->toBe([]);
    app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($server, $transport))->connect(), DatabaseType::Postgresql);

    expect(DatabaseEngine::of($server, DatabaseType::Postgresql)->version)->toBe('18.7')
        ->and(PostgresExtensions::installableOn($server))->toBe(['vector']);
});

test('a PostgreSQL that came from its own repository and runs is used as it is, and one Coresmith made never counts as that', function () {
    $server = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']);
    $transport = new FakeSSHTransport;

    expect(app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($server, $transport))->connect(), DatabaseType::Postgresql))->toBeTrue()
        ->and($transport->commands()[0])->toBe("! ls /var/lib/pgsql/*/coresmith >/dev/null 2>&1 && { systemctl is-active --quiet 'postgresql' || systemctl is-active --quiet 'postgresql-[0-9]*.service'; }");
});

test("a database is dumped with the program of the PostgreSQL that runs it on Red Hat's systems", function () {
    expect((new PostgresDriver)->dump('shop'))->toBe("sudo -u postgres pg_dump --no-owner --no-acl 'shop'")
        ->and((new PostgresDriver)->dump('shop', true))->toBe("sudo -u postgres \"\$(command -v /etc/coresmith-postgresql/pg_dump || echo pg_dump)\" --no-owner --no-acl 'shop'");
});

test("the scripts for Red Hat's systems parse", function (string $script) {
    $file = tempnam(sys_get_temp_dir(), 'postgres');
    file_put_contents($file, $script);
    exec('bash -n ' . escapeshellarg($file) . ' 2>&1', $said, $code);
    unlink($file);

    expect($code)->toBe(0, implode("\n", $said));
})->with([
    'repository' => PostgresRepository::RED_HAT, 'start' => PostgresRedHat::START, 'prepare' => PostgresRedHat::PREPARE, 'upgrade' => PostgresRedHat::UPGRADE, 'back' => PostgresRedHat::GO_BACK, 'forget' => PostgresRedHat::FORGET, 'begin' => fn(): string => PostgresRedHat::begin(18),
]);

test("the system's packages with the same names stay out, and only for versions Coresmith brought", function () {
    if (PHP_OS_FAMILY !== 'Linux') {
        $this->markTestSkipped('The script edits files the way GNU sed does, which macOS lacks.');
    }

    $folder = sys_get_temp_dir() . '/repos-' . bin2hex(random_bytes(4));
    mkdir($folder);
    $daily = "{$folder}/units/dnf-automatic.service.d/coresmith-postgresql.conf";
    $system = "[amazonlinux]\nname=Amazon Linux 2023\npriority=10\n\n[amazonlinux-source]\nname=Sources\nexcludepkgs=mine*\n";
    file_put_contents("{$folder}/amazonlinux.repo", $system);
    $runs = function (string $commands) use ($folder): string {
        $script = str_replace(['/etc/yum.repos.d', '/etc/systemd/system'], [$folder, "{$folder}/units"], PostgresRepository::RED_HAT) . $commands;
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $said, $code);
        expect($code)->toBe(0, implode("\n", $said));

        return (string) file_get_contents("{$folder}/amazonlinux.repo");
    };
    touch("{$folder}/coresmith-postgresql-18.repo");
    expect($runs('apart'))->toBe(str_replace("[amazonlinux]\n", "[amazonlinux]\nexcludepkgs=postgresql18*\n", $system));

    touch("{$folder}/coresmith-postgresql-19.repo");
    $runs('apart');
    expect($runs('apart'))->toBe(str_replace("[amazonlinux]\n", "[amazonlinux]\nexcludepkgs=postgresql18*,postgresql19*\n", $system))
        ->and(file_get_contents($daily))->toBe("[Service]\nExecStartPost=-/usr/bin/dnf -y upgrade postgresql18* pgvector_18* postgresql19* pgvector_19* \n");

    array_map(unlink(...), glob("{$folder}/coresmith-*"));
    expect($runs('apart'))->toBe($system)->and(is_file($daily))->toBeFalse();
    exec('rm -rf ' . escapeshellarg($folder));
});

function versionedMysql(Server $server, string $version = '8.0.46', array $upgrade = []): DatabaseEngine
{
    ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Mysql, 'name' => 'blog', 'db_user' => 'blog', 'status' => ManagedDatabase::READY, 'is_external' => false]);

    return DatabaseEngine::factory()->for($server)->create(['type' => DatabaseType::Mysql, 'version' => $version, 'upgrade' => $upgrade === [] ? null : $upgrade]);
}

test("MySQL goes from 8.0 to 8.4 on Rocky and Alma 9 from their own packages, and on Ubuntu 22.04 and 24.04 from Oracle's, on x86_64", function (string $system, string $version, string $runs, array $newer, ?string $arch = null) {
    $server = versionedServer(['os_name' => $system, 'os_version' => $version, 'meta' => $arch === null ? null : ['arch' => $arch]]);

    expect(MysqlVersions::newerThan($server, $runs))->toBe($newer)
        ->and(MysqlVersions::major('8.0.46'))->toBe(800)->and(MysqlVersions::label(804))->toBe('8.4')
        ->and(MysqlVersions::readers(800))->toBe([800, 804])->and(MysqlVersions::readers(804))->toBe([804])->and(MysqlVersions::readers(1108))->toBe([1108]);
})->with([
    'Rocky 9 on 8.0' => ['rocky', '9.8', '8.0.46', [804]],
    'Alma 9 on 8.0' => ['almalinux', '9.7', '8.0.44', [804]],
    'Rocky 9 already on 8.4' => ['rocky', '9.8', '8.4.13', []],
    'Rocky 10' => ['rocky', '10.3', '8.4.13', []],
    'Ubuntu 24.04 on x86_64' => ['ubuntu', '24.04', '8.0.46', [804], 'x86_64'],
    'Ubuntu 22.04, its processor not read yet' => ['ubuntu', '22.04', '8.0.46', [804]],
    'Ubuntu 24.04 on Arm' => ['ubuntu', '24.04', '8.0.46', [], 'aarch64'],
    'Ubuntu 24.04 already on 8.4' => ['ubuntu', '24.04', '8.4.13', [], 'x86_64'],
    'Ubuntu 26.04, which comes with 8.4' => ['ubuntu', '26.04', '8.4.8', [], 'x86_64'],
    'Debian, which runs MariaDB' => ['debian', '13', '11.8.9', []],
]);

test("a MySQL database's page offers 8.4 with its name, only on a system that has it", function (string $system, string $version, bool $offered) {
    $server = versionedServer(['os_name' => $system, 'os_version' => $version, 'meta' => ['arch' => 'x86_64']]);
    versionedMysql($server);
    $database = ManagedDatabase::query()->where('type', DatabaseType::Mysql)->sole();

    $this->actingAs(versionedOwner($server))->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $offered
        ? $page->where('version.type', 'mysql')->where('version.newer', [804])->where('version.note', null)->where('version.labels', ['804' => '8.4'])->etc()
        : $page->where('version', null)->etc());
})->with(['Rocky 9' => ['rocky', '9.8', true], 'Ubuntu 24.04' => ['ubuntu', '24.04', true], 'Ubuntu 26.04' => ['ubuntu', '26.04', false]]);

test("on an Arm server with Ubuntu, a MySQL database's page says why it stays on 8.0 and where 8.4 runs", function () {
    $server = versionedServer(['os_name' => 'ubuntu', 'os_version' => '24.04', 'meta' => ['arch' => 'aarch64']]);
    versionedMysql($server);
    $database = ManagedDatabase::query()->where('type', DatabaseType::Mysql)->sole();

    $this->actingAs(versionedOwner($server))->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('version.newer', [])
        ->where('version.note', 'Oracle makes MySQL 8.4 for Ubuntu only for x86_64 servers, and forge-01 is an Arm server. To run 8.4, restore a backup as a new database on a server with Ubuntu 26.04, which comes with it.')
        ->etc());
});

test('the MySQL upgrade checks, backs up, stops apps, keeps a copy and starts 8.4, then says so', function () {
    Notification::fake();
    $server = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']);
    $engine = versionedMysql($server);
    $app = Application::factory()->for($server)->for($server->team)->create(['name' => 'blog', 'power_state' => PowerState::Active, 'current_release' => '20261216-090000']);
    $owner = versionedOwner($server);
    EngineUpgrade::claim($engine, 800, 804, false, (string) $owner->id);
    $transport = versionedTransport((new FakeSSHTransport)->respondTo('users=$(ask', "coresmith-upgrade: done 8.4.13\n")->respondTo('engine mysql up', "engine mysql up 2 151 8.4.13\n"));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 800, 804, false, [$app->id]);

    $order = array_values(array_filter(array_map(fn(string $command): ?string => match (true) {
        str_contains($command, 'need=$(du -sb') => 'check',
        str_contains($command, 'mysqldump') => 'back up',
        str_contains($command, 'users=$(ask') => 'switch',
        default => null,
    }, $transport->commands())));
    $upgrade = $engine->refresh()->upgrade;

    expect($order)->toBe(['check', 'back up', 'switch'])
        ->and(collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'coresmith-upgrade:'))->every(fn(string $command): bool => preg_match('/\npackages="' . MysqlVersions::PACKAGES . '"\n(old|now)=\$1;/', $command) === 1 && str_contains($command, 'unit=mysqld ') && !str_contains($command, 'apt-get')))->toBeTrue()
        ->and($engine->version)->toBe('8.4.13')
        ->and($upgrade)->toMatchArray(['state' => 'done', 'error' => null, 'kept' => 800, 'steps' => ['checking' => 'done', 'backing_up' => 'done', 'stopping' => 'done', 'switching' => 'done', 'starting' => 'done']])
        ->and($app->refresh()->power_state)->toBe(PowerState::Active);
    Notification::assertSentTo($owner, EngineUpgradeNotification::class, fn(EngineUpgradeNotification $notification): bool => $notification->toMail($owner)->subject === 'MySQL on forge-01 now runs 8.4'
        && str_contains(implode(' ', $notification->toMail($owner)->introLines), "A copy of MySQL 8.0's data stays on forge-01"));
});

test('a MySQL upgrade that is refused says why in plain words', function (string $output, string $error) {
    Notification::fake();
    $server = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']);
    $engine = versionedMysql($server);
    $owner = versionedOwner($server);
    EngineUpgrade::claim($engine, 800, 804, false, (string) $owner->id);
    versionedTransport((new FakeSSHTransport)->respondTo('need=$(du -sb', $output, 3));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 800, 804, false, []);

    expect($engine->refresh()->upgrade)->toMatchArray(['state' => 'failed', 'error' => $error])->and($engine->version)->toBe('8.0.46');
})->with([
    'too little room' => ["coresmith-upgrade: room 5368709120 1073741824\n", "The upgrade needs 5\u{00A0}GB free on forge-01, for a copy of the data to go back to, and 1\u{00A0}GB is free below the 85% where Coresmith stops. Free some space first."],
    'a setting 8.4 refuses' => ["coresmith-upgrade: setting default_authentication_plugin\n", "MySQL 8.4 won't start with default_authentication_plugin, which is set on forge-01. Take it out of MySQL's settings, then try again. Nothing changed."],
    'no 8.4 on the system' => ["coresmith-upgrade: system\n", "forge-01's system doesn't offer MySQL 8.4 yet, so nothing changed."],
    'data elsewhere' => ["coresmith-upgrade: folders\n", "MySQL on forge-01 keeps some of its data outside /var/lib/mysql, or on a disk of its own, so Coresmith can't keep a copy to go back to. Nothing changed."],
]);

test('a MySQL upgrade that fails on the server puts 8.0 back, or says when nothing came back', function (string $output, string $error) {
    Notification::fake();
    $server = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']);
    $engine = versionedMysql($server);
    EngineUpgrade::claim($engine, 800, 804, false, (string) versionedOwner($server)->id);
    versionedTransport((new FakeSSHTransport)->respondTo('users=$(ask', $output, 3));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 800, 804, false, []);

    expect($engine->refresh()->upgrade)->toMatchArray(['state' => 'failed', 'error' => $error]);
})->with([
    'it would not start' => ["coresmith-upgrade: refused unknown variable 'query_cache_size=0'.\n", "MySQL couldn't be changed to 8.4 on forge-01, so it runs the version it had. It said: unknown variable 'query_cache_size=0'."],
    'its packages stayed on 8.0' => ["coresmith-upgrade: stayed 8.0.46\n", "MySQL's packages on forge-01 stayed on 8.0.46, so Coresmith put everything back as it was. If they're locked to one version, unlock them, then try again."],
    'its packages said nothing' => ["coresmith-upgrade: stayed \n", "MySQL's packages on forge-01 didn't change, so Coresmith put everything back as it was. If they're locked to one version, unlock them, then try again."],
    'nothing came back' => ["coresmith-upgrade: down\ncoresmith-upgrade: refused Table 'mysql.plugin' doesn't exist\n", "MySQL on forge-01 couldn't be changed to 8.4 and didn't start again, so its databases are down. Choose Start on the database's page, or read its log on forge-01. It said: Table 'mysql.plugin' doesn't exist"],
]);

test('going back to MySQL 8.0 asks for the server by name and puts the copy from before the upgrade back', function () {
    Notification::fake();
    $server = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']);
    $engine = versionedMysql($server, '8.4.13', ['state' => 'done', 'back' => false, 'from' => 800, 'to' => 804, 'kept' => 800, 'kept_until' => now()->addDays(3)->toIso8601String()]);
    $database = ManagedDatabase::query()->where('type', DatabaseType::Mysql)->sole();
    $owner = versionedOwner($server);
    $transport = versionedTransport((new FakeSSHTransport)->respondTo('forward() {', "coresmith-upgrade: done 8.0.46\n")->respondTo('engine mysql up', "engine mysql up 2 151 8.0.46\n"));

    $this->actingAs($owner)->post(route('servers.databases.engine.version.back', [$server, $database]), ['name' => 'forge-01'])->assertSessionHas('success', 'Going back to MySQL 8.0.');
    ChangeEngineVersion::dispatchSync($engine->refresh(), 804, 800, true, []);

    expect($engine->refresh()->version)->toBe('8.0.46')
        ->and($engine->upgrade)->toMatchArray(['state' => 'done', 'back' => true, 'kept' => 804])
        ->and(implode("\n", $transport->commands()))->not->toContain('mysqldump');
    Notification::assertSentTo($owner, EngineUpgradeNotification::class, fn(EngineUpgradeNotification $notification): bool => $notification->toMail($owner)->subject === 'MySQL on forge-01 is back on 8.0');
});

test('a MySQL version change waits for its replica to go, and only takes a version the system has', function () {
    $server = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']);
    versionedMysql($server);
    $database = ManagedDatabase::query()->where('type', DatabaseType::Mysql)->sole();
    $owner = versionedOwner($server);
    $address = route('servers.databases.engine.version.update', [$server, $database]);

    $this->actingAs($owner)->put($address, ['to' => 805])->assertSessionHasErrors('to');

    DatabaseReplica::factory()->create(['type' => DatabaseType::Mysql, 'server_id' => $server->id, 'replica_server_id' => Server::factory()->for($server->team)->active()->create(['name' => 'forge-02'])->id, 'state' => DatabaseReplica::FOLLOWING]);
    $this->put($address, ['to' => 804])->assertSessionHas('error', 'Remove the replica on forge-02 first, since it would stay on the version it runs. Add it again once MySQL runs 8.4.');
});

test("MySQL 8.0's copy goes after a week, and stays while 8.0 runs again", function (string $runs, bool $forgets) {
    $server = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']);
    $engine = versionedMysql($server, $runs, ['state' => 'done', 'back' => false, 'from' => 800, 'to' => 804, 'kept' => 800, 'kept_until' => now()->subDay()->toIso8601String()]);
    $transport = versionedTransport(new FakeSSHTransport);

    app()->call([new RemoveOldEngine($engine), 'handle']);

    expect(str_contains(implode("\n", $transport->commands()), 'rm -rf "${kept:?}$old" "${kept:?}$old.etc"'))->toBe($forgets)->and($engine->refresh()->upgrade['kept'] ?? null)->toBeNull();
})->with(['on 8.4' => ['8.4.13', true], 'back on 8.0' => ['8.0.46', false]]);

test("MySQL 8.0's copy is out of reach of what a replica sweeps away", function () {
    $server = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']);
    $engine = versionedMysql($server, '8.4.13', ['state' => 'done', 'back' => false, 'from' => 800, 'to' => 804, 'kept' => 800, 'kept_until' => now()->subDay()->toIso8601String()]);
    $transport = versionedTransport(new FakeSSHTransport);
    app()->call([new RemoveOldEngine($engine), 'handle']);
    preg_match('/ kept=\/var\/lib\/(\S+-)\s/', implode("\n", $transport->commands()), $named);
    $root = sys_get_temp_dir() . '/coresmith-sweep-' . Str::lower(Str::random(8));
    [$copy, $aside] = ["{$root}/{$named[1]}800", "{$root}/mysql.coresmith-1797490000"];
    array_map(fn(string $folder): bool => mkdir($folder, 0700, true) && touch($folder, now()->subMonth()->getTimestamp()), ["{$root}/mysql", $copy, $aside]);

    exec('bash -c ' . escapeshellarg("data={$root}/mysql\n" . MysqlReplicaScripts::SWEEP) . ' sweep 0', result_code: $code);
    [$kept, $swept] = [is_dir($copy), !is_dir($aside)];
    exec('rm -rf ' . escapeshellarg($root));

    expect($code)->toBe(0)->and($kept)->toBeTrue()->and($swept)->toBeTrue();
});

test("on Ubuntu, MySQL 8.4 comes from Oracle's repository with the key Coresmith ships, and the rest of the upgrade works the same", function () {
    Notification::fake();
    $server = versionedServer(['os_name' => 'ubuntu', 'os_version' => '24.04', 'meta' => ['arch' => 'x86_64']]);
    $engine = versionedMysql($server);
    EngineUpgrade::claim($engine, 800, 804, false, (string) versionedOwner($server)->id);
    $transport = versionedTransport((new FakeSSHTransport)->respondTo('users=$(ask', "coresmith-upgrade: done 8.4.13\n")->respondTo('engine mysql up', "engine mysql up 2 151 8.4.13\n"));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 800, 804, false, []);

    $scripts = collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'coresmith-upgrade:'));
    expect($engine->refresh()->version)->toBe('8.4.13')
        ->and($engine->upgrade)->toMatchArray(['state' => 'done', 'error' => null, 'kept' => 800])
        ->and($scripts->filter(fn(string $command): bool => str_contains($command, 'need=$(du -sb') || str_contains($command, 'users=$(ask')))->toHaveCount(2)
        ->and($scripts->every(fn(string $command): bool => str_contains($command, 'unit=mysql ') && str_contains($command, "\nsigned=") && str_contains($command, '-----BEGIN PGP PUBLIC KEY BLOCK-----') && !str_contains($command, 'dnf ')))->toBeTrue();
});

test('an upgrade on Ubuntu that Oracle cannot serve says why before anything changes, and one that fails later says what apt said', function (string $needle, string $output, string $error) {
    Notification::fake();
    $server = versionedServer(['os_name' => 'ubuntu', 'os_version' => '24.04']);
    $engine = versionedMysql($server);
    EngineUpgrade::claim($engine, 800, 804, false, (string) versionedOwner($server)->id);
    $transport = versionedTransport((new FakeSSHTransport)->respondTo($needle, $output, 3));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 800, 804, false, []);

    expect($engine->refresh()->upgrade)->toMatchArray(['state' => 'failed', 'error' => $error])->and($engine->version)->toBe('8.0.46')
        ->and(str_contains(implode("\n", $transport->commands()), 'mysqldump'))->toBe($needle === 'users=$(ask');
})->with([
    'an Arm server' => ['need=$(du -sb', "coresmith-upgrade: arch aarch64\n", 'Oracle makes MySQL 8.4 for Ubuntu only for x86_64 servers, and forge-01 is an Arm server. To run 8.4, restore a backup as a new database on a server with Ubuntu 26.04, which comes with it. Nothing changed.'],
    'Oracle out of reach' => ['need=$(du -sb', "coresmith-upgrade: reach\n", "forge-01 couldn't reach repo.mysql.com, where MySQL 8.4 for Ubuntu comes from, so nothing changed. Check that forge-01 can reach it, then try again."],
    'apt says why' => ['users=$(ask', "coresmith-upgrade: install E: Unable to locate package mysql-community-server\n", "Coresmith couldn't install MySQL 8.4 on forge-01, so it runs the version it had. It said: Unable to locate package mysql-community-server"],
    'its packages are held' => ['users=$(ask', "coresmith-upgrade: stayed 8.0.46\n", "MySQL's packages on forge-01 stayed on 8.0.46, so Coresmith put everything back as it was. If they're locked to one version, unlock them, then try again."],
]);

test("MySQL's packages count as held only when apt holds one of them, whatever apt's message says", function (string $holds, bool $held) {
    [$root, $runs] = versionedOracle();
    file_put_contents("{$root}/holds", $holds);

    expect($runs("held 'E: Unable to correct problems, you have held broken packages.' && echo held || echo not"))->toBe($held ? 'held' : 'not');
    exec('rm -rf ' . escapeshellarg($root));
})->with([
    "Ubuntu's server" => ["mysql-server-8.0\n", true],
    'the common package' => ["linux-image-generic\nmysql-common\n", true],
    'only something else' => ["linux-image-generic\n", false],
    'nothing' => ['', false],
]);

test("apt's own reason is what an upgrade that won't install reports, its dependency line first", function (string $log, string $said) {
    [$root, $runs] = versionedOracle();
    file_put_contents("{$root}/apt.log", $log);

    expect($runs("log={$root}/apt.log; said"))->toBe($said);
    exec('rm -rf ' . escapeshellarg($root));
})->with([
    'a package in the way' => ["Some packages could not be installed.\nThe following packages have unmet dependencies:\n mysql-community-server : Depends: mysql-client (= 8.4.13.1-1ubuntu24.04) but it is not going to be installed\nE: Unable to correct problems, you have held broken packages.\n", ' mysql-community-server : Depends: mysql-client (= 8.4.13.1-1ubuntu24.04) but it is not going to be installed'],
    'a download failed' => ["Err:1 https://repo.mysql.com/apt/ubuntu noble/mysql-8.4-lts amd64 Packages\nE: Failed to fetch https://repo.mysql.com/apt/ubuntu/dists/noble/InRelease  Could not resolve 'repo.mysql.com'\n", "E: Failed to fetch https://repo.mysql.com/apt/ubuntu/dists/noble/InRelease  Could not resolve 'repo.mysql.com'"],
]);

test('the MySQL upgrade scripts parse on both kinds of system', function (string $system, string $script) {
    $server = versionedServer($system === 'ubuntu' ? ['os_name' => 'ubuntu', 'os_version' => '24.04'] : ['os_name' => 'rocky', 'os_version' => '9.8']);
    $file = tempnam(sys_get_temp_dir(), 'mysql');
    file_put_contents($file, MysqlUpgrade::START . MysqlUpgrade::flavor($server) . $script);
    exec('bash -n ' . escapeshellarg($file) . ' 2>&1', $said, $code);
    unlink($file);

    expect($code)->toBe(0, implode("\n", $said));
})->with(['ubuntu', 'rocky'])->with(['prepare' => MysqlUpgrade::PREPARE, 'upgrade' => MysqlUpgrade::UPGRADE, 'back' => MysqlUpgrade::GO_BACK, 'forget' => MysqlUpgrade::FORGET]);

function versionedOracle(): array
{
    $root = sys_get_temp_dir() . '/coresmith-oracle-' . Str::lower(Str::random(8));
    array_map(fn(string $folder): bool => mkdir("{$root}/{$folder}", 0777, true), ['bin', 'apt/sources.list.d', 'apt/preferences.d', 'apt/apt.conf.d', 'keyrings', 'lists', 'etc/mysql/mysql.conf.d', 'etc/apparmor.d']);
    file_put_contents("{$root}/os-release", "VERSION_CODENAME=noble\nVERSION_ID=24.04\n");
    file_put_contents("{$root}/bin/apt-get", "#!/bin/sh\necho \"\$*\" >> {$root}/calls\n[ ! -e {$root}/apt/preferences.d/coresmith-mysql-back ] || cat {$root}/apt/preferences.d/coresmith-mysql-back >> {$root}/calls\n");
    file_put_contents("{$root}/bin/apt-cache", "#!/bin/sh\nprintf 'mysql-community-server:\\n  Installed: (none)\\n  Candidate: 8.4.13.1-1ubuntu24.04\\n'\n");
    file_put_contents("{$root}/bin/dpkg-query", "#!/bin/sh\nshift 3\nfor package in \"\$@\"; do cat \"{$root}/dpkg/\$package\" 2> /dev/null; done\n");
    file_put_contents("{$root}/bin/apt-mark", "#!/bin/sh\n[ \"\$1\" = showhold ] && cat {$root}/holds 2> /dev/null\nexit 0\n");
    array_map(fn(string $tool): bool => chmod("{$root}/bin/{$tool}", 0755), ['apt-get', 'apt-cache', 'dpkg-query', 'apt-mark']);
    $flavor = str_replace(['/etc/apt/', '/usr/share/keyrings/', '/etc/os-release', '/var/lib/apt/lists/', '/etc/mysql/', '/etc/apparmor.d/'], ["{$root}/apt/", "{$root}/keyrings/", "{$root}/os-release", "{$root}/lists/", "{$root}/etc/mysql/", "{$root}/etc/apparmor.d/"], MysqlUpgrade::flavor(versionedServer(['os_name' => 'ubuntu', 'os_version' => '24.04'])));
    $runs = function (string $commands) use ($root, $flavor): string {
        exec('PATH=' . escapeshellarg("{$root}/bin:" . getenv('PATH')) . ' bash -c ' . escapeshellarg(MysqlUpgrade::START . $flavor . "settle() { :; }\n" . $commands) . ' 2>&1', $said, $code);
        expect($code)->toBe(0, implode("\n", $said));

        return implode("\n", $said);
    };

    return [$root, $runs];
}

test("Oracle's repository is written for the server's own Ubuntu, gives only MySQL's packages, and goes again on the way back", function () {
    [$root, $runs] = versionedOracle();
    $oracle = 'mysql-server mysql-client mysql-common mysql-community-server mysql-community-server-core mysql-community-client mysql-community-client-core mysql-community-client-plugins';
    touch("{$root}/lists/repo.mysql.com_apt_ubuntu_dists_noble_InRelease");

    expect($runs('fetch 804 && onto 804 && echo "$to"'))->toBe('8.4.13.1-1ubuntu24.04')
        ->and(file_get_contents("{$root}/apt/sources.list.d/coresmith-mysql.list"))->toBe("deb [signed-by={$root}/keyrings/coresmith-mysql.asc] https://repo.mysql.com/apt/ubuntu noble mysql-8.4-lts\n")
        ->and(file_get_contents("{$root}/keyrings/coresmith-mysql.asc"))->toBe(file_get_contents(resource_path(MysqlOracle::KEY)))
        ->and(file_get_contents("{$root}/apt/preferences.d/coresmith-mysql"))->toBe("Package: *\nPin: origin repo.mysql.com\nPin-Priority: -1\n\nPackage: {$oracle}\nPin: origin repo.mysql.com\nPin-Priority: 500\n")
        ->and(file_get_contents("{$root}/apt/apt.conf.d/52coresmith-mysql"))->toBe("Unattended-Upgrade::Origins-Pattern { \"origin=MySQL\"; };\n")
        ->and(file_get_contents("{$root}/calls"))->toContain("update --error-on=any -o Dir::Etc::SourceList={$root}/apt/sources.list.d/coresmith-mysql.list -o Dir::Etc::SourceParts=- -o APT::Get::List-Cleanup=0\n")
        ->toContain('install -y --no-install-recommends -o Dpkg::Options::=--force-confnew ' . implode(' ', array_map(fn(string $package): string => "{$package}=8.4.13.1-1ubuntu24.04", explode(' ', $oracle))) . "\n");

    $runs('fetch 804 && onto 804');
    expect(file_get_contents("{$root}/etc/apparmor.d/local/usr.sbin.mysqld"))->toBe("  capability dac_read_search,\n")
        ->and($runs('onto 804 || echo refused'))->toBe('refused');

    unlink("{$root}/calls");
    $runs('own');
    $calls = (string) file_get_contents("{$root}/calls");

    expect(glob("{$root}/apt/*/*coresmith-mysql*"))->toBe([])->and(glob("{$root}/keyrings/*"))->toBe([])->and(glob("{$root}/lists/*"))->toBe([])
        ->and($calls)->toContain('install -y --no-install-recommends --allow-downgrades -o Dpkg::Options::=--force-confold mysql-server mysql-server-8.0 mysql-server-core-8.0 mysql-client mysql-client-8.0 mysql-client-core-8.0 mysql-common mysql-community-client-plugins-')
        ->and(substr_count($calls, "Pin: release o=Ubuntu\nPin-Priority: 1001\n"))->toBe(2);
    exec('rm -rf ' . escapeshellarg($root));
});

test('the MySQL that is installed is read from its server package, the same when it is held, and gone ones are left out', function (array $packages, string $installed) {
    [$root, $runs] = versionedOracle();
    mkdir("{$root}/dpkg");
    foreach ($packages as $package => $line) {
        file_put_contents("{$root}/dpkg/{$package}", $line);
    }

    expect($runs('echo "$(installed)"'))->toBe($installed);
    exec('rm -rf ' . escapeshellarg($root));
})->with([
    "Ubuntu's 8.0" => [['mysql-server-core-8.0' => "ii  8.0.46-0ubuntu0.24.04.6\n"], '800'],
    "Ubuntu's 8.0, held" => [['mysql-server-core-8.0' => "hi  8.0.46-0ubuntu0.24.04.6\n"], '800'],
    "Oracle's 8.4, with Ubuntu's 8.0 removed" => [['mysql-community-server-core' => "ii  8.4.13.1-1ubuntu24.04\n", 'mysql-server-core-8.0' => "rc  8.0.46-0ubuntu0.24.04.6\n"], '804'],
    'only a client' => [['mysql-client-core-8.0' => "ii  8.0.46-0ubuntu0.24.04.6\n"], ''],
    'nothing installed' => [['mysql-community-server-core' => "rc  8.4.13.1-1ubuntu24.04\n"], ''],
]);

test("MySQL's own settings and its AppArmor profile are kept before a switch, its settings come back on 8.4, and both come back on 8.0", function () {
    [$root, $runs] = versionedOracle();
    [$settings, $profile] = ["{$root}/etc/mysql/mysql.conf.d/mysqld.cnf", "{$root}/etc/apparmor.d/usr.sbin.mysqld"];
    file_put_contents($settings, "[mysqld]\nbind-address = 127.0.0.1\nmax_binlog_size = 100M\n");
    file_put_contents($profile, "profile ubuntu-8.0\n");

    $runs("snap {$root}/kept-800.etc");
    file_put_contents($settings, "[mysqld]\ndatadir = /var/lib/mysql\n");
    file_put_contents($profile, "profile oracle-8.4\n");
    $runs("lay {$root}/kept-800.etc \"\$stock\"");
    $up = [file_get_contents($settings), file_get_contents($profile)];
    $runs("lay {$root}/kept-800.etc");

    expect($up)->toBe(["[mysqld]\nbind-address = 127.0.0.1\nmax_binlog_size = 100M\n", "profile oracle-8.4\n"])
        ->and(file_get_contents($profile))->toBe("profile ubuntu-8.0\n")
        ->and($runs("lay {$root}/missing.etc && echo fine"))->toBe('fine');
    exec('rm -rf ' . escapeshellarg($root));
});

test("the key for Oracle's repository is the one Oracle publishes, with two months left before it needs renewing", function () {
    $home = sys_get_temp_dir() . '/coresmith-gpg-' . Str::lower(Str::random(8));
    mkdir($home, 0700);
    $process = new Process(['gpg', '--homedir', $home, '--show-keys', '--with-colons', resource_path(MysqlOracle::KEY)]);
    $process->run();
    exec('rm -rf ' . escapeshellarg($home));
    preg_match('/^fpr:+([0-9A-F]{40}):/m', $process->getOutput(), $fingerprint);
    preg_match_all('/^(?:pub|sub)(?::[^:]*){5}:(\d*):/m', $process->getOutput(), $expiries);

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($fingerprint[1] ?? null)->toBe('BCA43417C3B485DD128EC6D4B7B3B788A8D3785C')
        ->and(min(array_map(intval(...), $expiries[1] ?: ['0'])))->toBeGreaterThan(now()->addDays(60)->getTimestamp());
});

test("a fresh Ubuntu server asked to start on 8.4 gets Oracle's, with MySQL kept to this machine before it first starts, and one on 8.0 gets Ubuntu's with Oracle's repository cleared", function (string $arch, ?int $starts, array $has, array $lacks) {
    $server = versionedServer(['os_name' => 'ubuntu', 'os_version' => '24.04', 'meta' => ['arch' => $arch]]);
    DatabaseEngine::startOn($server, 804, DatabaseType::Mysql);
    $transport = (new FakeSSHTransport)->respondTo("{ systemctl is-active --quiet 'mysql'", '', 3);

    app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($server, $transport))->connect(), DatabaseType::Mysql);

    $command = (string) collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'repo.mysql.com') || str_contains($command, "'mysql-server'"));
    expect(DatabaseEngine::of($server, DatabaseType::Mysql)->starts_on)->toBe($starts);
    foreach ($has as $part) {
        expect($command)->toContain($part);
    }
    foreach ($lacks as $part) {
        expect($command)->not->toContain($part);
    }
})->with([
    'x86_64' => ['x86_64', 804, ['dpkg --print-architecture', 'coresmith-bind.cnf', 'fetch 804 && onto 804'], ["install -y --no-install-recommends 'mysql-server'"]],
    'Arm' => ['aarch64', null, ['forgo', "install -y --no-install-recommends 'mysql-server'"], ['onto 804']],
]);

test("Oracle's key is rewritten on a server that has its repository when it differs from the one Coresmith ships, and nowhere else", function (bool $listed, string $before, string $after) {
    [$root, $runs] = versionedOracle();
    $listed && touch("{$root}/apt/sources.list.d/coresmith-mysql.list");
    $shipped = trim((string) file_get_contents(resource_path(MysqlOracle::KEY))) . "\n";
    file_put_contents("{$root}/keyrings/coresmith-mysql.asc", $before === 'shipped' ? $shipped : $before);
    touch("{$root}/keyrings/coresmith-mysql.asc", 1700000000);
    $script = str_replace(['/etc/apt/', '/usr/share/keyrings/'], ["{$root}/apt/", "{$root}/keyrings/"], (string) preg_replace('/^bash -c /', '', MysqlOracle::refreshKey()));
    exec('bash -c ' . $script . ' 2>&1', $said, $code);

    clearstatcache();
    expect($code)->toBe(0, implode("\n", $said))->and(file_get_contents("{$root}/keyrings/coresmith-mysql.asc"))->toBe($after === 'shipped' ? $shipped : $after)
        ->and(filemtime("{$root}/keyrings/coresmith-mysql.asc") === 1700000000)->toBe($before !== "old key\n");
    exec('rm -rf ' . escapeshellarg($root));
})->with([
    'an old key' => [true, "old key\n", 'shipped'],
    'the same key' => [true, 'shipped', 'shipped'],
    'no repository' => [false, "someone else's\n", "someone else's\n"],
]);

test('the engine watch refreshes Oracle\'s key on Ubuntu servers with MySQL once a day, and never on Rocky', function (string $system, string $version, int $times) {
    $server = versionedServer(['os_name' => $system, 'os_version' => $version]);
    versionedMysql($server, '8.4.13');
    $transport = new FakeSSHTransport;

    foreach (range(1, 3) as $check) {
        app(EngineWatch::class)->check((new SSHConnection($server, $transport))->connect());
    }

    expect(collect($transport->commands())->filter(fn(string $command): bool => str_contains($command, 'cmp -s - '))->count())->toBe($times);
})->with(['Ubuntu 24.04' => ['ubuntu', '24.04', 1], 'Rocky 9' => ['rocky', '9.8', 0]]);

test("the check that repo.mysql.com answers goes through apt's proxy when the server has one", function (string $config, string $expected) {
    [$root, $runs] = versionedOracle();
    file_put_contents("{$root}/bin/dpkg", "#!/bin/sh\necho amd64\n");
    file_put_contents("{$root}/bin/apt-config", "#!/bin/sh\n[ \"\$3\" != " . (str_starts_with($config, 'http:') ? 'Acquire::http::Proxy' : 'Acquire::https::Proxy') . " ] || printf '%s' " . escapeshellarg((string) preg_replace('/^http:/', '', $config)) . "\n");
    file_put_contents("{$root}/bin/curl", "#!/bin/sh\necho \"\$*\" > {$root}/curl\n");
    array_map(fn(string $tool): bool => chmod("{$root}/bin/{$tool}", 0755), ['dpkg', 'apt-config', 'curl']);

    $runs('offered 804 && echo offered');

    expect(trim((string) file_get_contents("{$root}/curl")))->toBe($expected);
    exec('rm -rf ' . escapeshellarg($root));
})->with([
    'a proxy' => ["proxy='http://proxy.internal:3128'", '-fsS --max-time 60 --proxy http://proxy.internal:3128 -o /dev/null https://repo.mysql.com/apt/ubuntu/dists/noble/InRelease'],
    'only an http proxy' => ["http:proxy='http://proxy.internal:3128'", '-fsS --max-time 60 --proxy http://proxy.internal:3128 -o /dev/null https://repo.mysql.com/apt/ubuntu/dists/noble/InRelease'],
    'none' => ['', '-fsS --max-time 60 -o /dev/null https://repo.mysql.com/apt/ubuntu/dists/noble/InRelease'],
    'direct' => ["proxy='DIRECT'", '-fsS --max-time 60 -o /dev/null https://repo.mysql.com/apt/ubuntu/dists/noble/InRelease'],
]);

test("an upgrade whose packages won't change back says MySQL is stopped, which version the data is for, and what to do", function (string $said, string $error) {
    Notification::fake();
    $server = versionedServer(['os_name' => 'ubuntu', 'os_version' => '24.04']);
    $engine = versionedMysql($server);
    EngineUpgrade::claim($engine, 800, 804, false, (string) versionedOwner($server)->id);
    versionedTransport((new FakeSSHTransport)->respondTo('users=$(ask', "{$said}\ncoresmith-upgrade: down\ncoresmith-upgrade: install E: Oracle said no\n", 3));

    ChangeEngineVersion::dispatchSync($engine->refresh(), 800, 804, false, []);

    expect($engine->refresh()->upgrade)->toMatchArray(['state' => 'failed', 'error' => $error]);
})->with([
    'they stayed on 8.4' => ['coresmith-upgrade: stuck 804 E: Ubuntu said no', "MySQL on forge-01 is stopped, because its packages didn't change back after the change to 8.4 failed, so it keeps MySQL 8.4 and the data for it. The copy for the other version is kept too. Fix MySQL's packages on forge-01, then choose Start on the database's page. It said: Ubuntu said no"],
    'none is left' => ['coresmith-upgrade: stuck 0 E: Ubuntu said no', "MySQL on forge-01 is stopped, because its packages were left half changed after the change to 8.4 failed. Its data from before the change is in /var/lib/mysql, and MySQL won't start by itself until its packages are fixed. Fix them on forge-01, then choose Start on the database's page. It said: Ubuntu said no"],
    'the data would not move' => ['coresmith-upgrade: stuck data', "MySQL on forge-01 is stopped, because Coresmith couldn't move its data folders back after the change to 8.4 failed. Nothing was deleted: the data is in /var/lib/mysql and the mysql-upgrade folders beside it. Move the one for the MySQL that's installed to /var/lib/mysql, then choose Start on the database's page."],
]);

test("Oracle's packages go on with MySQL kept to this machine first, on x86_64 only, and a failed install takes the repository away again", function () {
    [$root, $runs] = versionedOracle();
    mkdir("{$root}/etc/mysql/conf.d", 0777, true);
    $install = fn(string $arch): string => (string) preg_replace('/^bash -c /', '', str_replace(['/etc/apt/', '/usr/share/keyrings/', '/etc/os-release', '/var/lib/apt/lists/', '/etc/mysql/', '/etc/apparmor.d/'], ["{$root}/apt/", "{$root}/keyrings/", "{$root}/os-release", "{$root}/lists/", "{$root}/etc/mysql/", "{$root}/etc/apparmor.d/"], MysqlOracle::install(804)));
    file_put_contents("{$root}/bin/dpkg", "#!/bin/sh\ncat {$root}/arch\n");
    chmod("{$root}/bin/dpkg", 0755);
    $run = function (string $arch, string $script) use ($root): array {
        file_put_contents("{$root}/arch", "{$arch}\n");
        exec('PATH=' . escapeshellarg("{$root}/bin:" . getenv('PATH')) . ' bash -c ' . $script . ' 2>&1', $said, $code);

        return [$code, implode("\n", $said)];
    };

    [$code, $said] = $run('arm64', $install('arm64'));
    expect($code)->toBe(1)->and($said)->toBe('E: Oracle makes MySQL 8.4 for Ubuntu only for x86_64 servers.')->and(glob("{$root}/apt/*/*coresmith-mysql*"))->toBe([]);

    [$code] = $run('amd64', $install('amd64'));
    expect($code)->toBe(0)->and(file_get_contents("{$root}/etc/mysql/conf.d/coresmith-bind.cnf"))->toBe("[mysqld]\nbind-address = 127.0.0.1\nloose-mysqlx-bind-address = 127.0.0.1\n");

    file_put_contents("{$root}/bin/apt-get", "#!/bin/sh\ncase \"\$*\" in *' install '*) echo 'E: no'; exit 100 ;; esac\n");
    [$code] = $run('amd64', $install('amd64'));
    expect($code)->toBe(100)->and(glob("{$root}/apt/*/*coresmith-mysql*"))->toBe([]);
    exec('rm -rf ' . escapeshellarg($root));
});

test("Coresmith's Oracle repository is cleared before Ubuntu's 8.0 goes on, unless Oracle's server is installed", function (array $packages, bool $cleared) {
    [$root, $runs] = versionedOracle();
    mkdir("{$root}/dpkg");
    foreach ($packages as $package => $line) {
        file_put_contents("{$root}/dpkg/{$package}", $line);
    }
    file_put_contents("{$root}/bin/dpkg-query", "#!/bin/sh\nshift 3\nfor package in \"\$@\"; do cat \"{$root}/dpkg/\$package\" 2> /dev/null; done\n");
    touch("{$root}/apt/sources.list.d/coresmith-mysql.list");
    $clear = (string) preg_replace('/^bash -c /', '', str_replace(['/etc/apt/', '/usr/share/keyrings/', '/var/lib/apt/lists/'], ["{$root}/apt/", "{$root}/keyrings/", "{$root}/lists/"], MysqlOracle::clear()));
    exec('PATH=' . escapeshellarg("{$root}/bin:" . getenv('PATH')) . ' bash -c ' . $clear);

    expect(is_file("{$root}/apt/sources.list.d/coresmith-mysql.list"))->toBe(!$cleared);
    exec('rm -rf ' . escapeshellarg($root));
})->with([
    'nothing installed' => [[], true],
    "Oracle's server installed" => [['mysql-community-server-core' => 'ii '], false],
    "Oracle's server only left behind" => [['mysql-community-server-core' => 'rc '], true],
]);

test("leaving Oracle's MySQL purges its packages, puts Ubuntu's common files back and takes the repository away", function () {
    [$root, $runs] = versionedOracle();
    file_put_contents("{$root}/bin/dpkg-query", "#!/bin/sh\ncase \"\$*\" in *'\${Version}'*) echo 8.4.13.1-1ubuntu24.04 ;; *) printf 'ii  mysql-community-server-core\\nrc  mysql-community-server\\nii  mysql-common\\nun  mysql-client\\n' ;; esac\n");
    file_put_contents("{$root}/bin/dpkg", "#!/bin/sh\necho \"dpkg \$*\" >> {$root}/calls\n");
    chmod("{$root}/bin/dpkg", 0755);
    touch("{$root}/apt/sources.list.d/coresmith-mysql.list");

    $runs('leave');
    $calls = (string) file_get_contents("{$root}/calls");

    expect($calls)->toContain("dpkg --purge mysql-community-server-core mysql-community-server\n")
        ->toContain('install -y --allow-downgrades mysql-common')->toContain("Package: mysql-common\nPin: release o=Ubuntu\nPin-Priority: 1001")
        ->and(glob("{$root}/apt/*/*coresmith-mysql*"))->toBe([]);
    exec('rm -rf ' . escapeshellarg($root));
});
