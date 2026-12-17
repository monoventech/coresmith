<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\ApplyEngineSettings;
use App\Jobs\ApplyRedisSettings;
use App\Jobs\ReadDatabaseHealth;
use App\Models\DatabaseEngine;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineResize;
use App\Services\Database\EngineSettings;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const ENGINE_READING = ['version' => 'PostgreSQL 18.1', 'started' => 1796860800, 'size' => 1024, 'connections' => 12, 'max_connections' => 100, 'memory_mb' => 128, 'tables' => []];

function engineServer(string $os = 'ubuntu', int $memory = 3819): Server
{
    return Server::factory()->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => $os, 'meta' => ['memory_mb' => $memory]]);
}

function engineDatabase(Server $server, DatabaseType $type = DatabaseType::Postgresql, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => $type, 'name' => 'shop', 'port' => $type === DatabaseType::Mysql ? 3306 : 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, ...$attributes]);
}

function engineUser(Server $server, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $server->team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $server->team_id])->save();

    return $user->fresh();
}

function engineRead(ManagedDatabase $database, array $reading = []): void
{
    $read = [...ENGINE_READING, ...$reading];
    Cache::put('database-health:' . $database->getKey(), $read, 300);

    if ($read['memory_mb'] > 0) {
        Cache::put("database-engine:{$database->server_id}:{$database->type->value}", [$read['memory_mb'], $read['max_connections']], 300);
    }
}

function engineTransport(FakeSSHTransport $transport): FakeSSHTransport
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('an engine is suggested an eighth of its server, counted in whole gigabytes', function (int $serverMb, int $suggested, int $largest, int $most) {
    expect(EngineSettings::suggested(DatabaseType::Postgresql, $serverMb)->memoryMb)->toBe($suggested)
        ->and(EngineSettings::suggested(DatabaseType::Postgresql, $serverMb)->connections)->toBe(100)
        ->and(EngineSettings::suggested(DatabaseType::Mysql, $serverMb)->connections)->toBe(151)
        ->and(EngineSettings::largest($serverMb))->toBe($largest)
        ->and(EngineSettings::most($serverMb))->toBe($most);
})->with([
    '1 GB' => [957, 128, 512, 200],
    '2 GB' => [1964, 256, 1024, 200],
    '4 GB' => [3819, 512, 2048, 400],
    '8 GB' => [7751, 1024, 4096, 800],
    '32 GB' => [32051, 4096, 16384, 1000],
]);

test('the other PostgreSQL settings follow the server and the connections', function (int $serverMb, EngineSettings $settings, array $expected) {
    expect($settings->postgres($serverMb))->toBe($expected);
})->with([
    'small' => [957, new EngineSettings(128, 100), ['shared_buffers' => '128MB', 'max_connections' => '100', 'effective_cache_size' => '478MB', 'work_mem' => '4MB', 'maintenance_work_mem' => '64MB']],
    'many connections' => [7751, new EngineSettings(1024, 400), ['shared_buffers' => '1024MB', 'max_connections' => '400', 'effective_cache_size' => '3875MB', 'work_mem' => '4MB', 'maintenance_work_mem' => '242MB']],
    'large' => [128000, new EngineSettings(16000, 100), ['shared_buffers' => '16000MB', 'max_connections' => '100', 'effective_cache_size' => '64000MB', 'work_mem' => '64MB', 'maintenance_work_mem' => '1024MB']],
]);

test('the page shows what the engine uses now and what Coresmith suggests', function () {
    $server = engineServer();
    $database = engineDatabase($server);
    engineRead($database);

    $this->actingAs(engineUser($server))->get(route('servers.databases.show', [$server, $database]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('engine', ['name' => 'PostgreSQL', 'memory_mb' => 128, 'max_connections' => 100, 'suggested_mb' => 512, 'smallest_mb' => 128, 'largest_mb' => 2048, 'step_mb' => 1, 'fewest' => 20, 'pooling' => false, 'most' => 400, 'restarts' => true, 'changing' => false, 'upgrading' => false, 'error' => null, 'can_change' => true]));
});

test("the page leads people who may change the server to the engine's log", function (TeamRole $role, bool $leads) {
    Queue::fake();
    $server = engineServer();
    $database = engineDatabase($server);

    $this->actingAs(engineUser($server, $role))->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('logs_href', $leads ? route('servers.logs', [$server, 'window' => '24h', 'sources' => ['databases']]) : null)->etc());
})->with([[TeamRole::Owner, true], [TeamRole::Member, false]]);

test('the settings are only there for an engine Coresmith set up and has read', function (DatabaseType $type, array $attributes, ?array $reading) {
    $server = engineServer();
    $database = engineDatabase($server, $type, $attributes);
    $reading === null ? Queue::fake() : engineRead($database, $reading);
    Queue::fake();

    $this->actingAs(engineUser($server))->get(route('servers.databases.show', [$server, $database]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->where('engine', null));
})->with([
    "somebody else's" => [DatabaseType::Postgresql, ['is_external' => true], []],
    'still being created' => [DatabaseType::Postgresql, ['status' => ManagedDatabase::CREATING], []],
    'not read yet' => [DatabaseType::Postgresql, [], null],
    'read by an older Coresmith' => [DatabaseType::Postgresql, [], ['memory_mb' => 0]],
    'Redis' => [DatabaseType::Redis, ['port' => 6380], []],
]);

test('MySQL takes memory in steps and without a restart, and MariaDB restarts', function (string $os, string $name, bool $restarts) {
    $server = engineServer($os);
    $database = engineDatabase($server, DatabaseType::Mysql);
    engineRead($database, ['max_connections' => 151]);

    $this->actingAs(engineUser($server))->get(route('servers.databases.show', [$server, $database]))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('engine.name', $name)->where('engine.restarts', $restarts)->where('engine.step_mb', 128)->etc());
})->with([['ubuntu', 'MySQL', false], ['rocky', 'MySQL', false], ['debian', 'MariaDB', true], ['amzn', 'MariaDB', true]]);

test('saving asks the engine for the new settings and records who did', function (DatabaseType $type, string $os, string $said) {
    Queue::fake();
    $server = engineServer($os);
    $database = engineDatabase($server, $type);
    $owner = engineUser($server);

    $this->actingAs($owner)->from(route('servers.databases.show', [$server, $database]))
        ->put(route('servers.databases.engine.update', [$server, $database]), ['memory_mb' => 512, 'max_connections' => 200])
        ->assertSessionHasNoErrors()->assertSessionHas('success', $said);

    $engine = DatabaseEngine::query()->sole();

    expect($engine->wanted)->toBeInAnyKeyOrder(['memory_mb' => 512, 'max_connections' => 200, 'suggested' => true])
        ->and($engine->memory_mb)->toBeNull()
        ->and($engine->changing())->toBeTrue()
        ->and(Activity::query()->where('description', 'engine_settings_changed')->sole()->causer_id)->toBe($owner->id);

    Queue::assertPushed(ApplyEngineSettings::class, fn(ApplyEngineSettings $job): bool => $job->engine->is($engine));

    $this->actingAs($owner)->put(route('servers.databases.engine.update', [$server, $database]), ['memory_mb' => 1024, 'max_connections' => 200])
        ->assertSessionHasErrors(['memory_mb' => "{$engine->name()} is still taking the last change. Try again in a moment."]);

    Queue::assertPushed(ApplyEngineSettings::class, 1);
})->with([
    [DatabaseType::Postgresql, 'ubuntu', 'Saved. PostgreSQL restarts to take the new settings.'],
    [DatabaseType::Mysql, 'debian', 'Saved. MariaDB restarts to take the new settings.'],
    [DatabaseType::Mysql, 'ubuntu', 'Saved. MySQL takes the new settings in a moment, without a restart.'],
]);

test('numbers the server has no room for are refused', function (DatabaseType $type, array $sent, string $field, string $message) {
    Queue::fake();
    $server = engineServer();
    $database = engineDatabase($server, $type);

    $this->actingAs(engineUser($server))->put(route('servers.databases.engine.update', [$server, $database]), ['memory_mb' => 512, 'max_connections' => 100, ...$sent])
        ->assertSessionHasErrors([$field => $message]);

    Queue::assertNothingPushed();
})->with([
    [DatabaseType::Postgresql, ['memory_mb' => 4096], 'memory_mb', 'Enter between 128 and 2048 MB.'],
    [DatabaseType::Postgresql, ['memory_mb' => 64], 'memory_mb', 'Enter between 128 and 2048 MB.'],
    [DatabaseType::Postgresql, ['memory_mb' => ''], 'memory_mb', 'Enter between 128 and 2048 MB.'],
    [DatabaseType::Postgresql, ['max_connections' => 5000], 'max_connections', 'Enter between 20 and 400 connections.'],
    [DatabaseType::Postgresql, ['max_connections' => 'lots'], 'max_connections', 'Enter between 20 and 400 connections.'],
    [DatabaseType::Mysql, ['memory_mb' => 500], 'memory_mb', 'MySQL takes memory in steps of 128 MB, such as 256 or 384.'],
]);

test('connections stay above what connection pooling may open', function (DatabaseType $type, int $asked, ?string $refusal) {
    Queue::fake();
    $server = engineServer();
    $pooled = engineDatabase($server);
    DatabasePool::factory()->for($pooled, 'database')->create(['size' => 60]);
    $answer = $this->actingAs(engineUser($server))->put(route('servers.databases.engine.update', [$server, $type === DatabaseType::Postgresql ? $pooled : engineDatabase($server, $type, ['name' => 'blog'])]), ['memory_mb' => 512, 'max_connections' => $asked]);

    $refusal === null ? $answer->assertSessionHasNoErrors() : $answer->assertSessionHasErrors(['max_connections' => $refusal]);
})->with([
    'too few' => [DatabaseType::Postgresql, 79, 'Enter between 80 and 400 connections. Connection pooling needs that many.'],
    'just enough' => [DatabaseType::Postgresql, 80, null],
    'another engine' => [DatabaseType::Mysql, 20, null],
]);

test('only people who may change the server can change its engines', function (TeamRole $role, int $status) {
    Queue::fake();
    $server = engineServer();
    $database = engineDatabase($server);

    $this->actingAs(engineUser($server, $role))->put(route('servers.databases.engine.update', [$server, $database]), ['memory_mb' => 512, 'max_connections' => 100])->assertStatus($status);
})->with([[TeamRole::Owner, 302], [TeamRole::Admin, 302], [TeamRole::Member, 403], [TeamRole::Developer, 404]]);

test('an engine that is not Coresmith\'s, or on another server, is not there to change', function () {
    $server = engineServer();
    $owner = engineUser($server);
    $external = engineDatabase($server, attributes: ['is_external' => true]);
    $elsewhere = engineDatabase(Server::factory()->for($server->team)->active()->create(), attributes: ['name' => 'other']);

    $this->actingAs($owner)->put(route('servers.databases.engine.update', [$server, $external]), ['memory_mb' => 512, 'max_connections' => 100])->assertNotFound();
    $this->actingAs($owner)->put(route('servers.databases.engine.update', [$server, $elsewhere]), ['memory_mb' => 512, 'max_connections' => 100])->assertNotFound();
});

function engineAsked(Server $server, DatabaseType $type = DatabaseType::Postgresql, array $attributes = []): DatabaseEngine
{
    return DatabaseEngine::factory()->for($server)->create(['type' => $type, 'memory_mb' => 128, 'max_connections' => 100, 'wanted' => ['memory_mb' => 512, 'max_connections' => 200, 'suggested' => true], ...$attributes]);
}

test('once the engine runs with the new settings they are kept, and its databases are read again', function () {
    $server = engineServer();
    $database = engineDatabase($server);
    engineRead($database);
    $engine = engineAsked($server, attributes: ['error' => 'An older problem.']);
    $transport = engineTransport((new FakeSSHTransport)->respondTo('shared_preload_libraries', "loads 1 \n"));

    ApplyEngineSettings::dispatchSync($engine);

    expect($engine->refresh()->only(['memory_mb', 'max_connections', 'suggested', 'wanted', 'error']))->toBe(['memory_mb' => 512, 'max_connections' => 200, 'suggested' => true, 'wanted' => null, 'error' => null])
        ->and(implode("\n", $transport->commands()))->toContain('shared_buffers')->toContain('512MB')
        ->and(app(DatabaseHealth::class)->cached($database))->toBeNull();
});

test('settings an engine refuses leave the old ones, and say why', function (string $output, int $exit, string $error) {
    $server = engineServer();
    $engine = engineAsked($server);
    engineTransport((new FakeSSHTransport)->respondTo('coresmith-engine', $output, $exit)->respondTo('shared_preload_libraries', "loads 1 \n"));

    ApplyEngineSettings::dispatchSync($engine);

    expect($engine->refresh()->only(['memory_mb', 'max_connections', 'wanted']))->toBe(['memory_mb' => 128, 'max_connections' => 100, 'wanted' => null])
        ->and($engine->error)->toBe($error);
})->with([
    'refused' => ["coresmith-engine: refused\n", 3, "PostgreSQL didn't start with 512 MB and 200 connections, so Coresmith put the old settings back."],
    'never began' => ['psql: error: no such file', 1, "Coresmith couldn't change PostgreSQL on forge-01, so nothing changed. psql: error: no such file"],
]);

test('a server out of reach is said plainly', function () {
    $server = engineServer();
    $engine = engineAsked($server);
    engineTransport((new FakeSSHTransport)->refuseConnections());

    ApplyEngineSettings::dispatchSync($engine);

    expect($engine->refresh()->error)->toBe('Coresmith lost touch with forge-01 while it changed PostgreSQL. Check forge-01 is online, then save again.')
        ->and($engine->wanted)->toBeNull();
});

test('a change waits for a backup or a restore to finish', function (bool $restoring) {
    $server = engineServer();
    engineDatabase($server, attributes: ['restore' => $restoring ? ['state' => 'running'] : null]);
    $engine = engineAsked($server);
    $transport = engineTransport((new FakeSSHTransport)->respondTo('coresmith-engine', 'coresmith-engine: busy', 76)->respondTo('shared_preload_libraries', "loads 1 \n"));

    $job = (new ApplyEngineSettings($engine))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(ApplyEngineSettings::BUSY_DELAY_SECONDS);
    expect($engine->refresh()->changing())->toBeTrue()
        ->and(str_contains(implode("\n", $transport->commands()), 'coresmith-engine'))->toBe(!$restoring);
})->with(['a backup' => false, 'a restore' => true]);

test('a change that was lost can be asked for again', function () {
    $server = engineServer();
    $engine = engineAsked($server);

    expect($engine->changing())->toBeTrue();

    $this->travel(DatabaseEngine::GIVES_UP_MINUTES + 1)->minutes();
    expect($engine->changing())->toBeFalse();

    (new ApplyEngineSettings($engine))->failed(null);
    expect($engine->refresh()->error)->toBe('The change to PostgreSQL stopped before it finished. Save again.')
        ->and($engine->wanted)->toBeNull();
});

test('a server that gets smaller has its engines fitted first', function (array $attributes, int $memory) {
    $server = engineServer(memory: 15600);
    $engine = DatabaseEngine::factory()->for($server)->create(['memory_mb' => 2048, 'max_connections' => 300, ...$attributes]);
    $transport = engineTransport((new FakeSSHTransport)->respondTo('shared_preload_libraries', "loads 1 \n"));

    app(EngineResize::class)->before($server, 4096);

    expect($engine->refresh()->only(['memory_mb', 'max_connections', 'suggested']))->toBe(['memory_mb' => $memory, 'max_connections' => 300, 'suggested' => $attributes['suggested']])
        ->and(implode("\n", $transport->commands()))->toContain("{$memory}MB");
})->with([
    'one that follows the suggestion' => [['suggested' => true], 512],
    'one somebody set' => [['suggested' => false, 'memory_mb' => 8192], 2048],
]);

test('a server that grows is left alone until it is back', function () {
    $server = engineServer();
    DatabaseEngine::factory()->for($server)->create(['memory_mb' => 512, 'suggested' => true]);
    $transport = engineTransport(new FakeSSHTransport);

    app(EngineResize::class)->before($server, 16384);
    app(EngineResize::class)->before($server, null);

    expect($transport->commands())->toBe([]);
});

test('after a resize an engine that follows the suggestion follows it again', function () {
    Queue::fake();
    $server = engineServer(memory: 15600);
    $follows = DatabaseEngine::factory()->for($server)->create(['memory_mb' => 512, 'max_connections' => 300, 'suggested' => true]);
    $chosen = DatabaseEngine::factory()->for($server)->create(['type' => DatabaseType::Mysql, 'memory_mb' => 512, 'suggested' => false]);

    app(EngineResize::class)->after($server);

    expect($follows->refresh()->wanted)->toBeInAnyKeyOrder(['memory_mb' => 2048, 'max_connections' => 300, 'suggested' => true])
        ->and($chosen->refresh()->wanted)->toBeNull();
    Queue::assertPushed(ApplyEngineSettings::class, 1);
    Queue::assertPushed(ApplyEngineSettings::class, fn(ApplyEngineSettings $job): bool => $job->engine->is($follows) && $job->memoryMb === 15600);
});

test('a Redis without a limit of its own follows the new size too', function () {
    Queue::fake();
    $server = engineServer();
    $follows = engineDatabase($server, DatabaseType::Redis, ['name' => 'cache', 'port' => 6380, 'max_memory_mb' => null]);
    engineDatabase($server, DatabaseType::Redis, ['name' => 'queue', 'port' => 6381, 'max_memory_mb' => 256]);
    engineDatabase($server, DatabaseType::Redis, ['name' => 'shared', 'port' => ManagedDatabase::SHARED_REDIS_PORT, 'max_memory_mb' => null]);

    ApplyRedisSettings::followSize($server);

    Queue::assertPushed(ApplyRedisSettings::class, 1);
    Queue::assertPushed(ApplyRedisSettings::class, fn(ApplyRedisSettings $job): bool => $job->database->is($follows) && $job->delay !== null);
});

test('an engine Coresmith installs starts out fitted to its server', function (DatabaseType $type, int $connections) {
    $server = engineServer();
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3)->respondTo('shared_preload_libraries', "loads 1 \n");

    app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($server, $transport))->connect(), $type);

    expect(DatabaseEngine::query()->sole()->only(['type', 'memory_mb', 'max_connections', 'suggested']))->toBe(['type' => $type, 'memory_mb' => 512, 'max_connections' => $connections, 'suggested' => true]);
})->with([[DatabaseType::Postgresql, 100], [DatabaseType::Mysql, 151]]);

test('an engine already in use is never restarted by a new database, and one that will not be fitted still works', function () {
    $server = engineServer();
    engineDatabase($server);
    $transport = (new FakeSSHTransport)->respondTo('shared_preload_libraries', "loads 1 \n");

    app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($server, $transport))->connect(), DatabaseType::Postgresql);

    expect(implode("\n", $transport->commands()))->not->toContain('coresmith-engine')
        ->and(DatabaseEngine::query()->exists())->toBeFalse();

    $fresh = engineServer();
    $refuses = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3)->respondTo('coresmith-engine', "coresmith-engine: refused\n", 3)->respondTo('shared_preload_libraries', "loads 1 \n");

    expect(app(DatabaseManager::class)->ensureServerInstalled((new SSHConnection($fresh, $refuses))->connect(), DatabaseType::Postgresql))->toBeFalse()
        ->and(DatabaseEngine::query()->exists())->toBeFalse();
});

test('the engine is read along with the rest of a database\'s health', function (DatabaseType $type, string $answer) {
    $server = engineServer();
    $database = engineDatabase($server, $type);
    engineTransport((new FakeSSHTransport)->respondTo($type === DatabaseType::Mysql ? 'mysql' : 'psql', $answer));

    ReadDatabaseHealth::dispatchSync($database);

    expect(app(DatabaseHealth::class)->cached($database))->toMatchArray(['memory_mb' => 512, 'max_connections' => 200]);

    $this->travel(1)->hour();
    expect(app(DatabaseHealth::class)->cached($database))->toBeNull()
        ->and(app(DatabaseHealth::class)->engine($database))->toEqual(new EngineSettings(512, 200));
})->with([
    [DatabaseType::Postgresql, '{"version":"18.1","started":1796860800,"size":10,"connections":1,"max_connections":200,"memory_mb":512,"tables":[]}'],
    [DatabaseType::Mysql, "version\t8.4.5\nUptime\t100\nThreads_connected\t2\nmax_connections\t200\nmemory_mb\t512\nsize\t10\n"],
]);
