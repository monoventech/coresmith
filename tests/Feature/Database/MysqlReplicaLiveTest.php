<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Jobs\BackupDatabase;
use App\Jobs\ChangeEngineVersion;
use App\Jobs\CreateDatabase;
use App\Jobs\EndReplica;
use App\Jobs\FinishHistory;
use App\Jobs\GoBackInTime;
use App\Jobs\KeepReplica;
use App\Jobs\StartReplica;
use App\Jobs\SwitchToReplica;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\Team;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\EngineWatch;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\MysqlDriver;
use App\Services\Database\MysqlVersions;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_MYSQL_REPLICA') === false) {
        $this->markTestSkipped('No pair of live servers configured. Set CORESMITH_LIVE_MYSQL_REPLICA as "SSH port|address the other reaches|SSH port|address the other reaches|os name|os version", plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY. CORESMITH_LIVE_REPLICA_CUT is the command that cuts the second one off, and CORESMITH_LIVE_REPLICA_BACK the one that brings it back and prints its SSH port.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Notification::fake();
    Queue::fake([BackupDatabase::class, KeepReplica::class, StartReplica::class, FinishHistory::class]);
});

/**
 * @return array{one: Server, two: Server, shop: ManagedDatabase, name: string, replica: DatabaseReplica, say: Closure, root: Closure, sql: Closure, admin: Closure, time: Closure, keep: Closure}
 */
function mysqlReplicaPair(): array
{
    [$firstPort, $firstAddress, $secondPort, $secondAddress, $os, $version] = explode('|', (string) getenv('CORESMITH_LIVE_MYSQL_REPLICA'));
    $team = Team::factory()->create(['slug' => 'live-' . Str::lower(Str::random(5))]);
    $make = fn(string $name, string $port, string $address): Server => Server::factory()->for($team)->active()->create(['name' => $name, 'ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os, 'os_version' => $version, 'public_addresses' => ['ipv4' => $address, 'ipv4_open' => true, 'ipv6' => [], 'read_at' => now()->toIso8601String()], 'meta' => ['memory_mb' => 2048]]);
    [$one, $two] = [$make('db-01', $firstPort, $firstAddress), $make('db-02', $secondPort, $secondAddress)];
    $say = fn(string $line) => fwrite(STDERR, "  {$line}\n");
    $root = fn(Server $server, string $command): string => trim(app(SSHConnectionManager::class)->fresh($server->fresh())->execute('bash -c ' . escapeshellarg("cd /; {$command}"), sudo: true, timeout: 300)->output);
    $root($one, 'command -v mysql || true') === '' || $one->forceFill(['meta' => [...$one->meta, 'installed_databases' => ['mysql']]])->save();

    $name = 'live_replica_' . Str::lower(Str::random(5));
    $shop = ManagedDatabase::factory()->for($one)->for($team)->create(['type' => DatabaseType::Mysql, 'name' => $name, 'db_user' => $name, 'db_password' => Str::random(24), 'port' => 3306, 'privilege_level' => 'standard', 'status' => ManagedDatabase::CREATING, 'is_external' => false]);
    $admin = fn(Server $server, string $query): string => $root($server, 'mysql --protocol=socket -NB -e ' . escapeshellarg($query) . ' 2>&1 | grep -v "Deprecated program name" | tail -3');
    $sql = fn(Server $server, string $query): string => $root($server, 'mysql --protocol=socket -NB -D ' . escapeshellarg($name) . ' -e ' . escapeshellarg($query) . ' 2>&1 | grep -v "Deprecated program name" | tail -3');
    $time = function (string $what, Closure $act) use ($say): mixed {
        $began = microtime(true);
        $result = $act();
        $say(sprintf('%s in %.1f s', $what, microtime(true) - $began));

        return $result;
    };
    $keep = function (DatabaseReplica $replica) use ($say): string {
        for ($round = 0; $round < 180; $round++) {
            app()->call([new KeepReplica($replica), 'handle']);

            if ($replica->refresh()->state === DatabaseReplica::STARTING) {
                app()->call([Queue::pushed(StartReplica::class)->last(), 'handle']);
            }

            if (!in_array($replica->refresh()->state, [DatabaseReplica::COPYING, DatabaseReplica::STARTING], true)) {
                break;
            }

            sleep(1);
        }

        $say("state {$replica->state}" . ($replica->error === null ? '' : ", {$replica->error}") . ", behind {$replica->behind}");

        return $replica->state;
    };

    $time('created', fn() => app()->call([new CreateDatabase($shop), 'handle']));
    $sql($one, 'CREATE TABLE kept (id BIGINT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(300)) ENGINE=InnoDB; INSERT INTO kept (note) VALUES (REPEAT(MD5(1), 8)); ' . str_repeat('INSERT INTO kept (note) SELECT REPEAT(MD5(RAND()), 8) FROM kept; ', 18));
    $sql($one, 'CREATE EVENT ticks ON SCHEDULE EVERY 1 DAY DO INSERT INTO kept (note) VALUES (\'tick\')');
    $folder = ['debian' => '/etc/mysql/mariadb.conf.d', 'ubuntu' => '/etc/mysql/mysql.conf.d'][$os] ?? '/etc/my.cnf.d';
    $root($one, "printf '[mysqld]\\nsql_mode = NO_ENGINE_SUBSTITUTION\\nmax_allowed_packet = 48M\\ndefault_time_zone = \"+03:00\"\\n' > {$folder}/zy-own.cnf; systemctl restart " . MysqlDriver::unit($os));
    $say('runs ' . $admin($one, 'SELECT VERSION()') . ', ' . $sql($one, 'SELECT COUNT(*) FROM kept') . ' rows');
    $replica = DatabaseReplica::factory()->create(['type' => DatabaseType::Mysql, 'server_id' => $one->id, 'replica_server_id' => $two->id, 'state' => DatabaseReplica::STARTING, 'password' => null, 'major' => null, 'copied_at' => null, 'current_until' => null]);

    return compact('one', 'two', 'shop', 'name', 'replica', 'say', 'root', 'sql', 'admin', 'time', 'keep');
}

test('a replica is made, taken over to and taken back, and a server that dies loses nothing that was replicated', function () {
    ['one' => $one, 'two' => $two, 'shop' => $shop, 'name' => $name, 'replica' => $replica, 'say' => $say, 'root' => $root, 'sql' => $sql, 'admin' => $admin, 'time' => $time, 'keep' => $keep] = mysqlReplicaPair();
    $password = (string) $shop->fresh()->db_password;
    $writes = fn(Server $server) => $root($server, "rm -f /tmp/stop-writing /tmp/wrote-*; cat > /tmp/writer.sh <<'W'\nout=\$1; i=0\nwhile [ ! -e /tmp/stop-writing ]; do i=\$((i+1)); MYSQL_PWD=\$2 mysql --connect-timeout=2 --protocol=tcp -h 127.0.0.1 -u {$name} -NB -D {$name} -e \"INSERT INTO kept (note) VALUES ('\$out-\$i')\" 2>/dev/null && echo \"\$out-\$i\" >> /tmp/wrote-\$out; done\nW\nfor k in 1 2 3 4; do systemd-run --quiet --collect bash /tmp/writer.sh \$k " . escapeshellarg($password) . '; done');
    $written = fn(Server $server): int => (int) $root($server, 'touch /tmp/stop-writing; sleep 1; cat /tmp/wrote-* | wc -l');
    $rows = fn(Server $server): int => (int) $sql($server, "SELECT COUNT(*) FROM kept WHERE note REGEXP '^[1-4]-'");
    $events = fn(Server $server): string => $admin($server, "SELECT CONCAT(STATUS, ' ', IF(@@global.event_scheduler IN ('ON', '1'), 'on', 'off')) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = '{$name}'");
    $settings = fn(Server $server): string => $admin($server, 'SELECT @@global.sql_mode, @@global.max_allowed_packet, @@global.time_zone');
    $total = (int) $sql($one, 'SELECT COUNT(*) FROM kept');
    $bucket = str_contains((string) getenv('CORESMITH_LIVE_REPLICA_HISTORY'), '|') ? explode('|', (string) getenv('CORESMITH_LIVE_REPLICA_HISTORY')) : null;
    $histories = app(DatabaseHistories::class);

    try {
        if ($bucket !== null) {
            Http::allowStrayRequests();
            [$endpoint, $bucketName, $key, $secret] = $bucket;
            BackupDestination::factory()->for($one->team)->create(['endpoint' => $endpoint, 'region' => 'us-east-1', 'bucket' => $bucketName, 'prefix' => 'live-' . Str::lower(Str::random(6)), 'path_style' => true, 'access_key_id' => $key, 'secret_access_key' => $secret]);
            $kept = DatabaseHistory::query()->create(['server_id' => $one->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::STARTING]);
            $time('history turned on', fn() => $histories->begin(app(SSHConnectionManager::class)->for($one), $kept));
            $time('first copy kept', function () use ($histories, $kept, $one): void {
                for ($check = 0; $check < 90 && $kept->refresh()->copies()->usable()->doesntExist(); $check++) {
                    sleep(5);
                    $histories->keep(app(SSHConnectionManager::class)->for($one->fresh()), $kept->refresh());
                }
            });
            expect($kept->copies()->usable()->exists())->toBeTrue((string) $kept->error);
        }

        $began = $events($one);
        $time('started', fn() => app()->call([new StartReplica($replica), 'handle']));
        expect($replica->refresh()->error)->toBeNull()->and($replica->state)->toBe(DatabaseReplica::COPYING);
        expect($time('copied', fn(): string => $keep($replica)))->toBe(DatabaseReplica::FOLLOWING)
            ->and((int) $sql($two, 'SELECT COUNT(*) FROM kept'))->toBe($total)
            ->and($root($two, 'MYSQL_PWD=' . escapeshellarg($password) . " mysql --protocol=tcp -h 127.0.0.1 -u {$name} -D {$name} -e \"INSERT INTO kept (note) VALUES ('no')\" 2>&1"))->toContain('read-only')
            ->and($events($two))->toEndWith('off')
            ->and($settings($two))->toBe($settings($one))->toContain('NO_ENGINE_SUBSTITUTION', '50331648', '+03:00');

        $restarted = function (Server $server) use ($root): string {
            $boot = $root($server, 'cat /proc/sys/kernel/random/boot_id');
            rescue(fn(): string => $root($server, 'systemctl reboot'), report: false);

            for ($try = 0; $try < 120; $try++) {
                $said = rescue(fn(): string => $root($server, "[ \"\$(cat /proc/sys/kernel/random/boot_id)\" != {$boot} ] && mysql --protocol=socket -NB -e \"SELECT IF(@@global.read_only IN ('0', 'OFF'), 'live', 'replica')\" 2>/dev/null"), '', false);

                if ($said !== '') {
                    return $said;
                }

                sleep(1);
            }

            return 'it stayed off';
        };
        expect($time('the second server restarted', fn(): string => $restarted($two)))->toBe('replica')
            ->and($time('the first server restarted', fn(): string => $restarted($one)))->toBe('live')
            ->and($time('following again', function () use ($keep, $replica): string {
                for ($try = 0; $try < 60; $try++) {
                    $state = $keep($replica);

                    if ($replica->trouble_since === null) {
                        return $state;
                    }

                    sleep(1);
                }

                return 'not following';
            }))->toBe(DatabaseReplica::FOLLOWING);

        $writes($one);
        sleep(3);
        $replica->forceFill(['state' => DatabaseReplica::SWITCHING])->save();
        $time('switched', fn() => app()->call([new SwitchToReplica($replica, false), 'handle']));
        $count = $written($one);
        $replica->refresh();
        $say("switch said: {$replica->switch['error']}; {$count} writes confirmed, {$rows($two)} there");
        $say('the old one follows with: ' . $root($one, "mysql --protocol=socket -e 'SHOW REPLICA STATUS\\G' 2>/dev/null | grep -E 'Running:|Last_(IO|SQL)_Errn|Last_IO_Error:|Using_Gtid|Gtid_IO_Pos|_Log_File:|_Log_Pos:' | tr -s ' ' | tr '\\n' ';'; mysql --protocol=socket -NB -e 'SELECT @@gtid_current_pos, @@gtid_slave_pos, @@gtid_binlog_pos' 2>/dev/null") . ' | the new one writes: ' . $root($two, "mysql --protocol=socket -NB -e 'SELECT @@server_id, @@log_slave_updates, @@gtid_binlog_pos' 2>/dev/null"));
        expect($replica->switch['error'])->toBeNull()
            ->and($replica->server_id)->toBe($two->id)
            ->and($shop->fresh()->server_id)->toBe($two->id)
            ->and($count)->toBeGreaterThan(20)
            ->and($rows($two))->toBeGreaterThanOrEqual($count)
            ->and($keep($replica))->toBe(DatabaseReplica::FOLLOWING)
            ->and($events($two))->toBe($began);

        $sql($two, "INSERT INTO kept (note) VALUES ('after the switch')");
        sleep(2);
        expect($sql($one, 'SELECT note FROM kept ORDER BY id DESC LIMIT 1'))->toBe('after the switch');

        if ($bucket !== null) {
            $finish = Queue::pushed(FinishHistory::class)->last();
            $finish === null || $time('the old server sent its last changes', fn() => app()->call([$finish, 'handle']));
            $kept = DatabaseHistory::of($two, DatabaseType::Mysql);
            $sql($two, "INSERT INTO kept (note) VALUES ('after the switch, kept')");
            sleep(2);
            $moment = CarbonImmutable::now()->setMicrosecond(0);
            sleep(2);
            $sql($two, "INSERT INTO kept (note) VALUES ('too late')");
            $time('history carried across the switch', function () use ($histories, $kept, $two, $moment): void {
                for ($check = 0; $check < 60 && $histories->copyFor($kept->refresh(), $moment) === null; $check++) {
                    sleep(5);
                    $histories->keep(app(SSHConnectionManager::class)->for($two->fresh()), $kept->refresh());
                }
            });
            $found = $histories->copyFor($kept->refresh(), $moment);
            $say('history after the switch: ' . json_encode($kept->successors) . ', the copy from ' . ($found?->line ?? 'none'));
            expect($found)->not->toBeNull()->and($found->line)->not->toBe($kept->line);

            $back = ManagedDatabase::factory()->for($two)->for($two->team)->create(['restore' => ['copy_of' => $name, 'back' => true], 'type' => DatabaseType::Mysql, 'name' => "{$name}_back", 'db_user' => "{$name}_back", 'db_password' => DatabaseManager::generatePassword(), 'port' => 3306, 'privilege_level' => 'standard', 'status' => ManagedDatabase::READY, 'is_external' => false]);
            $time('rebuilt from before the switch to after it', fn() => app()->call([new GoBackInTime($back, $found->id, $moment->format('YmdHis'), ''), 'handle']));
            $rebuilt = $root($two, 'mysql --protocol=socket -NB -D ' . escapeshellarg("{$name}_back") . " -e \"SELECT CONCAT(SUM(note = 'after the switch, kept'), ' ', SUM(note = 'too late'), ' ', SUM(note REGEXP '^[1-4]-')) FROM kept\" 2>&1 | tail -1");
            $say("rebuilt: {$rebuilt}");
            expect($back->fresh()->restore['state'])->toBe('done', (string) ($back->fresh()->restore['error'] ?? ''))
                ->and(implode(' ', array_slice(explode(' ', $rebuilt), 0, 2)))->toBe('1 0')
                ->and(explode(' ', $rebuilt)[2] ?? null)->toBe((string) $rows($two));
        }

        if (getenv('CORESMITH_LIVE_REPLICA_CUT') !== false) {
            $writes($two);
            sleep(3);
            $cutting = now();
            shell_exec(getenv('CORESMITH_LIVE_REPLICA_CUT') . ' 2>&1');
            $cut = now();
            sleep(10);
            $replica->forceFill(['state' => DatabaseReplica::SWITCHING])->save();
            $time('taken over', fn() => app()->call([new SwitchToReplica($replica, true), 'handle']));
            $replica->refresh();
            $say("cut off between {$cutting} and {$cut}, has every change up to {$replica->current_until}, state {$replica->state}");
            expect($replica->switch['error'])->toBeNull()->and($shop->fresh()->server_id)->toBe($one->id)->and($replica->state)->toBe(DatabaseReplica::RETURNING)
                ->and($replica->current_until->getTimestamp())->toBeBetween($cutting->getTimestamp() - 20, $cut->getTimestamp() + 2);
            $sql($one, "INSERT INTO kept (note) VALUES ('after the loss')");

            $two->forceFill(['ssh_port' => (int) trim((string) shell_exec((string) getenv('CORESMITH_LIVE_REPLICA_BACK')))])->save();
            $up = 'mysql --protocol=socket -NB -e "SELECT 1" >/dev/null 2>&1';
            $said = '';

            for ($try = 0; $try < 60 && $said === ''; $try++) {
                $said = rescue(fn(): string => $root($two, "systemctl is-system-running --wait >/dev/null 2>&1; for i in \$(seq 30); do [ \"\$(wg show coresmith-link latest-handshakes | cut -f 2)\" = 0 ] || break; sleep 1; done; [ \"\$i\" -lt 30 ] && echo linked; for i in \$(seq 10); do sleep 2; {$up} || break; done; {$up} && echo up || echo off"), '', false);
                $said === '' && sleep(1);
            }

            $say("the old one, back: {$said}");
            expect($said)->toContain('linked')->toContain('off');

            $unit = $root($two, 'basename "$(dirname "$(ls /etc/systemd/system/*.service.d/coresmith-replica-mysql.conf | head -n 1)")" .d');
            $root($one, 'wg set coresmith-link private-key /dev/null');
            $alone = $time('started without the link', fn(): string => $root($two, "systemctl reset-failed {$unit}; systemctl start {$unit}; {$up} && echo up || echo off"));
            $root($one, 'wg set coresmith-link private-key /etc/wireguard/coresmith-link.key');
            $linked = $time('stopped once the link was back', fn(): string => $root($two, "for i in \$(seq 60); do {$up} || break; sleep 1; done; {$up} && echo up || echo off"));
            expect($alone)->toContain('up')->and($linked)->toContain('off');

            expect($time('copied again', fn(): string => $keep($replica)))->toBe(DatabaseReplica::FOLLOWING)
                ->and($sql($two, 'SELECT note FROM kept ORDER BY id DESC LIMIT 1'))->toBe('after the loss')
                ->and($root($two, 'ls -d /var/lib/mysql.coresmith-* 2>/dev/null | wc -l'))->toBe('1');
        }
    } finally {
        $left = DatabaseReplica::query()->first();
        $left?->forceFill(['state' => DatabaseReplica::STOPPING])->save();
        $live = $shop->fresh()->server;
        $left === null || $time('removed', fn() => app()->call([new EndReplica($left), 'handle']));
    }

    $other = $live->is($one) ? $two : $one;
    $say('left on the other: ' . $root($other, 'ls -d /var/coresmith/replica-mysql /usr/local/bin/coresmith-replica-mysql-guard /etc/systemd/system/coresmith-replica* /var/lib/mysql* 2>/dev/null | tr "\n" " "'));
    expect(DatabaseReplica::query()->exists())->toBeFalse()
        ->and($root($other, 'ss -Hltn "sport = :3306" | grep -q . && echo up || echo down'))->toBe('down')
        ->and($admin($live, "SELECT COUNT(*) FROM mysql.user WHERE User = 'coresmith_replica'"))->toBe('0')
        ->and($root($live, 'ls /usr/local/bin/coresmith-replica-mysql-guard /etc/systemd/system/coresmith-replica* 2>/dev/null | wc -l'))->toBe('0')
        ->and((int) $sql($live, 'SELECT COUNT(*) FROM kept'))->toBeGreaterThan($total)
        ->and(ServerLink::query()->count())->toBe(0);

    Cache::flush();
    $admin($live, "DROP DATABASE {$name}; DROP USER '{$name}'@'localhost'");
});

test('an upgraded MySQL keeps its old-style sign-ins on a replica and after a switch, and its copy from before the upgrade goes', function () {
    ['one' => $one, 'two' => $two, 'shop' => $shop, 'name' => $name, 'replica' => $replica, 'say' => $say, 'root' => $root, 'admin' => $admin, 'time' => $time, 'keep' => $keep] = mysqlReplicaPair();
    expect(MysqlVersions::canChangeOn($one))->toBeTrue('This story needs Rocky or Alma 9.');
    $replica->delete();
    $secret = Str::random(20);
    $admin($one, "CREATE USER 'old_style'@'%' IDENTIFIED WITH mysql_native_password BY '{$secret}'; GRANT SELECT, INSERT ON {$name}.* TO 'old_style'@'%'");
    $signs = fn(Server $server, string $query = 'SELECT VERSION()'): string => $root($server, 'MYSQL_PWD=' . escapeshellarg($secret) . ' mysql --protocol=tcp -h 127.0.0.1 -u old_style -NB -e ' . escapeshellarg($query) . ' 2>&1 | tail -1');
    app(EngineWatch::class)->check(app(SSHConnectionManager::class)->fresh($one->fresh()));
    $engine = DatabaseEngine::of($one, DatabaseType::Mysql);
    expect(EngineUpgrade::claim($engine, 800, 804, false, ''))->toBeTrue();
    $time('upgraded', fn() => ChangeEngineVersion::dispatchSync($engine->refresh(), 800, 804, false, []));
    $say('the first runs ' . $admin($one, 'SELECT VERSION()') . ', and the old-style user sees ' . $signs($one));
    expect($engine->refresh()->upgrade['state'])->toBe('done', (string) ($engine->upgrade['error'] ?? ''))->and($signs($one))->toStartWith('8.4.');

    try {
        $two->forceFill(['meta' => [...$two->meta, 'installed_databases' => ['mysql']]])->save();
        $time('an empty MySQL installed on the second', fn() => app(DatabaseManager::class)->ensureServerInstalled(app(SSHConnectionManager::class)->fresh($two->fresh()), DatabaseType::Mysql));
        $say('the second runs ' . $admin($two, 'SELECT VERSION()'));
        expect($admin($two, 'SELECT VERSION()'))->toStartWith('8.0.');

        $replica = DatabaseReplica::factory()->create(['type' => DatabaseType::Mysql, 'server_id' => $one->id, 'replica_server_id' => $two->id, 'state' => DatabaseReplica::STARTING, 'password' => null, 'major' => null, 'copied_at' => null, 'current_until' => null]);
        $time('started', fn() => app()->call([new StartReplica($replica), 'handle']));
        expect($replica->refresh()->error)->toBeNull();
        expect($time('copied', fn(): string => $keep($replica)))->toBe(DatabaseReplica::FOLLOWING);
        $say('the replica runs ' . $admin($two, 'SELECT VERSION()') . ', and the old-style user sees ' . $signs($two));
        expect($admin($two, 'SELECT VERSION()'))->toStartWith('8.4.')->and($signs($two))->toStartWith('8.4.');

        $replica->forceFill(['state' => DatabaseReplica::SWITCHING])->save();
        $time('switched', fn() => app()->call([new SwitchToReplica($replica, false), 'handle']));
        $replica->refresh();
        expect($replica->switch['error'])->toBeNull()->and($replica->server_id)->toBe($two->id)->and($replica->switch['old'] ?? null)->toBe(800)
            ->and($signs($two, "INSERT INTO {$name}.kept (note) VALUES ('old style'); SELECT COUNT(*) FROM {$name}.kept WHERE note = 'old style'"))->toBe('1');

        expect($keep($replica))->toBe(DatabaseReplica::FOLLOWING)
            ->and($replica->refresh()->switch['old'] ?? null)->toBeNull()
            ->and($root($one, 'ls -d /var/lib/mysql-upgrade-* 2>/dev/null | wc -l'))->toBe('0')
            ->and($root($one, 'ausearch --input-logs -m avc -c mysqld < /dev/null 2>/dev/null | grep -c denied || true') . ' ' . $root($two, 'ausearch --input-logs -m avc -c mysqld < /dev/null 2>/dev/null | grep -c denied || true'))->toBe('0 0');
    } finally {
        $left = DatabaseReplica::query()->first();
        $left?->forceFill(['state' => DatabaseReplica::STOPPING])->save();
        $left === null || $time('removed', fn() => app()->call([new EndReplica($left), 'handle']));
    }

    Cache::flush();
    $admin($shop->fresh()->server, "DROP DATABASE {$name}; DROP USER '{$name}'@'localhost'; DROP USER 'old_style'@'%'");
});
