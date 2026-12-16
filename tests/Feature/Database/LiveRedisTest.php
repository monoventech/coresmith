<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\RedisRole;
use App\Exceptions\RedisRefused;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\Redis\RedisKeys;
use App\Services\Database\Redis\RedisScripts;
use App\Services\Database\RedisInstance;
use App\Services\Database\SharedRedis;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;

function liveRedisSettings(): ?array
{
    $host = (string) getenv('CORESMITH_LIVE_REDIS_SSH_HOST');
    $user = (string) getenv('CORESMITH_LIVE_REDIS_SSH_USER');
    $key = (string) getenv('CORESMITH_LIVE_REDIS_SSH_KEY');

    if ($host === '' || $user === '' || $key === '' || !is_readable($key)) {
        return null;
    }

    return ['host' => $host, 'port' => (int) (getenv('CORESMITH_LIVE_REDIS_SSH_PORT') ?: 22), 'user' => $user, 'key' => (string) file_get_contents($key)];
}

function liveRedisConnection(): SSHConnection
{
    $settings = liveRedisSettings();
    $server = Server::factory()->create([
        'ip_address' => $settings['host'],
        'ssh_port' => $settings['port'],
        'ssh_user' => $settings['user'],
        'ssh_private_key' => $settings['key'],
        'host_key_fingerprint' => null,
        'os_name' => (string) (getenv('CORESMITH_LIVE_REDIS_OS') ?: 'ubuntu'),
    ]);

    return app(SSHConnectionManager::class)->for($server);
}

function liveRedisPing(SSHConnection $connection, int $port, ?string $password): string
{
    $ping = $password === null
        ? "redis-cli -p {$port} ping"
        : 'sh -c ' . escapeshellarg("REDISCLI_AUTH=\"\$(cat)\" exec redis-cli -p {$port} ping");

    return trim(($password === null ? $connection->execute($ping) : $connection->executeWithInput($ping, $password))->output);
}

function liveRedisRun(SSHConnection $connection, int $port, string $password, string $script): string
{
    return trim($connection->executeWithInput('sh -c ' . escapeshellarg('REDISCLI_AUTH="$(cat)"; export REDISCLI_AUTH; ' . $script), $password, sudo: true)->throw()->output);
}

function liveRedisKeys(SSHConnection $connection, int $port, string $password): int
{
    return (int) liveRedisRun($connection, $port, $password, "redis-cli -p {$port} DBSIZE");
}

function liveRedisRestart(SSHConnection $connection, int $port, string $password): void
{
    $connection->execute("systemctl reset-failed coresmith-redis-{$port}.service; systemctl restart coresmith-redis-{$port}.service", sudo: true)->throw();

    foreach (range(1, 50) as $ignored) {
        if (liveRedisPing($connection, $port, $password) === 'PONG') {
            return;
        }

        usleep(200_000);
    }

    throw new RuntimeException("Redis on port {$port} didn't come back.");
}

function liveRedisAsBefore(SSHConnection $connection, int $port, string $password): void
{
    liveRedisRun($connection, $port, $password, "redis-cli -p {$port} CONFIG SET appendonly no");
    $connection->execute("rm -rf /var/lib/coresmith-redis/{$port}/appendonlydir /var/lib/coresmith-redis/{$port}/appendonly.aof", sudo: true)->throw();
    $connection->uploadContent(implode("\n", ['bind 127.0.0.1', "port {$port}", 'protected-mode yes', "requirepass {$password}", "dir /var/lib/coresmith-redis/{$port}", 'daemonize no', 'logfile ""']) . "\n", RedisInstance::configPath($port));
}

beforeEach(function () {
    if (liveRedisSettings() === null) {
        $this->markTestSkipped('No live Redis server configured. Set CORESMITH_LIVE_REDIS_SSH_HOST, CORESMITH_LIVE_REDIS_SSH_USER and CORESMITH_LIVE_REDIS_SSH_KEY (a private key file), and optionally CORESMITH_LIVE_REDIS_SSH_PORT and CORESMITH_LIVE_REDIS_OS, for a server where that user has sudo.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
});

test('two Redis databases on a real server are two instances that only open with their own password', function () {
    $connection = liveRedisConnection();
    $instances = app(RedisInstance::class);

    try {
        app(DatabaseManager::class)->ensureServerInstalled($connection, DatabaseType::Redis);

        expect(trim($connection->execute('ss -Hltn | grep -c ":6379 " || true')->output))->toBe('0');

        $instances->create($connection, 6380, 'FirstInstancePassw0rdValue', 256, RedisRole::Mixed);
        $instances->create($connection, 6381, 'SecondInstancePassw0rdValue', 256, RedisRole::Mixed);

        expect(liveRedisPing($connection, 6380, 'FirstInstancePassw0rdValue'))->toBe('PONG')
            ->and(liveRedisPing($connection, 6381, 'SecondInstancePassw0rdValue'))->toBe('PONG')
            ->and(liveRedisPing($connection, 6380, 'SecondInstancePassw0rdValue'))->not->toBe('PONG')
            ->and(liveRedisPing($connection, 6381, 'FirstInstancePassw0rdValue'))->not->toBe('PONG')
            ->and(liveRedisPing($connection, 6380, null))->toContain('NOAUTH');

        expect($connection->execute('sudo -u nobody cat /etc/coresmith-redis/6380.conf')->successful())->toBeFalse()
            ->and($connection->execute('sudo -u nobody ls /var/lib/coresmith-redis/6380')->successful())->toBeFalse()
            ->and(trim($connection->execute("ps -eo args | grep -c '[F]irstInstancePassw0rdValue' || true")->output))->toBe('0');

        $instances->changePassword($connection, 6380, 'FirstInstancePassw0rdValue', 'RotatedInstancePassw0rdValue', 256, RedisRole::Mixed);

        expect(liveRedisPing($connection, 6380, 'RotatedInstancePassw0rdValue'))->toBe('PONG')
            ->and(liveRedisPing($connection, 6380, 'FirstInstancePassw0rdValue'))->not->toBe('PONG');
    } finally {
        $instances->drop($connection, 6380);
        $instances->drop($connection, 6381);
    }

    expect(trim($connection->execute('ss -Hltn | grep -cE ":638[01] " || true')->output))->toBe('0')
        ->and($connection->execute('id -u coresmith-redis-6380')->successful())->toBeFalse()
        ->and($connection->execute('test -e /etc/systemd/system/coresmith-redis-6380.service')->successful())->toBeFalse();

    $connection->disconnect();
});

test('the shared Redis on a real server is counted, refused while an app holds a connection, then turned off', function () {
    if (!in_array(getenv('CORESMITH_LIVE_REDIS_OS') ?: 'ubuntu', ['ubuntu', 'debian'], true)) {
        $this->markTestSkipped('This test installs the shared Redis with apt, which only Debian and Ubuntu have.');
    }

    $connection = liveRedisConnection();
    $shared = app(SharedRedis::class);
    $connection->execute('DEBIAN_FRONTEND=noninteractive apt-get install -y -qq redis-server && systemctl enable --now redis-server', sudo: true, timeout: 600)->throw();

    try {
        $connection->execute("nohup sh -c 'redis-cli -p 6379 BLPOP coresmith-live-held 15' >/dev/null 2>&1 & sleep 1");

        expect($shared->connections($connection))->toBe(1);

        $connection->execute('redis-cli -p 6379 CLIENT KILL TYPE normal >/dev/null', sudo: true);

        expect($shared->connections($connection))->toBe(0);

        $shared->turnOff($connection);

        expect(trim($connection->execute('ss -Hltn | grep -c ":6379 " || true')->output))->toBe('0')
            ->and(trim($connection->execute('systemctl is-enabled redis-server || true')->output))->toBe('disabled')
            ->and($connection->server()->fresh()->meta['shared_redis'] ?? null)->toBe('off');
    } finally {
        $connection->execute('DEBIAN_FRONTEND=noninteractive apt-get purge -y -qq redis-server', sudo: true, timeout: 600);
        $connection->disconnect();
    }
});

test('keys in a Redis from before memory settings survive the settings, restarts, a rotated password, a move and Cache only until a restart', function () {
    $connection = liveRedisConnection();
    $instances = app(RedisInstance::class);
    $first = 'OlderInstancePassw0rdValue';
    $rotated = 'RotatedOlderPassw0rdValue';

    try {
        app(DatabaseManager::class)->ensureServerInstalled($connection, DatabaseType::Redis);
        $instances->create($connection, 6382, $first, 256, RedisRole::Mixed);
        liveRedisAsBefore($connection, 6382, $first);
        liveRedisRun($connection, 6382, $first, 'for i in $(seq 1 200); do redis-cli -p 6382 SET key:$i value:$i >/dev/null; done; redis-cli -p 6382 RPUSH queue job-1 job-2 job-3 >/dev/null; redis-cli -p 6382 SAVE >/dev/null');
        liveRedisRestart($connection, 6382, $first);

        expect(liveRedisKeys($connection, 6382, $first))->toBe(201);

        $instances->apply($connection, 6382, $first, 256, RedisRole::Mixed);

        expect(liveRedisKeys($connection, 6382, $first))->toBe(201)
            ->and(liveRedisRun($connection, 6382, $first, 'redis-cli -p 6382 INFO persistence'))->toContain('aof_enabled:1');

        liveRedisRestart($connection, 6382, $first);

        expect(liveRedisKeys($connection, 6382, $first))->toBe(201);

        liveRedisAsBefore($connection, 6382, $first);
        $instances->changePassword($connection, 6382, $first, $rotated, 256, RedisRole::Mixed);

        expect(liveRedisKeys($connection, 6382, $rotated))->toBe(201)
            ->and(liveRedisRun($connection, 6382, $rotated, 'redis-cli -p 6382 INFO persistence'))->toContain('aof_enabled:1');

        liveRedisRestart($connection, 6382, $rotated);

        expect(liveRedisKeys($connection, 6382, $rotated))->toBe(201)
            ->and(liveRedisRun($connection, 6382, $rotated, 'redis-cli -p 6382 LRANGE queue 0 -1'))->toBe("job-1\njob-2\njob-3");

        $instances->create($connection, 6383, $rotated, 256, RedisRole::Mixed);
        liveRedisRun($connection, 6382, $rotated, 'redis-cli -p 6382 SAVE >/dev/null');
        $connection->execute('cp /var/lib/coresmith-redis/6382/dump.rdb /tmp/coresmith-live-move.rdb', sudo: true)->throw();
        $instances->restore($connection, 6383, $rotated, '/tmp/coresmith-live-move.rdb', 256, RedisRole::Mixed);

        expect(liveRedisKeys($connection, 6383, $rotated))->toBe(201);

        liveRedisRestart($connection, 6383, $rotated);

        expect(liveRedisKeys($connection, 6383, $rotated))->toBe(201);

        $instances->apply($connection, 6382, $rotated, 256, RedisRole::Cache);

        expect(liveRedisKeys($connection, 6382, $rotated))->toBe(201)
            ->and(liveRedisRun($connection, 6382, $rotated, 'redis-cli -p 6382 CONFIG GET maxmemory-policy'))->toContain('allkeys-lru');

        liveRedisRestart($connection, 6382, $rotated);

        expect(liveRedisKeys($connection, 6382, $rotated))->toBe(0);
    } finally {
        $instances->drop($connection, 6382);
        $instances->drop($connection, 6383);
        $connection->execute('rm -f /tmp/coresmith-live-move.rdb', sudo: true);
    }
});

test('every kind of key is found, read, deleted and emptied on a real Redis', function () {
    $connection = liveRedisConnection();
    $server = $connection->server();
    $redis = app(RedisInstance::class);
    $keys = app(RedisKeys::class);
    $port = RedisInstance::LAST_PORT;
    $password = DatabaseManager::generatePassword();
    $database = ManagedDatabase::factory()->redis()->for($server)->create(['name' => 'live_keys', 'port' => $port, 'db_password' => $password, 'status' => ManagedDatabase::READY]);
    $odd = "sess:\"it's\" \$(touch /tmp/live-keys) `id`; é\n*[x]\\";
    $bytes = "\x00\x01\xff\xfe raw \"quoted\"";
    $fill = fn(string $script, array $values = []) => $connection->executeWithInput('bash -c ' . escapeshellarg(RedisScripts::RUN) . ' redis ' . $port . ' 1 ' . escapeshellarg('local ask = cjson.decode(ARGV[1]) ' . $script . " return {'ok'}") . ' 12', $password . "\n" . json_encode((object) $values), sudo: true)->throw();
    $raw = "local function raw(h) return (h:gsub('..', function(c) return string.char(tonumber(c, 16)) end)) end ";

    try {
        $redis->create($connection, $port, $password, 64, RedisRole::Mixed);
        $fill($raw . "redis.call('SET', raw(ask.odd), raw(ask.bytes)) redis.call('PEXPIRE', raw(ask.odd), 600000)
            redis.call('SET', 'json', '{\"id\":12345678901234567890,\"a\":[1,2]}') redis.call('SET', 'empty', '') redis.call('SET', 'big', string.rep('é', 100000))
            for n = 0, 249 do redis.call('RPUSH', 'queue', 'job ' .. n) end redis.call('RPUSH', 'queue', string.rep('x', 9000))
            redis.call('HSET', 'small', 'name', 'Ada', 'note', '') for n = 1, 1000 do redis.call('HSET', 'large', 'field ' .. n, 'value ' .. n) end
            redis.call('SADD', 'tags', 'one', 'two', 'three') redis.call('ZADD', 'board', 1.5, 'ada', 20, 'grace')
            for n = 1, 150 do redis.call('XADD', 'events', n .. '-1', 'kind', 'click', 'n', n) end
            for n = 1, 30 do redis.call('RPUSH', 'heavy', string.rep('y', 200000)) end
            for n = 1, 3000 do redis.call('SET', 'cache:' .. n, n) end", ['odd' => bin2hex($odd), 'bytes' => bin2hex($bytes)]);

        expect($keys->sizes($connection, $database))->toBe([1 => 3011]);

        $seen = [];
        $cursor = '0';
        $pages = 0;

        do {
            $page = $keys->find($connection, $database, 1, '', '', $cursor);
            expect(count($page['keys']))->toBeLessThan(400);
            $seen = [...$seen, ...array_column($page['keys'], 'id')];
            $cursor = $page['cursor'];
            $pages++;
        } while ($cursor !== null);

        expect(array_unique($seen))->toHaveCount(3011)->and($seen)->toHaveCount(3011)->and($pages)->toBeGreaterThan(5);

        $one = fn(string $search, string $kind = ''): array => $keys->find($connection, $database, 1, $search, $kind, '0')['keys'];
        $found = $one("it's");
        expect($found)->toHaveCount(1)->and($found[0]['id'])->toBe(bin2hex($odd))->and($found[0]['name'])->toBe($odd)->and($found[0]['kind'])->toBe('string')->and($found[0]['expires'])->toBeGreaterThan(500_000)->toBeLessThanOrEqual(600_000)->and($found[0]['bytes'])->toBeGreaterThan(30)
            ->and(array_column($one('[jb]*'), 'name'))->toBe(['big', 'board', 'json'])
            ->and($keys->find($connection, $database, 1, 'cache:2999', '', '0')['looked'])->toBeGreaterThan(2000)
            ->and(array_column($one('[x]'), 'name'))->toBe([$odd])
            ->and(array_column($one('cache:299?'), 'name'))->toHaveCount(10)
            ->and($one('cache:2999')[0]['expires'])->toBeNull()
            ->and(array_column($one('', 'zset'), 'name'))->toBe(['board'])
            ->and($one('nothing like it'))->toBe([]);

        $read = fn(string $key, string $after = ''): ?array => $keys->read($connection, $database, 1, bin2hex($key), $after);
        expect($read($odd)['items'][0])->toBe(['name' => null, 'text' => '\x00\x01\xff\xfe raw "quoted"', 'length' => 17, 'kept' => 17])
            ->and($read('json')['items'][0]['text'])->toBe('{"id":12345678901234567890,"a":[1,2]}')
            ->and($read('empty')['items'])->toBe([['name' => null, 'text' => '', 'length' => 0, 'kept' => 0]])
            ->and($read('big')['items'][0]['text'])->toBe(str_repeat('é', 32_768))
            ->and($read('big')['items'][0])->toMatchArray(['length' => 200_000, 'kept' => 65_536])
            ->and($read('gone'))->toBeNull();

        $queue = $read('queue');
        expect($queue)->toMatchArray(['kind' => 'list', 'total' => 251, 'after' => '100'])->and($queue['items'][99])->toBe(['name' => '99', 'text' => 'job 99', 'length' => 6, 'kept' => 6])
            ->and($read('queue', '200')['after'])->toBeNull()->and($read('queue', '200')['items'][50])->toMatchArray(['name' => '250', 'length' => 9000, 'kept' => 8192])
            ->and($read('small')['items'])->toBe([['name' => 'name', 'text' => 'Ada', 'length' => 3, 'kept' => 3], ['name' => 'note', 'text' => '', 'length' => 0, 'kept' => 0]])
            ->and($read('board')['items'])->toBe([['name' => '1.5', 'text' => 'ada', 'length' => 3, 'kept' => 3], ['name' => '20', 'text' => 'grace', 'length' => 5, 'kept' => 5]])
            ->and(collect($read('tags')['items'])->pluck('text')->sort()->values()->all())->toBe(['one', 'three', 'two']);

        $heavy = $read('heavy');
        expect(count($heavy['items']))->toBeGreaterThan(2)->toBeLessThan(9)->and($heavy['after'])->toBe((string) count($heavy['items']))->and($heavy['items'][0])->toMatchArray(['length' => 200_000, 'kept' => 8192]);

        $fields = [];
        $after = '';

        do {
            $page = $read('large', $after);
            $fields = [...$fields, ...array_column($page['items'], 'name')];
            $after = $page['after'];
        } while ($after !== null);

        expect(array_unique($fields))->toHaveCount(1000);

        $events = $read('events');
        $later = $read('events', $events['after']);
        expect($events['items'])->toHaveCount(100)->and($events['items'][0])->toMatchArray(['name' => '1-1', 'text' => "kind: click\nn: 1"])->and($later['items'])->toHaveCount(50)->and($later['items'][0]['name'])->toBe('101-1')->and($later['after'])->toBeNull();

        expect($keys->delete($connection, $database, 1, bin2hex($odd)))->toBeTrue()->and($keys->delete($connection, $database, 1, bin2hex($odd)))->toBeFalse()
            ->and(trim($connection->execute('ls /tmp/live-keys 2>/dev/null | wc -l')->output))->toBe('0');

        $keys->empty($connection, $database, 1);
        expect($keys->sizes($connection, $database))->toBe([]);

        $database->db_password = 'wrong';
        expect(fn() => $keys->sizes($connection, $database))->toThrow(RedisRefused::class);
    } finally {
        $redis->drop($connection, $port);
        $connection->disconnect();
    }
});
