<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\PoolMode;
use App\Exceptions\PoolRefused;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\Pool\PoolServer;
use App\Services\Database\PostgresDriver;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Str;

beforeEach(function () {
    $key = (string) getenv('CORESMITH_LIVE_DB_SSH_KEY');

    if (!is_readable($key)) {
        $this->markTestSkipped('No live database server configured. Set CORESMITH_LIVE_DB_SSH_HOST, CORESMITH_LIVE_DB_SSH_USER, CORESMITH_LIVE_DB_SSH_KEY and CORESMITH_LIVE_DB_SSH_PORT for a server running PostgreSQL where that user has sudo.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
});

test('a real pool lets the right people in, follows a new password and leaves nothing behind', function () {
    $server = Server::factory()->create(['ip_address' => getenv('CORESMITH_LIVE_DB_SSH_HOST'), 'ssh_port' => (int) getenv('CORESMITH_LIVE_DB_SSH_PORT'), 'ssh_user' => getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => getenv('CORESMITH_LIVE_OS') ?: 'ubuntu']);
    $connection = app(SSHConnectionManager::class)->for($server);
    $databases = app(DatabaseManager::class);
    $pools = app(PoolServer::class);
    $make = fn(string $name): ManagedDatabase => ManagedDatabase::factory()->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => $name, 'db_user' => $name, 'privilege_level' => 'standard', 'port' => 5432, 'status' => ManagedDatabase::READY, 'is_external' => false, 'db_password' => "p'w \"x\\" . Str::random(12)]);
    [$shop, $other] = [$make('live_pool_' . Str::lower(Str::random(8))), $make('live_pool_' . Str::lower(Str::random(8)))];
    $ask = fn(ManagedDatabase $database, string $password, string $sql = 'SELECT current_user', ?string $base = null): string => trim($connection->execute('PGPASSWORD=' . escapeshellarg($password) . ' psql -XAt -h 127.0.0.1 -p ' . DatabasePool::PORT . ' -U ' . escapeshellarg((string) $database->db_user) . ' -d ' . escapeshellarg($base ?? (string) $database->name) . ' -c ' . escapeshellarg($sql) . ' 2>&1')->output);

    try {
        $databases->create($connection, $shop, (string) $shop->db_password);
        $databases->create($connection, $other, (string) $other->db_password);
        $pool = DatabasePool::factory()->for($shop, 'database')->create(['mode' => PoolMode::Session, 'size' => 5]);

        $connection->execute("cd /; sudo -u postgres psql -Xq -c \"CREATE ROLE coresmith_pooler LOGIN PASSWORD 'mine'\"", sudo: true)->throw();
        expect(fn() => $pools->keep($connection, [$pool]))->toThrow(PoolRefused::class, 'someone else has a role called coresmith_pooler');
        $connection->execute("cd /; sudo -u postgres psql -Xq -c 'DROP ROLE coresmith_pooler'", sudo: true)->throw();

        $pools->keep($connection, [$pool]);
        $encrypted = trim($connection->execute("cd /; sudo -u postgres psql -XAtc 'SHOW ssl'", sudo: true)->output) === 'on';
        expect(trim($connection->execute('PGSSLMODE=require PGPASSWORD=' . escapeshellarg((string) $shop->db_password) . " psql -XAt -h 127.0.0.1 -p 6432 -U {$shop->db_user} -d {$shop->name} -c 'SELECT 1' 2>&1")->output) === '1')->toBe($encrypted);

        expect($pools->letsIn($connection, $shop))->toBeTrue()->and($pools->letsIn($connection, $other))->toBeFalse()
            ->and($ask($shop, (string) $shop->db_password))->toBe($shop->db_user)
            ->and($ask($shop, 'wrong'))->toContain('authentication failed')
            ->and($ask($shop, (string) $shop->db_password, base: 'postgres'))->toContain('FATAL')
            ->and($ask($other, (string) $other->db_password))->toContain('FATAL')
            ->and($ask($other, (string) $other->db_password, base: (string) $shop->name))->toContain('FATAL')
            ->and($pools->numbers($connection))->toHaveKey($shop->name);

        $connection->execute(app(PostgresDriver::class)->command(app(PostgresDriver::class)->changePassword((string) $shop->db_user, 'a new one')), sudo: true)->throw();
        expect($ask($shop, 'a new one'))->toBe($shop->db_user)->and($ask($shop, (string) $shop->db_password))->toContain('authentication failed');

        $pool->forceFill(['mode' => PoolMode::Transaction])->save();
        $pools->keep($connection, [$pool, DatabasePool::factory()->for($other, 'database')->create(['size' => 3])]);
        expect($ask($other, (string) $other->db_password))->toBe($other->db_user);

        $many = $connection->execute('export PGPASSWORD=' . escapeshellarg('a new one') . '; for n in $(seq 150); do psql -XAt -h 127.0.0.1 -p ' . DatabasePool::PORT . " -U {$shop->db_user} -d {$shop->name} -c 'SELECT pg_sleep(0.02), 1' & done | grep -c 1")->output;
        expect(trim($many))->toBe('150');

        $databases->drop($connection, $other);
        $pools->keep($connection, [$pool], upkeep: true);
        expect($ask($shop, 'a new one'))->toBe($shop->db_user)->and($pools->runs($connection))->toBeTrue();

        $waited = $connection->execute('cd /; export PGPASSWORD=' . escapeshellarg('a new one') . '; units=$(systemctl list-units --type=service --state=running --plain --no-legend "postgresql*" | awk \'{ print $1 }\'); (sleep 0.3; systemctl restart $units) & for n in $(seq 30); do psql -XAt -h 127.0.0.1 -p ' . DatabasePool::PORT . " -U {$shop->db_user} -d {$shop->name} -c 'SELECT 1'; sleep 0.1; done 2> /dev/null | grep -c 1; wait", sudo: true)->output;
        expect((int) trim($waited))->toBeGreaterThanOrEqual(27)->and($ask($shop, 'a new one'))->toBe($shop->db_user);

        $process = fn(): string => trim($connection->execute('systemctl show -p MainPID --value coresmith-pooler')->output);
        $before = $process();
        $connection->execute('kill -9 ' . escapeshellarg($before) . '; for try in 1 2 3 4 5 6 7 8 9 10; do pg_isready -q -h 127.0.0.1 -p ' . DatabasePool::PORT . ' && break; sleep 1; done', sudo: true);
        expect($process())->not->toBe($before)->and($ask($shop, 'a new one'))->toBe($shop->db_user);

        $before = $process();
        $connection->execute('export PGPASSWORD=' . escapeshellarg('a new one') . '; (setsid psql -XAt -h 127.0.0.1 -p ' . DatabasePool::PORT . " -U {$shop->db_user} -d {$shop->name} -c 'SELECT pg_sleep(120)' > /dev/null 2>&1 < /dev/null &); sleep 1");
        $connection->execute('cd / && program=$(command -v pgbouncer) && cp -p "$program" "$program.new" && mv -f "$program.new" "$program"', sudo: true)->throw();
        $at = microtime(true);
        expect($pools->runs($connection))->toBeTrue()->and($process())->not->toBe($before)->and($ask($shop, 'a new one'))->toBe($shop->db_user)
            ->and(microtime(true) - $at)->toBeLessThan(5.0);

        $connection->execute('systemctl stop coresmith-pooler', sudo: true)->throw();
        expect($pools->runs($connection))->toBeFalse();
        $pools->keep($connection, [$pool], upkeep: true);
        expect($pools->runs($connection))->toBeTrue()->and($ask($shop, 'a new one'))->toBe($shop->db_user);

        $pools->remove($connection);
        expect(trim($connection->execute("cd /; ls -d /etc/coresmith-pooler /etc/systemd/system/coresmith-pooler.service 2>/dev/null; systemctl is-active coresmith-pooler; sudo -u postgres psql -XAtc \"SELECT count(*) FROM pg_roles WHERE rolname = 'coresmith_pooler'\"", sudo: true)->output))->toBe("inactive\n0");
    } finally {
        rescue(fn() => $pools->remove($connection), report: false);
        rescue(fn() => $databases->drop($connection, $shop), report: false);
        rescue(fn() => $databases->drop($connection, $other), report: false);
        $connection->disconnect();
    }
});
