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
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\EngineUpgradeNotification;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\EngineWatch;
use App\Services\Database\PostgresExtensions;
use App\Services\Database\PostgresVersions;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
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
        ->and(PostgresVersions::canChangeOn(versionedServer(['os_name' => 'rocky', 'os_version' => '9.8'])))->toBeFalse();
});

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

    $this->get($create)->assertInertia(fn(AssertableInertia $page) => $page->where('postgres', ['versions' => [16, 17, 18, 19], 'system' => 'Ubuntu']));
    $this->post(route('servers.databases.store', $server), ['type' => 'postgresql', 'application_id' => $app->id, 'privilege_level' => 'standard', 'version' => 12])->assertSessionHasErrors(['version' => 'Pick one of the versions listed.']);
    $this->post(route('servers.databases.store', $server), ['type' => 'postgresql', 'application_id' => $app->id, 'privilege_level' => 'standard', 'version' => 18])->assertSessionHasNoErrors();

    expect(DatabaseEngine::of($server, DatabaseType::Postgresql)->starts_on)->toBe(18);
    $this->get($create)->assertInertia(fn(AssertableInertia $page) => $page->where('postgres.versions', []));
});

test("a system's own version leaves nothing to remember, and a system that can't change has no choice", function () {
    $server = versionedServer();
    DatabaseEngine::startOn($server, 16);
    DatabaseEngine::startOn($rocky = versionedServer(['os_name' => 'rocky', 'os_version' => '9.8']), 18);

    expect(DatabaseEngine::of($server, DatabaseType::Postgresql)->starts_on)->toBeNull()
        ->and(DatabaseEngine::query()->where('server_id', $rocky->getKey())->exists())->toBeFalse()
        ->and(PostgresVersions::toStartOn($rocky))->toBe([]);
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
