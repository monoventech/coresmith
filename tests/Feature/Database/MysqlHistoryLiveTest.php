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
        $connection->executeWithInput('mysql --protocol=socket', (new MysqlDriver)->createUser($user, $other, true, (new MysqlDriver)->logsPasswords($connection)), sudo: true)->throw();
        $sql("CREATE DATABASE {$name}_m; GRANT ALL ON {$name}_m.* TO '{$user}'@'localhost'; SET TIMESTAMP = 2000000000; INSERT INTO orders (note) VALUES ('from a wrong clock'); SET TIMESTAMP = DEFAULT; CREATE TRIGGER stamp BEFORE INSERT ON orders FOR EACH ROW SET NEW.note = CONCAT(NEW.note, '!');");
        $hidden = "CREATE TABLE notes (a int) --\x01 /*!*/; UPDATE {$name}.kept SET a = 666 /*!*/; SELECT 1 -- @@@";
        $secret = trim($connection->execute('mktemp', sudo: true)->output);
        $connection->uploadContent((new MysqlDriver)->credentials($user, $other), $secret);
        $connection->executeWithInput('mysql --defaults-file=' . escapeshellarg($secret) . ' --binary-mode --delimiter=@@@ ' . escapeshellarg("{$name}_m"), $hidden, sudo: true)->throw();
        $connection->execute('rm -f ' . escapeshellarg($secret), sudo: true);
        expect($sql('SHOW TABLES', "{$name}_m"))->toBe('notes')->and($sql('SELECT a FROM kept'))->toBe('7');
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

        $elsewhere = getenv('CORESMITH_LIVE_MYSQL_HISTORY_ON');

        if ($elsewhere !== false) {
            [$port, $os, $version] = explode('|', $elsewhere);
            $second = Server::factory()->for($team)->active()->create([...$server->only(['ip_address', 'ssh_user', 'ssh_private_key']), 'host_key_fingerprint' => null, 'name' => 'db-02', 'ssh_port' => (int) $port, 'os_name' => $os, 'os_version' => $version]);
            $there = app(SSHConnectionManager::class)->for($second);
            expect($there->execute('command -v mariadb-backup || echo none')->output)->toContain('none');
            $far = $make("{$name}_f");
            $far->forceFill(['server_id' => $second->id, 'restore' => ['copy_of' => $name, 'back' => true]])->save();
            app()->call([new GoBackInTime($far->fresh(), $found->id, $moment->format('YmdHis'), ''), 'handle']);

            expect($far->fresh()->restore['state'])->toBe('done', (string) ($far->fresh()->restore['error'] ?? ''))
                ->and(trim($there->executeWithInput('mysql --protocol=socket -N ' . escapeshellarg("{$name}_f"), "SELECT CONCAT_WS(' ', COUNT(*), SUM(note = 'just before!')) FROM orders", sudo: true)->throw()->output))->toBe('20003 1')
                ->and(trim($there->execute('ls -d /var/lib/mysql-files/coresmith* /var/coresmith/history-mysql/back-* 2>/dev/null | wc -l', sudo: true)->output))->toBe('0');
        }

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
        isset($user) && rescue(fn() => $connection->execute('mysql --protocol=socket -e ' . escapeshellarg("DROP USER IF EXISTS '{$user}'@'localhost'; DROP DATABASE IF EXISTS {$name}_m"), sudo: true), report: false);

        foreach (array_filter([$shop, $back, $idle ?? null]) as $database) {
            rescue(fn() => app(DatabaseManager::class)->drop($connection, $database->fresh()), report: false);
        }

        $connection->disconnect();
    }

    $after = app(SSHConnectionManager::class)->for($server);
    $says = fn(string $command): string => trim($after->execute('bash -c ' . escapeshellarg("cd /; {$command}"), sudo: true, timeout: 120)->output);
    expect($says('ls -d /var/coresmith/history-mysql /var/lib/mysql-files/coresmith* 2>/dev/null | wc -l'))->toBe('0');

    if ($maria) {
        $query = fn(string $query): string => $says('mysql --protocol=socket -NBe ' . escapeshellarg($query) . ' 2>/dev/null');
        $crash = 'mysql --protocol=socket -e "CREATE DATABASE IF NOT EXISTS live_crash; CREATE TABLE IF NOT EXISTS live_crash.t (id int auto_increment primary key, v varchar(50))" 2>/dev/null; for n in 1 2 3 4 5 6; do (for i in $(seq 400); do echo "INSERT INTO t (v) VALUES (1);"; done | mysql --protocol=socket live_crash > /dev/null 2>&1 &); done; sleep 0.5; kill -9 $(pidof mariadbd); sleep 8; systemctl is-active mariadb';
        expect($query('SELECT @@log_bin'))->toBe('1')->and($says($crash))->toBe('active')->and($query('SELECT @@log_bin'))->toBe('1');
        $says('systemctl restart mariadb');
        expect($query('SELECT @@log_bin'))->toBe('0')->and($says('ls /var/lib/mysql/coresmith-log* /etc/mysql/mariadb.conf.d/coresmith-history.cnf /etc/my.cnf.d/coresmith-history.cnf /etc/systemd/system/mariadb.service.d/coresmith-history.conf 2>/dev/null | wc -l'))->toBe('0');
        $query('DROP DATABASE live_crash');

        $again = DatabaseHistory::query()->updateOrCreate(['server_id' => $server->id, 'type' => DatabaseType::Mysql], ['state' => DatabaseHistory::STARTING, 'error' => null]);
        $histories->begin($after, $again);
        expect($again->refresh()->state)->toBe(DatabaseHistory::ON, (string) $again->error)->and($query('SELECT @@log_bin'))->toBe('1');
        app(MysqlHistory::class)->turnOff($after);
        app(MysqlHistory::class)->turnOn($after);
        $says('systemctl restart mariadb');
        expect($query('SELECT @@log_bin'))->toBe('1');
        app(MysqlHistory::class)->turnOff($after);
        $says('systemctl restart mariadb');
        expect($query('SELECT @@log_bin'))->toBe('0');
    }
});
