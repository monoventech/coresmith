<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Jobs\BackupDatabase;
use App\Jobs\CreateDatabase;
use App\Jobs\EndReplica;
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
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\HistoryBucket;
use App\Services\Database\History\HistoryEngines;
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
    if (getenv('CORESMITH_LIVE_REPLICA') === false) {
        $this->markTestSkipped('No pair of live servers configured. Set CORESMITH_LIVE_REPLICA as "SSH port|address the other reaches|SSH port|address the other reaches|os name|os version|PostgreSQL major, or empty", plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY. CORESMITH_LIVE_REPLICA_CUT is the command that cuts the second one off, and CORESMITH_LIVE_REPLICA_BACK the one that brings it back and prints its SSH port.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Notification::fake();
    Queue::fake([BackupDatabase::class, KeepReplica::class, StartReplica::class]);
});

/**
 * @return array{one: Server, two: Server, shop: ManagedDatabase, name: string, replica: DatabaseReplica, say: Closure, root: Closure, sql: Closure, time: Closure, keep: Closure}
 */
function replicaLivePair(): array
{
    [$firstPort, $firstAddress, $secondPort, $secondAddress, $os, $version, $major] = explode('|', (string) getenv('CORESMITH_LIVE_REPLICA'));
    $team = Team::factory()->create(['slug' => 'live-' . Str::lower(Str::random(5))]);
    $make = fn(string $name, string $port, string $address): Server => Server::factory()->for($team)->active()->create(['name' => $name, 'ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os, 'os_version' => $version, 'public_addresses' => ['ipv4' => $address, 'ipv4_open' => true, 'ipv6' => [], 'read_at' => now()->toIso8601String()], 'meta' => ['memory_mb' => 2048]]);
    [$one, $two] = [$make('db-01', $firstPort, $firstAddress), $make('db-02', $secondPort, $secondAddress)];
    $say = fn(string $line) => fwrite(STDERR, "  {$line}\n");
    $root = fn(Server $server, string $command): string => trim(app(SSHConnectionManager::class)->fresh($server->fresh())->execute('bash -c ' . escapeshellarg("cd /; {$command}"), sudo: true, timeout: 300)->output);
    $root($one, 'command -v psql || true') === '' || $one->forceFill(['meta' => [...$one->meta, 'installed_databases' => ['postgresql']]])->save();
    $major === '' || DatabaseEngine::startOn($one, (int) $major);

    $name = 'live_replica_' . Str::lower(Str::random(5));
    $shop = ManagedDatabase::factory()->for($one)->for($team)->create(['type' => DatabaseType::Postgresql, 'name' => $name, 'db_user' => $name, 'port' => 5432, 'privilege_level' => 'standard', 'status' => ManagedDatabase::CREATING, 'is_external' => false]);
    $sql = fn(Server $server, string $query): string => $root($server, 'sudo -u postgres psql -XAtq -d ' . escapeshellarg($name) . ' -c ' . escapeshellarg($query) . ' 2>&1 | tail -3');
    $time = function (string $what, Closure $act) use ($say): mixed {
        $began = microtime(true);
        $result = $act();
        $say(sprintf('%s in %.1f s', $what, microtime(true) - $began));

        return $result;
    };
    $keep = function (DatabaseReplica $replica) use ($say): string {
        for ($round = 0; $round < 120; $round++) {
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
    $sql($one, "CREATE TABLE kept (id bigserial primary key, note text); ALTER TABLE kept OWNER TO {$name}; INSERT INTO kept (note) SELECT repeat(md5(g::text), 8) FROM generate_series(1, 300000) g");
    $say('runs ' . $sql($one, 'SHOW server_version') . ', ' . $sql($one, "SELECT pg_size_pretty(pg_database_size('{$name}'))"));
    $replica = DatabaseReplica::factory()->create(['server_id' => $one->id, 'replica_server_id' => $two->id, 'state' => DatabaseReplica::STARTING, 'password' => null, 'major' => null, 'copied_at' => null, 'current_until' => null]);

    return compact('one', 'two', 'shop', 'name', 'replica', 'say', 'root', 'sql', 'time', 'keep');
}

test('a replica is made, taken over to and taken back, and a server that dies loses nothing that was replicated', function () {
    ['one' => $one, 'two' => $two, 'shop' => $shop, 'name' => $name, 'replica' => $replica, 'say' => $say, 'root' => $root, 'sql' => $sql, 'time' => $time, 'keep' => $keep] = replicaLivePair();
    $writes = fn(Server $server) => $root($server, "rm -f /tmp/stop-writing /tmp/wrote-*; cat > /tmp/writer.sh <<'W'\nout=\$1; i=0\nwhile [ ! -e /tmp/stop-writing ]; do i=\$((i+1)); PGPASSWORD=\$2 PGCONNECT_TIMEOUT=2 psql -XAtq -h 127.0.0.1 -U {$name} -d {$name} -c \"INSERT INTO kept (note) VALUES ('\$out-\$i') RETURNING note\" >> /tmp/wrote-\$out 2>/dev/null; done\nW\nfor k in 1 2 3 4; do systemd-run --quiet --collect bash /tmp/writer.sh \$k " . escapeshellarg((string) $shop->fresh()->db_password) . '; done');
    $written = fn(Server $server): int => (int) $root($server, 'touch /tmp/stop-writing; sleep 1; cat /tmp/wrote-* | wc -l');

    $history = getenv('CORESMITH_LIVE_REPLICA_HISTORY') !== false;
    $bucket = $history && str_contains((string) getenv('CORESMITH_LIVE_REPLICA_HISTORY'), '|') ? explode('|', (string) getenv('CORESMITH_LIVE_REPLICA_HISTORY')) : null;
    $postmaster = fn(Server $server): string => $root($server, "sudo -u postgres psql -XAtc 'SELECT pg_postmaster_start_time()'");
    $histories = app(DatabaseHistories::class);

    try {
        if ($history && $bucket === null) {
            $destination = BackupDestination::factory()->for($one->team)->create(['endpoint' => 'http://127.0.0.1:9', 'bucket' => 'live-history']);
            DatabaseHistory::query()->create(['server_id' => $one->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => Str::lower((string) Str::ulid()), 'bucket' => HistoryBucket::mark($destination), 'folder' => 'live', 'segment_bytes' => 16_777_216]);
            $time('history turned on', fn() => app(HistoryEngines::class)->for(DatabaseType::Postgresql)->turnOn(app(SSHConnectionManager::class)->for($one)));
        }

        if ($bucket !== null) {
            Http::allowStrayRequests();
            [$endpoint, $bucketName, $key, $secret] = $bucket;
            BackupDestination::factory()->for($one->team)->create(['endpoint' => $endpoint, 'region' => 'us-east-1', 'bucket' => $bucketName, 'prefix' => 'live-' . Str::lower(Str::random(6)), 'path_style' => true, 'access_key_id' => $key, 'secret_access_key' => $secret]);
            $kept = DatabaseHistory::query()->create(['server_id' => $one->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::STARTING]);
            $time('history turned on', fn() => $histories->begin(app(SSHConnectionManager::class)->for($one), $kept));
            $time('first copy kept', function () use ($histories, $kept, $one): void {
                for ($check = 0; $check < 60 && $kept->refresh()->copies()->usable()->doesntExist(); $check++) {
                    sleep(5);
                    $histories->keep(app(SSHConnectionManager::class)->for($one->fresh()), $kept->refresh());
                }
            });
            expect($kept->copies()->usable()->exists())->toBeTrue((string) $kept->error);
        }

        $time('started', fn() => app()->call([new StartReplica($replica), 'handle']));
        expect($replica->refresh()->error)->toBeNull()->and($replica->state)->toBe(DatabaseReplica::COPYING);
        expect($time('copied', fn(): string => $keep($replica)))->toBe(DatabaseReplica::FOLLOWING)
            ->and($sql($two, 'SELECT count(*) FROM kept'))->toBe('300000')
            ->and($sql($two, "INSERT INTO kept (note) VALUES ('no')"))->toContain('read-only');

        $restarted = function (Server $server) use ($root): string {
            $boot = $root($server, 'cat /proc/sys/kernel/random/boot_id');
            rescue(fn(): string => $root($server, 'systemctl reboot'), report: false);

            for ($try = 0; $try < 120; $try++) {
                $said = rescue(fn(): string => $root($server, "[ \"\$(cat /proc/sys/kernel/random/boot_id)\" != {$boot} ] && pg_isready -q && sudo -u postgres psql -XAtc 'SELECT pg_is_in_recovery()'"), '', false);

                if ($said !== '') {
                    return $said;
                }

                sleep(1);
            }

            return 'PostgreSQL stayed off';
        };
        expect($time('the second server restarted', fn(): string => $restarted($two)))->toBe('t')
            ->and($time('the first server restarted', fn(): string => $restarted($one)))->toBe('f')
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
        $before = $postmaster($two);
        $replica->forceFill(['state' => DatabaseReplica::SWITCHING])->save();
        $time('switched', fn() => app()->call([new SwitchToReplica($replica, false), 'handle']));

        if ($history) {
            $root($two, "sudo -u postgres psql -XAtc 'SELECT pg_switch_wal()'");
            sleep(3);
            $archived = $root($two, "sudo -u postgres psql -XAtc 'SELECT archived_count, failed_count FROM pg_stat_archiver'");
            $say("history after the switch: archive_mode {$root($two, "sudo -u postgres psql -XAtc 'SHOW archive_mode'")}, started {$before} and now {$postmaster($two)}, archived and failed {$archived}");
            expect($postmaster($two))->toBe($before)
                ->and($root($two, "sudo -u postgres psql -XAtc 'SHOW archive_mode'"))->toBe('on')
                ->and((int) explode('|', $archived)[0])->toBeGreaterThan(0)
                ->and(explode('|', $archived)[1] ?? null)->toBe('0');
        }

        if ($bucket !== null) {
            $kept = DatabaseHistory::of($two, DatabaseType::Postgresql);
            $sql($two, "INSERT INTO kept (note) VALUES ('after the switch, kept')");
            sleep(2);
            $moment = CarbonImmutable::now()->setMicrosecond(0);
            sleep(2);
            $sql($two, "INSERT INTO kept (note) VALUES ('too late')");
            $root($two, "sudo -u postgres psql -XAtc 'SELECT pg_switch_wal()'");
            $time('history carried across the switch', function () use ($histories, $kept, $two, $moment): void {
                for ($check = 0; $check < 60 && $histories->copyFor($kept->refresh(), $moment) === null; $check++) {
                    sleep(5);
                    $histories->keep(app(SSHConnectionManager::class)->for($two->fresh()), $kept->refresh());
                }
            });
            $found = $histories->copyFor($kept->refresh(), $moment);
            $say('history after the switch: ' . json_encode($kept->successors) . ', the copy from ' . ($found?->line ?? 'none'));
            expect($found)->not->toBeNull()->and($found->line)->not->toBe($kept->line);

            $back = ManagedDatabase::factory()->for($two)->for($two->team)->create(['restore' => ['copy_of' => $name, 'back' => true], 'type' => DatabaseType::Postgresql, 'name' => "{$name}_back", 'db_user' => "{$name}_back", 'db_password' => DatabaseManager::generatePassword(), 'port' => 5432, 'privilege_level' => 'standard', 'status' => ManagedDatabase::READY, 'is_external' => false]);
            $time('rebuilt from before the switch to after it', fn() => app()->call([new GoBackInTime($back, $found->id, $moment->format('YmdHis'), ''), 'handle']));
            $rebuilt = $root($two, 'sudo -u postgres psql -XAtq -d ' . escapeshellarg("{$name}_back") . " -c \"SELECT count(*) FILTER (WHERE note = 'after the switch, kept') || ' ' || count(*) FILTER (WHERE note = 'too late') || ' ' || count(*) FILTER (WHERE note ~ '^[1-4]-') FROM kept\"");
            $say("rebuilt: {$rebuilt}");
            expect($back->fresh()->restore['state'])->toBe('done', (string) ($back->fresh()->restore['error'] ?? ''))
                ->and(implode(' ', array_slice(explode(' ', $rebuilt), 0, 2)))->toBe('1 0')
                ->and(explode(' ', $rebuilt)[2] ?? null)->toBe($sql($two, "SELECT count(*) FROM kept WHERE note ~ '^[1-4]-'"));
        }
        $count = $written($one);
        $replica->refresh();
        $say("switch said: {$replica->switch['error']}; {$count} writes confirmed, " . $sql($two, "SELECT count(*) FROM kept WHERE note ~ '^[1-4]-'") . ' there');
        expect($replica->switch['error'])->toBeNull()
            ->and($replica->server_id)->toBe($two->id)
            ->and($shop->fresh()->server_id)->toBe($two->id)
            ->and($count)->toBeGreaterThan(20)
            ->and((int) $sql($two, "SELECT count(*) FROM kept WHERE note ~ '^[1-4]-'"))->toBeGreaterThanOrEqual($count)
            ->and($keep($replica))->toBe(DatabaseReplica::FOLLOWING)
            ->and($root($one, "sudo -u postgres psql -XAtc 'SELECT count(*) FROM pg_replication_slots'"))->toBe('0');

        $sql($two, "INSERT INTO kept (note) VALUES ('after the switch')");
        sleep(1);
        expect($sql($one, 'SELECT note FROM kept ORDER BY id DESC LIMIT 1'))->toBe('after the switch');

        if (getenv('CORESMITH_LIVE_REPLICA_CUT') !== false) {
            $writes($two);
            sleep(3);
            $kept = $postmaster($one);
            $say('cut off: ' . trim((string) shell_exec(getenv('CORESMITH_LIVE_REPLICA_CUT') . ' 2>&1 | tail -1')));
            $replica->forceFill(['state' => DatabaseReplica::SWITCHING])->save();
            $stale = '~postgres/coresmith-log/000000010000000000000001.gz';
            $history && expect($root($one, "[ -d ~postgres/coresmith-log ] && install -o postgres -g postgres -m 600 /dev/null {$stale} && echo planted"))->toBe('planted');
            $time('taken over', fn() => app()->call([new SwitchToReplica($replica, true), 'handle']));
            $history && expect($postmaster($one))->toBe($kept)->and($root($one, "sudo -u postgres psql -XAtc 'SHOW archive_mode'"))->toBe('on')
                ->and($root($one, "[ -e {$stale} ] && echo stale || echo cleared"))->toBe('cleared');
            $replica->refresh();
            $say("has every change up to {$replica->current_until}, state {$replica->state}");
            expect($replica->switch['error'])->toBeNull()->and($shop->fresh()->server_id)->toBe($one->id)->and($replica->state)->toBe(DatabaseReplica::RETURNING);
            $sql($one, "INSERT INTO kept (note) VALUES ('after the loss')");

            $two->forceFill(['ssh_port' => (int) trim((string) shell_exec((string) getenv('CORESMITH_LIVE_REPLICA_BACK')))])->save();
            $said = '';

            for ($try = 0; $try < 60 && $said === ''; $try++) {
                $said = rescue(fn(): string => $root($two, 'systemctl is-system-running --wait >/dev/null 2>&1; for i in $(seq 30); do [ "$(wg show coresmith-link latest-handshakes | cut -f 2)" = 0 ] || break; sleep 1; done; [ "$i" -lt 30 ] && echo linked; for i in $(seq 10); do sleep 2; pg_isready -q || break; done; pg_isready'), '', false);
                $said === '' && sleep(1);
            }

            $say("the old one, back: {$said}");
            expect($said)->toContain('linked')->toContain('no response');

            $unit = $root($two, 'basename "$(ls -d /etc/systemd/system/postgresql*.service.d | head -n 1)" .d');
            $root($one, 'wg set coresmith-link private-key /dev/null');
            $alone = $time('started without the link', fn(): string => $root($two, "systemctl start {$unit}; pg_isready"));
            $root($one, 'wg set coresmith-link private-key /etc/wireguard/coresmith-link.key');
            $linked = $time('stopped once the link was back', fn(): string => $root($two, 'for i in $(seq 60); do pg_isready -q || break; sleep 1; done; pg_isready'));
            expect($alone)->toContain('accepting connections')->and($linked)->toContain('no response');

            expect($time('copied again', fn(): string => $keep($replica)))->toBe(DatabaseReplica::FOLLOWING)
                ->and($sql($two, 'SELECT note FROM kept ORDER BY id DESC LIMIT 1'))->toBe('after the loss')
                ->and($root($two, 'ls -d /var/lib/postgresql/*/main.coresmith-* /var/lib/pgsql/*/data.coresmith-* /var/lib/pgsql/data.coresmith-* 2>/dev/null | wc -l'))->toBe('1');
        }
    } finally {
        $left = DatabaseReplica::query()->first();
        $left?->forceFill(['state' => DatabaseReplica::STOPPING])->save();
        $live = $shop->fresh()->server;
        $left === null || $time('removed', fn() => app()->call([new EndReplica($left), 'handle']));
    }

    $other = $live->is($one) ? $two : $one;
    $say('left on the other: ' . $root($other, 'ls -d /var/coresmith/replica /usr/local/bin/coresmith-replica-guard /etc/systemd/system/coresmith-replica* /var/lib/postgresql/*/main* /var/lib/pgsql/data* 2>/dev/null | tr "\n" " "'));
    expect(DatabaseReplica::query()->exists())->toBeFalse()
        ->and($root($other, 'ss -Hltn "sport = :5432" | grep -q . && echo up || echo down'))->toBe('down')
        ->and($root($live, "sudo -u postgres psql -XAtc \"SELECT (SELECT count(*) FROM pg_replication_slots) || ' ' || (SELECT count(*) FROM pg_roles WHERE rolname = 'coresmith_replica')\"; { ls /usr/local/bin/coresmith-replica-guard /etc/systemd/system/coresmith-replica* 2>/dev/null; grep coresmith_replica \"\$(sudo -u postgres psql -XAtc 'SHOW hba_file')\"; } | wc -l"))->toBe("0 0\n0")
        ->and($sql($live, 'SELECT count(*) > 300000 FROM kept'))->toBe('t')
        ->and(ServerLink::query()->count())->toBe(0);

    Cache::flush();
    $root($live, 'sudo -u postgres psql -q -c ' . escapeshellarg("DROP DATABASE {$name}") . ' -c ' . escapeshellarg("DROP ROLE {$name}"));
});

test('a replica gets over what goes wrong around it', function () {
    ['one' => $one, 'two' => $two, 'shop' => $shop, 'name' => $name, 'replica' => $replica, 'say' => $say, 'root' => $root, 'sql' => $sql, 'time' => $time, 'keep' => $keep] = replicaLivePair();
    $unit = trim($root($one, "systemctl list-units 'postgresql*' --state=active --no-legend --plain | awk '\$1 ~ /@|postgresql-[0-9]|postgresql.service/ { print \$1 }' | grep -v '^postgresql.service' | head -1")) ?: 'postgresql.service';
    $start = function () use ($replica): void {
        $replica->forceFill(['state' => DatabaseReplica::STARTING, 'error' => null])->save();
        app()->call([new StartReplica($replica), 'handle']);
    };

    $time('started', $start);
    expect($replica->refresh()->error)->toBeNull()->and($time('copied', fn(): string => $keep($replica)))->toBe(DatabaseReplica::FOLLOWING);

    $tool = $root($two, 'ls /usr/lib/postgresql/*/bin/pg_basebackup /usr/pgsql-*/bin/pg_basebackup /usr/bin/pg_basebackup 2>/dev/null | while read -r tool; do readlink -f "$tool"; done | grep -v pg_wrapper | sort -u | tr "\\n" " "');
    $root($two, "for tool in {$tool}; do mv \$tool \$tool.off; printf '#!/bin/bash\nsleep 1; echo \"pg_basebackup: error: broken on purpose\" >&2; exit 1\n' > \$tool; chmod 755 \$tool; done");
    $start();
    expect($keep($replica))->toBe(DatabaseReplica::FOLLOWING)
        ->and($replica->error)->toContain('broken on purpose')
        ->and($sql($two, 'SELECT count(*) FROM kept'))->toBe('300000');
    $root($two, "for tool in {$tool}; do mv -f \$tool.off \$tool; done");
    expect($keep($replica))->toBe(DatabaseReplica::FOLLOWING)->and($replica->error)->toBeNull();
    $time('copied again', function () use ($start, $keep, $replica): void {
        $start();
        $keep($replica);
    });
    expect($replica->refresh()->state)->toBe(DatabaseReplica::FOLLOWING)->and($replica->error)->toBeNull();

    $root($two, "systemctl stop {$unit}");
    $sql($one, "ALTER SYSTEM SET max_slot_wal_keep_size = '32MB'");
    $sql($one, 'SELECT pg_reload_conf()');

    for ($round = 0; $round < 6; $round++) {
        $sql($one, 'INSERT INTO kept (note) SELECT repeat(md5(g::text), 20) FROM generate_series(1, 60000) g');
        $sql($one, 'SELECT pg_switch_wal()');
        $sql($one, 'CHECKPOINT');
    }

    $say('the slot is ' . $sql($one, 'SELECT wal_status FROM pg_replication_slots'));
    expect($sql($one, 'SELECT wal_status FROM pg_replication_slots'))->toBe('lost');
    app()->call([new KeepReplica($replica), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::STARTING);
    $time('copied again after the slot was lost', function () use ($start, $keep, $replica): void {
        $start();
        $keep($replica);
    });
    expect($replica->refresh()->state)->toBe(DatabaseReplica::FOLLOWING)
        ->and($sql($one, 'SELECT wal_status FROM pg_replication_slots'))->toBe('reserved')
        ->and($sql($two, 'SELECT count(*) FROM kept'))->toBe($sql($one, 'SELECT count(*) FROM kept'));

    $two->forceFill(['unreachable_since' => now()])->save();
    $replica->forceFill(['state' => DatabaseReplica::STOPPING])->save();
    app()->call([new EndReplica($replica, DatabaseReplica::FOLLOWING), 'handle']);
    expect($replica->refresh()->state)->toBe(DatabaseReplica::LEFT)->and($sql($one, 'SELECT count(*) FROM pg_replication_slots'))->toBe('0');
    $two->forceFill(['unreachable_since' => null])->save();
    $time('cleared once it answered', fn() => app()->call([new KeepReplica($replica), 'handle']));
    expect(DatabaseReplica::query()->exists())->toBeFalse()->and($root($two, 'ss -Hltn "sport = :5432" | grep -q . && echo up || echo down'))->toBe('down');

    $next = ManagedDatabase::factory()->for($two->fresh())->for($two->team)->create(['type' => DatabaseType::Postgresql, 'name' => "{$name}_next", 'db_user' => "{$name}_next", 'port' => 5432, 'privilege_level' => 'standard', 'status' => ManagedDatabase::CREATING, 'is_external' => false]);
    $time('a database of its own on the cleared server', fn() => app()->call([new CreateDatabase($next), 'handle']));
    expect($next->refresh()->only(['status', 'is_external']))->toBe(['status' => ManagedDatabase::READY, 'is_external' => false])
        ->and($root($two, "sudo -u postgres psql -XAtc 'SHOW server_version'"))->not->toBe('');
    $root($two, 'sudo -u postgres psql -q -c ' . escapeshellarg("DROP DATABASE {$name}_next") . ' -c ' . escapeshellarg("DROP ROLE {$name}_next"));
    $root($one, 'sudo -u postgres psql -q -c ' . escapeshellarg("DROP DATABASE {$name}") . ' -c ' . escapeshellarg("DROP ROLE {$name}"));
});
