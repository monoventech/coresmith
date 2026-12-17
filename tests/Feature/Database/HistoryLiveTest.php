<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Jobs\GoBackInTime;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Services\Database\DatabaseManager;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\PostgresHistory;
use App\Services\Database\History\PostgresHistoryScripts;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_HISTORY') === false) {
        $this->markTestSkipped('No live server configured. Set CORESMITH_LIVE_HISTORY as "SSH port|os name|S3 endpoint|bucket|key|secret", plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY. The endpoint has to work from here and from the server.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Http::allowStrayRequests();
    Notification::fake();
});

test('a database comes back as it was before an accident, on a real server', function () {
    [$port, $os, $endpoint, $bucket, $key, $secret] = explode('|', (string) getenv('CORESMITH_LIVE_HISTORY'));
    $team = Team::factory()->create(['slug' => 'live']);
    $server = Server::factory()->for($team)->active()->create(['name' => 'db-01', 'ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os]);
    BackupDestination::factory()->create(['team_id' => $team->id, 'endpoint' => $endpoint, 'region' => 'us-east-1', 'bucket' => $bucket, 'prefix' => 'live-' . Str::lower(Str::random(6)), 'path_style' => true, 'access_key_id' => $key, 'secret_access_key' => $secret]);
    $name = 'live_history_' . Str::lower(Str::random(6));
    $make = fn(string $made): ManagedDatabase => ManagedDatabase::factory()->for($server)->for($team)->create(['restore' => $made === $name ? null : ['copy_of' => $name, 'back' => true], 'type' => DatabaseType::Postgresql, 'name' => $made, 'db_user' => $made, 'db_password' => DatabaseManager::generatePassword(), 'port' => 5432, 'privilege_level' => 'standard', 'status' => ManagedDatabase::READY, 'is_external' => false]);
    $shop = $make($name);
    $back = $make("{$name}_back");
    $connection = app(SSHConnectionManager::class)->for($server);
    $sql = fn(string $query, ?string $on = null): string => trim($connection->execute('cd /; sudo -u postgres psql -XAtq -d ' . escapeshellarg($on ?? $name) . ' -c ' . escapeshellarg($query), sudo: true)->throw()->output);
    $histories = app(DatabaseHistories::class);
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::STARTING]);

    $elsewhere = getenv('CORESMITH_LIVE_HISTORY_ON');

    try {
        app(DatabaseManager::class)->create($connection, $shop, $shop->db_password);
        $sql("SET ROLE \"{$name}\"; CREATE TABLE orders (id bigserial PRIMARY KEY, note text); INSERT INTO orders (note) SELECT repeat('x', 200) FROM generate_series(1, 20000)");

        if ($elsewhere !== false) {
            $connection->execute('[ -e /usr/share/i18n/locales/en_US ] || { apt-get update && apt-get install -y locales; } > /dev/null 2>&1; localedef -i en_US -f UTF-8 en_US.UTF-8', sudo: true, timeout: 300)->throw();
            $sql("UPDATE pg_database SET datcollate = 'en_US.UTF-8', datctype = 'en_US.UTF-8'", 'postgres');
        }

        $histories->begin($connection, $history);
        expect($history->fresh()->state)->toBe(DatabaseHistory::ON)->and($sql('SHOW archive_mode'))->toBe('on');

        $sql("INSERT INTO orders (note) VALUES ('before')");
        sleep(2);
        $moment = CarbonImmutable::now()->setMicrosecond(0);

        for ($check = 0; $check < 40 && $history->copies()->usable()->where('covers_until', '>=', $moment)->doesntExist(); $check++) {
            sleep(5);
            $histories->keep($connection, $history->refresh());
        }

        $copy = $history->copies()->sole();
        expect($copy->state)->toBe(DatabaseHistoryCopy::DONE, (string) $history->refresh()->error)
            ->and($copy->starts_at)->toMatch('/^[0-9A-F]{24}$/')
            ->and($copy->bytes)->toBeGreaterThan(1_000_000)
            ->and($history->error)->toBeNull();

        $sql("INSERT INTO orders (note) VALUES ('just before')");
        sleep(2);
        $moment = CarbonImmutable::now()->setMicrosecond(0);
        sleep(2);
        $sql("DELETE FROM orders; INSERT INTO orders (note) VALUES ('after')");

        for ($check = 0; $check < 40 && $histories->copyFor($history, $moment) === null; $check++) {
            sleep(5);
            $histories->keep($connection, $history->refresh());
        }

        $found = $histories->copyFor($history, $moment);
        expect($found)->not->toBeNull();

        app()->call([new GoBackInTime($back, $found->id, $moment->format('YmdHis'), ''), 'handle']);
        $restore = $back->fresh()->restore;

        expect($restore['state'])->toBe('done', (string) ($restore['error'] ?? ''))
            ->and($sql("SELECT count(*) || ' ' || count(*) FILTER (WHERE note = 'just before') || ' ' || count(*) FILTER (WHERE note = 'after') FROM orders", "{$name}_back"))->toBe('20002 1 0')
            ->and($sql('SELECT count(*) FROM orders'))->toBe('1')
            ->and(trim($connection->execute('ls -d ~postgres/coresmith-back-* /var/coresmith/history/back-* 2>/dev/null | wc -l', sudo: true)->output))->toBe('0');

        if ($elsewhere !== false) {
            [$port, $os, $version] = explode('|', $elsewhere);
            $other = Server::factory()->for($team)->active()->create([...$server->only(['ip_address', 'ssh_user', 'ssh_private_key']), 'host_key_fingerprint' => null, 'name' => 'db-02', 'ssh_port' => (int) $port, 'os_name' => $os, 'os_version' => $version]);
            $there = app(SSHConnectionManager::class)->for($other);
            expect($there->execute('locale -a')->output)->not->toContain('en_US');
            DatabaseEngine::startOn($other, (int) $found->major);
            $far = $make("{$name}_far");
            $far->forceFill(['server_id' => $other->id, 'restore' => ['copy_of' => $name, 'back' => true]])->save();
            app()->call([new GoBackInTime($far->fresh(), $found->id, $moment->format('YmdHis'), ''), 'handle']);

            expect($far->fresh()->restore['state'])->toBe('done', (string) ($far->fresh()->restore['error'] ?? ''))
                ->and(trim($there->execute('cd /; sudo -u postgres psql -XAtq -d ' . escapeshellarg("{$name}_far") . " -c \"SELECT count(*) || ' ' || count(*) FILTER (WHERE note = 'just before') FROM orders\"", sudo: true)->throw()->output))->toBe('20002 1')
                ->and($there->execute('locale -a')->output)->toContain('en_US')
                ->and(trim($there->execute('ls -d ~postgres/coresmith-back-* /var/coresmith/history/back-* 2>/dev/null | wc -l', sudo: true)->output))->toBe('0');
        }

        $quiet = CarbonImmutable::now()->addSeconds(75)->setMicrosecond(0);

        for ($check = 0; $check < 60 && $histories->copyFor($history, $quiet) === null; $check++) {
            sleep(5);
            $histories->keep($connection, $history->refresh());
        }

        $idle = $make("{$name}_quiet");
        app()->call([new GoBackInTime($idle, $histories->copyFor($history, $quiet)->id, $quiet->format('YmdHis'), ''), 'handle']);

        expect($idle->fresh()->restore['state'])->toBe('done', (string) ($idle->fresh()->restore['error'] ?? ''))
            ->and($sql("SELECT count(*) || ' ' || max(note) FROM orders", "{$name}_quiet"))->toBe('1 after');

        $connection->execute('runuser -u postgres -- bash -c ' . escapeshellarg('cd ~; for n in 1 2; do head -c 1000 /dev/zero > /tmp/live-piece; /usr/local/bin/coresmith-keep-log /tmp/live-piece 0000000900000000000000F$n 1; done'), sudo: true)->throw();
        $line = $history->refresh()->line;
        expect(trim($connection->execute('ls ~postgres/coresmith-log | grep -c gap', sudo: true)->output))->toBe('1');
        $histories->keep($connection, $history);
        expect($history->refresh()->line)->not->toBe($line)
            ->and(trim($connection->execute('ls ~postgres/coresmith-log | grep -c gap || true', sudo: true)->output))->toBe('0')
            ->and($histories->copyFor($history, $quiet))->not->toBeNull();

        $tool = PostgresHistoryScripts::TOOL;
        $connection->execute("cp -p {$tool} /usr/local/bin/live-tool; printf '#!/bin/bash\\nsleep 20\\nexec /usr/local/bin/live-tool \"\$@\"\\n' > {$tool}", sudo: true)->throw();

        foreach (range(1, 4) as $round) {
            $sql("INSERT INTO orders (note) VALUES ('round {$round}'); SELECT pg_switch_wal()");
        }

        $shipped = app(PostgresHistory::class);
        expect($shipped->look($connection)->queued)->toBeGreaterThan(1);
        $connection->execute("mv /usr/local/bin/live-tool {$tool}", sudo: true)->throw();

        $connection->execute('install -d -o postgres -g postgres ~postgres/coresmith-back-old ~postgres/coresmith-back-new ~postgres/back-mine /var/coresmith/history/back-old && touch -d "-5 hours" ~postgres/coresmith-back-old ~postgres/back-mine /var/coresmith/history/back-old && touch ~postgres/coresmith-log/000000090000000000000001.gz', sudo: true)->throw();
        $shipped->sweep($connection);
        $shipped->empty($connection);
        expect(trim($connection->execute('cd ~postgres && ls -d coresmith-back-* back-* /var/coresmith/history/back-* 2>/dev/null | tr "\n" " "; ls ~postgres/coresmith-log | grep -c 000000090000000000000001 || true', sudo: true)->output))->toBe('back-mine coresmith-back-new 0');
        $connection->execute('rmdir ~postgres/coresmith-back-new ~postgres/back-mine', sudo: true);
    } finally {
        $elsewhere === false || rescue(fn() => $sql("UPDATE pg_database SET datcollate = 'C.UTF-8', datctype = 'C.UTF-8'", 'postgres'), report: false);
        rescue(fn() => app(PostgresHistory::class)->turnOff($connection), report: false);
        rescue(fn() => $histories->end($history->refresh()), report: false);

        foreach (array_filter([$shop, $back, $idle ?? null]) as $database) {
            rescue(fn() => app(DatabaseManager::class)->drop($connection, $database->fresh()), report: false);
        }

        $connection->disconnect();
    }
});
