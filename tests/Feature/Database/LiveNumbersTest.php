<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Models\DatabaseReading;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\DatabaseNumbers;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_NUMBERS') === false) {
        $this->markTestSkipped('No live server configured. Set CORESMITH_LIVE_NUMBERS as "SSH port|os name|types", for example "2222|debian|postgresql,mysql,redis", plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
});

test('each engine on a real server answers with numbers that move', function () {
    [$port, $os, $types] = explode('|', (string) getenv('CORESMITH_LIVE_NUMBERS'));
    $server = Server::factory()->active()->create(['ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os]);
    $connection = app(SSHConnectionManager::class)->for($server);
    $manager = app(DatabaseManager::class);
    $made = [];

    try {
        foreach (explode(',', $types) as $type) {
            foreach ($type === 'redis' ? ['one'] : ['one', 'two'] as $which) {
                $name = "live_numbers_{$which}_" . Str::lower(Str::random(6));
                $database = ManagedDatabase::factory()->for($server)->create(['type' => DatabaseType::from($type), 'name' => $name, 'db_user' => $name, 'db_password' => DatabaseManager::generatePassword(), 'port' => $type === 'redis' ? 6479 : 5432, 'privilege_level' => 'standard', 'status' => ManagedDatabase::READY, 'is_external' => false]);
                $manager->create($connection, $database, $database->db_password);
                $made[$type][] = $database;
            }
        }

        app(DatabaseNumbers::class)->take($connection);
        $rows = fn(ManagedDatabase $database) => DatabaseReading::query()->where('database_id', $database->id)->orderBy('at')->get();

        foreach ($made as $type => $databases) {
            foreach ($databases as $database) {
                expect($rows($database))->toHaveCount(1, "{$type} gave no reading")->and($rows($database)[0]->bytes)->not->toBeNull("{$type} gave no size");
            }
        }

        foreach ($made as $type => $databases) {
            $name = (string) $databases[0]->name;

            match ($type) {
                'postgresql' => $connection->execute('cd /; for n in 1 2 3 4 5; do sudo -u postgres psql -XAtq -d ' . $name . ' -c "CREATE TABLE IF NOT EXISTS t (v text); INSERT INTO t SELECT repeat(\'x\', 500) FROM generate_series(1, 2000); SELECT count(*) FROM t"; done', sudo: true)->throw(),
                'mysql' => $connection->execute('for n in 1 2 3 4 5; do mysql --protocol=socket -e "CREATE TABLE IF NOT EXISTS ' . $name . '.t (id int auto_increment primary key, v text); INSERT INTO ' . $name . '.t (v) VALUES (REPEAT(\'x\', 60000)), (REPEAT(\'x\', 60000)); SELECT COUNT(*) FROM ' . $name . '.t"; done', sudo: true)->throw(),
                'redis' => $connection->executeWithInput('sh -c ' . escapeshellarg('REDISCLI_AUTH="$(cat)"; export REDISCLI_AUTH; for n in 1 2 3 4 5 6 7 8; do redis-cli -p 6479 SET key$n value > /dev/null; redis-cli -p 6479 GET key$n > /dev/null; done; redis-cli -p 6479 GET missing; redis-cli -p 6479 GET gone'), (string) $databases[0]->db_password, sudo: true)->throw(),
            };
        }

        sleep(2);
        $this->travel(5)->minutes();
        app(DatabaseNumbers::class)->take($connection);
        $this->travel(60)->minutes();
        app(DatabaseNumbers::class)->take($connection);

        foreach ($made as $type => $databases) {
            [$before, $after, $later] = $rows($databases[0])->all();
            $fromMemory = $after->hits * 100 / max(1, $after->hits + $after->misses);
            expect($after->per_second)->toBeGreaterThan(0.0, "{$type} counted nothing")
                ->and($fromMemory)->toBeGreaterThan(0)->toBeLessThanOrEqual(100);

            if ($type === 'redis') {
                expect($after->keys)->toBe(8)->and($after->only(['hits', 'misses']))->toBe(['hits' => 8, 'misses' => 2]);
            } else {
                expect($later->bytes)->toBeGreaterThan($before->bytes, "{$type} did not grow")->and($rows($databases[1])[2]->bytes)->toBeLessThan($later->bytes);
            }
        }
    } finally {
        foreach (array_merge(...array_values($made)) as $database) {
            rescue(fn() => $manager->drop($connection, $database), report: false);
        }

        $connection->disconnect();
    }
});
