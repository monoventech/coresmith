<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Jobs\GoBackInTime;
use App\Models\BackupDestination;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Services\Database\DatabaseManager;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\MysqlHistory;
use App\Services\Database\MysqlDriver;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_MYSQL_HISTORY') === false) {
        $this->markTestSkipped('No live server configured. Set CORESMITH_LIVE_MYSQL_HISTORY as "SSH port|os name|os version|S3 endpoint|bucket|key|secret", plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY. The endpoint has to work from here and from the server.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Http::allowStrayRequests();
    Notification::fake();
});

test('a MySQL or MariaDB database comes back as it was before an accident, on a real server', function () {
    [$port, $os, $version, $endpoint, $bucket, $key, $secret] = explode('|', (string) getenv('CORESMITH_LIVE_MYSQL_HISTORY'));
    $maria = MysqlDriver::isMariaDb($os);
    $team = Team::factory()->create(['slug' => 'live']);
    $server = Server::factory()->for($team)->active()->create(['name' => 'db-01', 'ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os, 'os_version' => $version]);
    BackupDestination::factory()->create(['team_id' => $team->id, 'endpoint' => $endpoint, 'region' => 'us-east-1', 'bucket' => $bucket, 'prefix' => 'live-' . Str::lower(Str::random(6)), 'path_style' => true, 'access_key_id' => $key, 'secret_access_key' => $secret]);
    $name = 'live_history_' . Str::lower(Str::random(6));
    $make = fn(string $made): ManagedDatabase => ManagedDatabase::factory()->for($server)->for($team)->create(['restore' => $made === $name ? null : ['copy_of' => $name, 'back' => true], 'type' => DatabaseType::Mysql, 'name' => $made, 'db_user' => substr($made, 0, 32), 'db_password' => DatabaseManager::generatePassword(), 'port' => 3306, 'privilege_level' => 'full', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $shop = $make($name);
    $back = $make("{$name}_b");
    $connection = app(SSHConnectionManager::class)->for($server);
    $root = fn(string $command): string => trim($connection->execute($command, sudo: true)->throw()->output);
    $sql = fn(string $query, ?string $on = null): string => trim((string) preg_replace('/^mysql: Deprecated.*$/m', '', $connection->executeWithInput('mysql --protocol=socket -N ' . escapeshellarg($on ?? $name), $query, sudo: true)->throw()->output));
    $histories = app(DatabaseHistories::class);
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::STARTING]);
    $until = function (CarbonImmutable $moment) use ($histories, $connection, $history): DatabaseHistoryCopy {
        for ($check = 0; $check < 60; $check++) {
            $histories->keep($connection, $history->refresh());
            $copy = $histories->copyFor($history, $moment);

            if ($copy !== null) {
                return $copy;
            }

            sleep(3);
        }

        throw new RuntimeException("Nothing covers {$moment}: " . ($history->refresh()->error ?? 'no error'));
    };

    try {
        app(DatabaseManager::class)->create($connection, $shop, $shop->db_password);
        $sql("CREATE TABLE orders (id bigint auto_increment PRIMARY KEY, note text, at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP); INSERT INTO orders (note) SELECT REPEAT('x', 200) FROM information_schema.COLUMNS a, information_schema.COLUMNS b LIMIT 20000; CREATE TABLE kept (a int); INSERT INTO kept VALUES (7);");
        $logs = $maria ? '' : $sql('SHOW BINARY LOGS');

        $histories->begin($connection, $history);
        expect($history->refresh()->state)->toBe(DatabaseHistory::ON, (string) $history->error)->and($sql('SELECT @@log_bin'))->toBe('1');

        $sql("INSERT INTO orders (note) VALUES ('before the copy ends')");
        sleep(2);
        $copy = $until(CarbonImmutable::now()->setMicrosecond(0));
        expect($copy->starts_at)->toMatch('/^\d{10}$/')->and($copy->bytes)->toBeGreaterThan(100_000)->and($history->refresh()->error)->toBeNull();

        $other = DatabaseManager::generatePassword();
        $user = substr("{$name}_u", 0, 32);
        $connection->executeWithInput('mysql --protocol=socket', (new MysqlDriver)->createUser($user, $other, true, $os), sudo: true)->throw();
        $sql("GRANT SELECT ON {$name}.* TO '{$user}'@'localhost'; SET TIMESTAMP = 2000000000; INSERT INTO orders (note) VALUES ('from a wrong clock'); SET TIMESTAMP = DEFAULT; CREATE TRIGGER stamp BEFORE INSERT ON orders FOR EACH ROW SET NEW.note = CONCAT(NEW.note, '!');");
        $histories->keep($connection, $history->refresh());
        $sql("INSERT INTO orders (note) VALUES ('just before'); ALTER TABLE kept ADD COLUMN b int DEFAULT 3; CREATE TABLE late (a int); INSERT INTO late VALUES (1);");
        sleep(2);
        $moment = CarbonImmutable::now()->setMicrosecond(0);
        sleep(2);
        $sql("DELETE FROM orders; INSERT INTO orders (note) VALUES ('after'); DROP TABLE late; DROP TABLE kept;");

        $found = $until($moment);
        app()->call([new GoBackInTime($back, $found->id, $moment->format('YmdHis'), ''), 'handle']);
        $restore = $back->fresh()->restore;

        expect($restore['state'])->toBe('done', (string) ($restore['error'] ?? ''))
            ->and($sql("SELECT CONCAT_WS(' ', COUNT(*), SUM(note = 'just before!'), SUM(note = 'from a wrong clock'), SUM(note LIKE 'after%')) FROM orders", "{$name}_b"))->toBe('20003 1 1 0')
            ->and($sql('SELECT CONCAT_WS(\' \', a, b, (SELECT a FROM late)) FROM kept', "{$name}_b"))->toBe('7 3 1')
            ->and($sql("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '{$name}_b'"))->toBe('1')
            ->and($sql('SELECT COUNT(*) FROM orders'))->toBe('1')
            ->and($root('ls -d /var/lib/mysql-files/coresmith* /var/coresmith/history-mysql/back-* 2>/dev/null | wc -l'))->toBe('0');

        if ($maria) {
            expect($sql('SELECT @@log_bin_basename'))->toEndWith('/' . MysqlDriver::LOG)
                ->and($root('grep -c ' . escapeshellarg($other) . ' /var/lib/mysql/' . MysqlDriver::LOG . '.0* || true'))->not->toMatch('/[1-9]\d*$/m')
                ->and((int) $sql('SELECT @@log_bin_trust_function_creators'))->toBe(1);
        } else {
            expect(substr_count($sql('SHOW BINARY LOGS'), "\n") - substr_count($logs, "\n"))->toBeLessThanOrEqual(2);
        }

        sleep(5);
        $quiet = CarbonImmutable::now()->setMicrosecond(0);
        $idle = $make("{$name}_q");
        app()->call([new GoBackInTime($idle, $until($quiet)->id, $quiet->format('YmdHis'), ''), 'handle']);
        expect($idle->fresh()->restore['state'])->toBe('done', (string) ($idle->fresh()->restore['error'] ?? ''))
            ->and($sql('SELECT CONCAT_WS(\' \', COUNT(*), MAX(note)) FROM orders', "{$name}_q"))->toBe('1 after!');

        $line = $history->refresh()->line;
        $sql('CREATE TABLE sessions (a int) ENGINE=MEMORY; INSERT INTO sessions VALUES (1);');
        $sql($maria || str_starts_with($sql('SELECT VERSION()'), '8.0') ? 'RESET MASTER' : 'RESET BINARY LOGS AND GTIDS');
        $histories->keep($connection, $history);
        expect($history->refresh()->line)->not->toBe($line)->and($histories->copyFor($history, $quiet))->not->toBeNull();

        for ($check = 0; $check < 20 && $history->refresh()->error === null; $check++) {
            sleep(3);
            $histories->keep($connection, $history);
        }

        expect($history->error)->toContain("{$name}.sessions uses MEMORY");
        $sql('DROP TABLE sessions');
        $history->copies()->where('state', DatabaseHistoryCopy::FAILED)->delete();

        for ($check = 0; $check < 20 && $history->copies()->usable()->where('line', $history->line)->doesntExist(); $check++) {
            $histories->keep($connection, $history->refresh());
            sleep(3);
        }

        expect($history->copies()->usable()->where('line', $history->line)->count())->toBe(1)->and($history->refresh()->error)->toBeNull();
    } finally {
        rescue(fn() => app(MysqlHistory::class)->turnOff($connection), report: false);
        rescue(fn() => $histories->end($history->refresh()), report: false);
        isset($user) && rescue(fn() => $connection->execute('mysql --protocol=socket -e ' . escapeshellarg("DROP USER IF EXISTS '{$user}'@'localhost'"), sudo: true), report: false);

        foreach (array_filter([$shop, $back, $idle ?? null]) as $database) {
            rescue(fn() => app(DatabaseManager::class)->drop($connection, $database->fresh()), report: false);
        }

        $connection->disconnect();
    }

    $left = app(SSHConnectionManager::class)->for($server)->execute('ls -d /var/coresmith/history-mysql /var/lib/mysql-files/coresmith* /etc/mysql/mariadb.conf.d/coresmith-history.cnf /etc/my.cnf.d/coresmith-history.cnf 2>/dev/null | wc -l', sudo: true)->output;
    expect(trim($left))->toBe('0');
});
