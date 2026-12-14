<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\RedisRole;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Jobs\ApplyRedisSettings;
use App\Jobs\ReadRedisUsage;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\User;
use App\Services\Database\DatabaseManager;
use App\Services\Database\RedisInstance;
use App\Services\Database\RedisMemory;
use App\Services\Database\RedisUsage;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function redisSettingsServer(array $attributes = []): Server
{
    return Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'status' => ServerStatus::Active, 'meta' => ['memory_mb' => 2048], ...$attributes]);
}

function redisSettingsDatabase(?Server $server = null, array $attributes = []): ManagedDatabase
{
    $server ??= redisSettingsServer();

    return ManagedDatabase::factory()->for($server)->for($server->team)->create([
        'type' => DatabaseType::Redis,
        'port' => 6380,
        'name' => 'shop_cache',
        'db_user' => null,
        'db_password' => 'R3disPassw0rdValue',
        'status' => ManagedDatabase::READY,
        ...$attributes,
    ]);
}

function redisSettingsOwner(Server $server): User
{
    $owner = User::factory()->create();
    $server->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $owner->forceFill(['current_team_id' => $server->team_id])->save();

    return $owner->fresh();
}

function redisSettingsTransport(FakeSSHTransport $transport): void
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
}

function redisSettingsAofWritten(string $status = 'ok', int $rewriting = 0): string
{
    return "aof_enabled:1\r\naof_rewrite_in_progress:{$rewriting}\r\naof_rewrite_scheduled:0\r\naof_last_bgrewrite_status:{$status}\r\n";
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('each role writes how Redis evicts and what it keeps on disk', function () {
    expect(RedisRole::Mixed->configLines())->toBe(['maxmemory-policy volatile-lru', 'appendonly yes', 'appendfsync everysec', 'save 3600 1', 'save 300 100', 'save 60 10000'])
        ->and(RedisRole::Cache->configLines())->toBe(['maxmemory-policy allkeys-lru', 'appendonly no', 'save ""'])
        ->and(RedisRole::Mixed->settings()['save'])->toBe('3600 1 300 100 60 10000')
        ->and(RedisRole::Cache->settings()['save'])->toBe('');
});

test('a Redis gets a tenth of its server\'s memory by default, at least 64 MB, and at most three quarters', function () {
    $measured = redisSettingsServer(['meta' => ['memory_mb' => 1024]]);
    ServerMetric::factory()->for($measured)->create(['memory_total_mb' => 4096, 'recorded_at' => now()]);

    expect(RedisMemory::defaultFor(redisSettingsServer()))->toBe(204)
        ->and(RedisMemory::largestFor(redisSettingsServer()))->toBe(1536)
        ->and(RedisMemory::defaultFor(redisSettingsServer(['meta' => ['memory_mb' => 512]])))->toBe(64)
        ->and(RedisMemory::defaultFor($measured))->toBe(409)
        ->and(RedisMemory::defaultFor(redisSettingsServer(['meta' => []])))->toBe(102);
});

test('a new Redis starts with its memory limit and role in its config, and is marked as written', function () {
    $transport = (new FakeSSHTransport)->respondTo('ping', "PONG\n");
    $database = redisSettingsDatabase();

    app(DatabaseManager::class)->create((new SSHConnection($database->server, $transport))->connect(), $database, 'R3disPassw0rdValue');

    $config = $transport->uploads()['/etc/coresmith-redis/6380.conf'];

    expect($config)->toContain("maxmemory 204mb\nmaxmemory-policy volatile-lru\nappendonly yes\nappendfsync everysec\nsave 3600 1\n")
        ->and($database->fresh()->redis_written_at)->not->toBeNull();
});

test('a rotated password keeps the Redis settings in its config', function () {
    $transport = (new FakeSSHTransport)->respondTo('ping', "PONG\n");
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 300, 'redis_role' => RedisRole::Cache]);

    app(DatabaseManager::class)->changePassword((new SSHConnection($database->server, $transport))->connect(), $database, 'N3wR3disPassw0rd');

    expect($transport->uploads()['/etc/coresmith-redis/6380.conf'])->toContain("maxmemory 300mb\nmaxmemory-policy allkeys-lru\nappendonly no\nsave \"\"\n");
});

test('rotating the password of a Redis without an append-only file loads its snapshot first, then turns the file on live', function () {
    $transport = (new FakeSSHTransport)->respondTo('ping', "PONG\n")->respondTo('[ -e', '', 1)->respondTo('INFO memory', "used_memory:10485760\r\n")->respondTo('INFO persistence', redisSettingsAofWritten());
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 300]);
    $atRestart = null;
    $transport->onCommand('systemctl restart', function () use ($transport, &$atRestart): void {
        $atRestart = $transport->uploads()['/etc/coresmith-redis/6380.conf'];
    });

    app(DatabaseManager::class)->changePassword((new SSHConnection($database->server, $transport))->connect(), $database, 'N3wR3disPassw0rd');

    expect($atRestart)->toContain("requirepass N3wR3disPassw0rd\n")
        ->and($atRestart)->toContain("appendonly no\n")
        ->and($transport->inputFor('INFO memory'))->toBe('R3disPassw0rdValue')
        ->and(collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'CONFIG SET')))->toContain('CONFIG SET appendonly "yes"')
        ->and($transport->uploads()['/etc/coresmith-redis/6380.conf'])->toContain("maxmemory 300mb\nmaxmemory-policy volatile-lru\nappendonly yes\n");
});

test('rotating the password of a Redis that has its append-only file restarts straight onto it', function () {
    $transport = (new FakeSSHTransport)->respondTo('ping', "PONG\n")->respondTo('INFO memory', "used_memory:10485760\r\n");
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 300]);

    app(DatabaseManager::class)->changePassword((new SSHConnection($database->server, $transport))->connect(), $database, 'N3wR3disPassw0rd');

    expect($transport->uploads()['/etc/coresmith-redis/6380.conf'])->toContain("appendonly yes\n")
        ->and(implode("\n", $transport->commands()))->not->toContain('CONFIG SET');
});

test('rotating the password never writes a limit below what Redis holds', function () {
    $transport = (new FakeSSHTransport)->respondTo('ping', "PONG\n")->respondTo('INFO memory', "used_memory:524288000\r\n");
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 64]);

    app(DatabaseManager::class)->changePassword((new SSHConnection($database->server, $transport))->connect(), $database, 'N3wR3disPassw0rd');

    expect($transport->uploads()['/etc/coresmith-redis/6380.conf'])->toContain("maxmemory 750mb\n")
        ->and($database->fresh()->max_memory_mb)->toBe(750);
});

test('new settings reach a running Redis without a restart, with the password only on standard input', function () {
    $transport = (new FakeSSHTransport)->respondTo('INFO memory', "used_memory:10485760\r\n");
    redisSettingsTransport($transport);
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 128, 'redis_role' => RedisRole::Cache, 'redis_error' => 'old']);
    $atSet = 'not run';
    $transport->onCommand('CONFIG SET', function () use ($transport, &$atSet): void {
        $atSet = $transport->uploads()['/etc/coresmith-redis/6380.conf'] ?? null;
    });

    (new ApplyRedisSettings($database))->handle(app(SSHConnectionManager::class), app(RedisInstance::class));

    expect($atSet)->toBeNull()
        ->and($transport->uploads()['/etc/coresmith-redis/6380.conf'])->toContain("maxmemory 128mb\nmaxmemory-policy allkeys-lru\nappendonly no\n");

    $set = collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'CONFIG SET'));

    expect($set)->toContain('CONFIG SET maxmemory "128mb"')
        ->and($set)->toContain('CONFIG SET maxmemory-policy "allkeys-lru"')
        ->and($set)->toContain('CONFIG SET appendonly "no"')
        ->and($set)->toContain('CONFIG SET save ""')
        ->and($set)->not->toContain('R3disPassw0rdValue')
        ->and($transport->inputFor('CONFIG SET'))->toBe('R3disPassw0rdValue')
        ->and(implode("\n", $transport->commands()))->not->toContain('systemctl restart')
        ->and(implode("\n", $transport->commands()))->toContain("rm -rf '/var/lib/coresmith-redis/6380/appendonlydir'")
        ->and($database->fresh()->redis_written_at)->not->toBeNull()
        ->and($database->fresh()->redis_error)->toBeNull();
});

test('a limit someone chose below what Redis holds is refused with what to do, and the last good limit stays', function () {
    $transport = (new FakeSSHTransport)->respondTo('INFO memory', "used_memory:524288000\r\n");
    redisSettingsTransport($transport);
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 64]);

    (new ApplyRedisSettings($database, ['max_memory_mb' => 600, 'redis_role' => 'mixed', 'redis_written_at' => '2026-12-14T10:00:00+00:00']))->handle(app(SSHConnectionManager::class), app(RedisInstance::class));

    $fresh = $database->fresh();

    expect($fresh->redis_error)->toBe('Redis holds 500 MB now, more than the 64 MB you chose, so Coresmith kept its limit at 600 MB. Choose a higher limit, or clear keys it no longer needs, then save again.')
        ->and($fresh->max_memory_mb)->toBe(600)
        ->and($fresh->redis_role)->toBe(RedisRole::Mixed)
        ->and($fresh->redis_written_at?->toDateTimeString())->toBe('2026-12-14 10:00:00')
        ->and(implode("\n", $transport->commands()))->not->toContain('CONFIG SET');
});

test('a cache-only Redis takes a limit below what it holds, since it drops keys to fit', function () {
    $transport = (new FakeSSHTransport)->respondTo('INFO memory', "used_memory:524288000\r\n");
    redisSettingsTransport($transport);
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 64, 'redis_role' => RedisRole::Cache]);

    (new ApplyRedisSettings($database))->handle(app(SSHConnectionManager::class), app(RedisInstance::class));

    expect($database->fresh()->redis_error)->toBeNull()
        ->and($database->fresh()->redis_written_at)->not->toBeNull()
        ->and(collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'CONFIG SET')))->toContain('CONFIG SET maxmemory "64mb"');
});

test('the default limit never lands below what an existing Redis already holds', function () {
    $transport = (new FakeSSHTransport)->respondTo('INFO memory', "used_memory:419430400\r\n")->respondTo('INFO persistence', redisSettingsAofWritten());
    redisSettingsTransport($transport);
    $database = redisSettingsDatabase();

    (new ApplyRedisSettings($database))->handle(app(SSHConnectionManager::class), app(RedisInstance::class));

    expect($database->fresh()->max_memory_mb)->toBe(600)
        ->and(collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'CONFIG SET')))->toContain('CONFIG SET maxmemory "600mb"');
});

test("the default limit waits when Coresmith can't read what Redis holds", function () {
    $transport = (new FakeSSHTransport)->respondTo('INFO memory', '', 1);
    redisSettingsTransport($transport);
    $database = redisSettingsDatabase();

    (new ApplyRedisSettings($database))->handle(app(SSHConnectionManager::class), app(RedisInstance::class));

    expect($database->fresh()->redis_written_at)->toBeNull()
        ->and($database->fresh()->redis_error)->toBeNull()
        ->and(implode("\n", $transport->commands()))->not->toContain('CONFIG SET');
});

test('a Redis that refuses the settings is reported on its page', function () {
    $transport = (new FakeSSHTransport)->respondTo('INFO memory', "used_memory:10485760\r\n")->respondTo('CONFIG SET', "ERR CONFIG SET failed\n", 1);
    redisSettingsTransport($transport);
    $database = redisSettingsDatabase();

    (new ApplyRedisSettings($database))->handle(app(SSHConnectionManager::class), app(RedisInstance::class));

    expect($database->fresh()->redis_error)->toBe("Coresmith couldn't change Redis on {$database->server->name}. Redis refused the settings: ERR CONFIG SET failed")
        ->and($database->fresh()->redis_written_at)->toBeNull();
});

test('a Redis Coresmith cannot reach, or one still writing its append-only file, is left for the catch-up with no error', function (Closure $transport) {
    redisSettingsTransport($transport());
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 300]);

    (new ApplyRedisSettings($database))->handle(app(SSHConnectionManager::class), app(RedisInstance::class));

    expect($database->fresh()->redis_error)->toBeNull()
        ->and($database->fresh()->redis_written_at)->toBeNull();
})->with([
    'unreachable' => [fn() => (new FakeSSHTransport)->refuseConnections()],
    'not answering' => [fn() => (new FakeSSHTransport)->respondTo('INFO memory', "used_memory:10485760\r\n")->respondTo('CONFIG SET', "Could not connect to Redis at 127.0.0.1:6380: Connection refused\n", 1)],
    'still writing' => [fn() => (new FakeSSHTransport)->respondTo('INFO memory', "used_memory:10485760\r\n")->respondTo('INFO persistence', redisSettingsAofWritten(rewriting: 1))],
]);

test('a Redis that could not write its append-only file says to check the disk', function () {
    redisSettingsTransport((new FakeSSHTransport)->respondTo('INFO memory', "used_memory:10485760\r\n")->respondTo('INFO persistence', redisSettingsAofWritten('err')));
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 300]);

    (new ApplyRedisSettings($database))->handle(app(SSHConnectionManager::class), app(RedisInstance::class));

    expect($database->fresh()->redis_error)->toBe("Coresmith couldn't change Redis on {$database->server->name}. Redis on port 6380 couldn't write its append-only file. Check the server's disk has room, then save again.");
});

test('settings wait while the password of the same Redis is being changed', function () {
    $transport = new FakeSSHTransport;
    redisSettingsTransport($transport);
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 300]);
    $lock = $database->credentialsLock();
    $lock->get();

    try {
        (new ApplyRedisSettings($database))->handle(app(SSHConnectionManager::class), app(RedisInstance::class));
    } finally {
        $lock->release();
    }

    expect($transport->commands())->toBe([])
        ->and($database->fresh()->redis_written_at)->toBeNull();
});

test('the catch-up picks up every own Redis that has not had its settings written, a batch at a time', function () {
    Queue::fake();
    Cache::flush();
    $server = redisSettingsServer();
    $due = redisSettingsDatabase($server);
    redisSettingsDatabase($server, ['name' => 'written', 'port' => 6381, 'redis_written_at' => now()]);
    redisSettingsDatabase($server, ['name' => 'failing', 'port' => 6382, 'redis_error' => 'Redis holds 500 MB now.']);
    redisSettingsDatabase($server, ['name' => 'shared', 'port' => ManagedDatabase::SHARED_REDIS_PORT, 'db_password' => null]);
    redisSettingsDatabase($server, ['name' => 'creating', 'port' => 6383, 'status' => ManagedDatabase::CREATING]);
    redisSettingsDatabase(redisSettingsServer(['status' => ServerStatus::Provisioning]), ['name' => 'not_ready']);
    ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'ledger']);

    ApplyRedisSettings::catchUp();
    ApplyRedisSettings::catchUp();

    Queue::assertPushed(ApplyRedisSettings::class, 1);
    Queue::assertPushed(ApplyRedisSettings::class, fn(ApplyRedisSettings $job): bool => $job->database->is($due));
});

test('the catch-up sends at most twenty at a time', function () {
    Queue::fake();
    Cache::flush();
    $server = redisSettingsServer();

    foreach (range(1, ApplyRedisSettings::CATCH_UP_BATCH + 1) as $index) {
        redisSettingsDatabase($server, ['name' => "cache_{$index}", 'port' => 6380 + $index]);
    }

    ApplyRedisSettings::catchUp();

    Queue::assertPushed(ApplyRedisSettings::class, ApplyRedisSettings::CATCH_UP_BATCH);
});

test('an owner sets the memory limit and role, which are applied in the background and logged', function () {
    Queue::fake();
    $database = redisSettingsDatabase();
    $owner = redisSettingsOwner($database->server);

    $this->actingAs($owner)->from(route('servers.databases.show', [$database->server, $database]))
        ->put(route('servers.databases.redis.update', [$database->server, $database]), ['memory_mb' => 512, 'role' => 'cache'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Saved. Redis takes the new settings in a moment, without a restart.');

    $fresh = $database->fresh();

    expect($fresh->max_memory_mb)->toBe(512)
        ->and($fresh->redis_role)->toBe(RedisRole::Cache)
        ->and($fresh->redis_written_at)->toBeNull()
        ->and(Activity::query()->where('description', 'redis_settings_changed')->sole()->properties->all())->toEqual(['memory_mb' => 512, 'role' => 'cache']);

    Queue::assertPushed(ApplyRedisSettings::class, fn(ApplyRedisSettings $job): bool => $job->previous === ['max_memory_mb' => null, 'redis_role' => null, 'redis_written_at' => null]);
});

test('a limit outside what the server allows, or an unknown role, is refused with what to enter', function (array $input, string $field, string $message) {
    Queue::fake();
    $database = redisSettingsDatabase();

    $this->actingAs(redisSettingsOwner($database->server))
        ->put(route('servers.databases.redis.update', [$database->server, $database]), [...['memory_mb' => 256, 'role' => 'mixed'], ...$input])
        ->assertSessionHasErrors([$field => $message]);

    Queue::assertNothingPushed();
})->with([
    'too small' => [['memory_mb' => 16], 'memory_mb', 'Enter a memory limit between 32 and 1536 MB.'],
    'too large' => [['memory_mb' => 4096], 'memory_mb', 'Enter a memory limit between 32 and 1536 MB.'],
    'not a number' => [['memory_mb' => 'lots'], 'memory_mb', 'Enter a memory limit between 32 and 1536 MB.'],
    'unknown role' => [['role' => 'everything'], 'role', 'Choose what Redis holds.'],
]);

test('owners and admins set the memory of any Redis of its own, and developers only of one they added', function () {
    Queue::fake();
    $database = redisSettingsDatabase();
    $member = User::factory()->create();
    $database->server->team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $member->forceFill(['current_team_id' => $database->server->team_id])->save();
    $shared = redisSettingsDatabase($database->server, ['name' => 'shared', 'port' => ManagedDatabase::SHARED_REDIS_PORT, 'db_password' => null]);
    $owner = redisSettingsOwner($database->server);

    $developer = User::factory()->create();
    $database->server->team->members()->attach($developer, ['role' => TeamRole::Developer->value]);
    $developer->forceFill(['current_team_id' => $database->server->team_id])->save();
    app(TeamAccess::class)->grant($database->server->team, $developer, $database);
    $theirs = redisSettingsDatabase($database->server, ['name' => 'their_cache', 'port' => 6381, 'created_by' => $developer->id]);

    $this->actingAs($member->fresh())->put(route('servers.databases.redis.update', [$database->server, $database]), ['memory_mb' => 256, 'role' => 'mixed'])->assertForbidden();
    $this->actingAs($developer->fresh())->put(route('servers.databases.redis.update', [$database->server, $database]), ['memory_mb' => 256, 'role' => 'mixed'])->assertForbidden();
    $this->actingAs($owner)->put(route('servers.databases.redis.update', [$shared->server, $shared]), ['memory_mb' => 256, 'role' => 'mixed'])->assertNotFound();

    Queue::assertNothingPushed();

    $this->actingAs($developer->fresh())->put(route('servers.databases.redis.update', [$theirs->server, $theirs]), ['memory_mb' => 256, 'role' => 'cache'])->assertRedirect();

    Queue::assertPushed(ApplyRedisSettings::class, fn(ApplyRedisSettings $job): bool => $job->database->is($theirs));
});

test("a Redis database's page shows its limit, role and memory use, and asks for the use when it isn't known yet", function () {
    Queue::fake();
    $database = redisSettingsDatabase(attributes: ['max_memory_mb' => 256, 'redis_written_at' => now()]);
    $owner = redisSettingsOwner($database->server);

    $this->actingAs($owner)->get(route('servers.databases.show', [$database->server, $database]))
        ->assertInertia(fn($page) => $page
            ->where('redis_memory.memory_mb', 256)
            ->where('redis_memory.role', 'mixed')
            ->where('redis_memory.default_mb', 204)
            ->where('redis_memory.largest_mb', 1536)
            ->where('redis_memory.read', false)
            ->where('redis_memory.used_mb', null)
            ->where('redis_memory.applied', true)
            ->where('redis_memory.can_change', true)
            ->where('redis_memory.roles.1.label', 'Cache only'));

    Queue::assertPushed(ReadRedisUsage::class);

    Cache::put('redis-usage:' . $database->getKey(), ['used_mb' => 12], RedisUsage::CACHE_SECONDS);

    $this->actingAs($owner)->get(route('servers.databases.show', [$database->server, $database]))
        ->assertInertia(fn($page) => $page->where('redis_memory.read', true)->where('redis_memory.used_mb', 12));
});

test('PostgreSQL, MySQL and the shared Redis have no memory settings', function () {
    $server = redisSettingsServer();
    $owner = redisSettingsOwner($server);
    $postgres = ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'ledger']);
    $shared = redisSettingsDatabase($server, ['name' => 'shared', 'port' => ManagedDatabase::SHARED_REDIS_PORT, 'db_password' => null]);

    foreach ([$postgres, $shared] as $database) {
        $this->actingAs($owner)->get(route('servers.databases.show', [$server, $database]))
            ->assertInertia(fn($page) => $page->where('redis_memory', null));
    }
});
