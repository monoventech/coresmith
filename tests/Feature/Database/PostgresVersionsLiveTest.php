<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Exceptions\EngineUpgradeRefused;
use App\Jobs\CreateDatabase;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineWatch;
use App\Services\Database\PostgresExtensions;
use App\Services\Database\PostgresUpgrade;
use App\Services\Database\PostgresVersions;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_VERSIONS') === false) {
        $this->markTestSkipped('No live server configured. Set CORESMITH_LIVE_VERSIONS as "SSH port|os name|os version|first|then", where first is the PostgreSQL to start on, or empty for what Coresmith picks, plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Notification::fake();
});

test('PostgreSQL starts on a version, moves to another, goes back and moves again, on a real server', function () {
    [$port, $os, $version, $first, $then] = explode('|', (string) getenv('CORESMITH_LIVE_VERSIONS'));
    $server = Server::factory()->for(Team::factory()->create(['slug' => 'live']))->active()->create(['name' => 'db-01', 'ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os, 'os_version' => $version]);
    $say = fn(string $line) => fwrite(STDERR, "  {$line}\n");
    $ssh = fn(): SSHConnection => app(SSHConnectionManager::class)->for($server->fresh());
    $root = fn(string $command): string => trim($ssh()->execute('bash -c ' . escapeshellarg("cd /; {$command}"), sudo: true, timeout: 600)->output);
    $say('offered at first: ' . implode(', ', PostgresVersions::toStartOn($server)));
    $first === '' || DatabaseEngine::startOn($server, (int) $first);

    $name = 'live_versions_' . Str::lower(Str::random(5));
    $shop = ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => $name, 'db_user' => $name, 'port' => 5432, 'privilege_level' => 'standard', 'status' => ManagedDatabase::CREATING, 'is_external' => false]);
    $sql = fn(string $query, ?string $on = null): string => $root('sudo -u postgres psql -XAtq -d ' . escapeshellarg($on ?? $name) . ' -c ' . escapeshellarg($query) . ' 2>&1 | tail -3');
    $runs = fn(): int => (int) $sql("SELECT current_setting('server_version_num')::int / 10000");
    $signs = fn(): string => $root('PGPASSWORD=' . escapeshellarg((string) $shop->fresh()->db_password) . " psql -XAtq -h 127.0.0.1 -U {$name} -d {$name} -c 'SELECT count(*) FROM kept' 2>&1");
    $time = function (string $what, Closure $act) use ($say): mixed {
        $began = microtime(true);
        $result = $act();
        $say(sprintf('%s in %.1f s', $what, microtime(true) - $began));

        return $result;
    };

    $time('created', fn() => app()->call([new CreateDatabase($shop), 'handle']));
    app(EngineWatch::class)->check($ssh());
    $from = $runs();
    $say("runs {$from}, alias: " . $root('readlink /etc/systemd/system/postgresql.service || echo none') . ', ' . $root("rpm -qa 2>/dev/null | grep -iE '^postgresql[0-9]*-server' | tr '\\n' ' '"));
    expect($shop->fresh()->status)->toBe(ManagedDatabase::READY)->and($first === '' || $from === (int) $first)->toBeTrue();

    $sql("SET ROLE \"{$name}\"; CREATE TABLE kept AS SELECT i AS id, md5(i::text) AS body FROM generate_series(1, 200000) i");
    $sql("ALTER SYSTEM SET work_mem = '7MB'", 'postgres');
    $sql('SELECT pg_reload_conf()', 'postgres');
    expect($signs())->toBe('200000')->and($sql('SHOW listen_addresses', 'postgres'))->toBe('127.0.0.1');

    if (in_array('vector', PostgresExtensions::installableOn($server->fresh()), true)) {
        $time('pgvector', fn() => app(PostgresExtensions::class)->turnOn($ssh(), $shop, 'vector'));
        expect($sql("SELECT '[1,2]'::vector <-> '[1,3]'::vector"))->toBe('1');
    }

    $backup = $time('backed up', fn() => app(DatabaseManager::class)->backup($ssh(), $shop, '20261217000001'));
    expect($root('gunzip -c ' . escapeshellarg($backup) . ' | grep -c ' . escapeshellarg("^[0-9]*\t[0-9a-f]\\{32\\}$")))->toBe('200000');

    if ($then !== '') {
        $to = (int) $then;
        $upgrade = app(PostgresUpgrade::class);
        $time('prepared', fn() => $upgrade->prepare($ssh(), $from, $to));
        expect($runs())->toBe($from);
        $say("upgraded to {$time('upgraded', fn() => $upgrade->upgrade($ssh(), $from, $to))}");
        expect($runs())->toBe($to)->and($signs())->toBe('200000')->and($sql('SHOW work_mem', 'postgres'))->toBe('7MB')
            ->and($sql('SHOW listen_addresses', 'postgres'))->toBe('127.0.0.1')
            ->and((int) $sql("SELECT reltuples FROM pg_class WHERE relname = 'kept'"))->toBe(200000);
        $root('systemctl restart postgresql; sleep 2');
        expect($runs())->toBe($to)->and($root("systemctl list-unit-files --state=enabled --no-legend 'postgresql*' | awk '{print \$1}' | tr '\\n' ' '"))->toContain("postgresql-{$to}.service")->not->toContain("postgresql-{$from}.service");
        $backup = $time('backed up', fn() => app(DatabaseManager::class)->backup($ssh(), $shop, '20261217000002'));
        expect((int) $root('gunzip -c ' . escapeshellarg($backup) . ' | wc -l'))->toBeGreaterThan(200000);
        app(EngineWatch::class)->check($ssh());
        expect(PostgresVersions::major(DatabaseEngine::of($server, DatabaseType::Postgresql)->version))->toBe($to);

        $sql("INSERT INTO kept VALUES (0, 'written later')");
        $say("went back to {$time('went back', fn() => $upgrade->goBack($ssh(), $to, $from))}");
        expect($runs())->toBe($from)->and($signs())->toBe('200000');
        app(DatabaseManager::class)->backup($ssh(), $shop, '20261217000003');

        $time('prepared again', fn() => $upgrade->prepare($ssh(), $from, $to));
        $time('upgraded again', fn() => $upgrade->upgrade($ssh(), $from, $to));
        expect($runs())->toBe($to)->and($signs())->toBe('200000');
        $upgrade->forget($ssh(), $from);
        expect($runs())->toBe($to)->and($root('ls -d /var/lib/pgsql/data/PG_VERSION /var/lib/pgsql/' . $from . ' 2>/dev/null | wc -l'))->toBe('0');

        try {
            $upgrade->prepare($ssh(), $to, 99);
            $this->fail('A version that does not exist was accepted.');
        } catch (EngineUpgradeRefused $refused) {
            $say($refused->getMessage());
        }
    }

    app(DatabaseManager::class)->drop($ssh(), $shop->fresh());
    $say('logs: ' . $root('ls /var/lib/pgsql/*/data/log/*.log /var/lib/pgsql/data/log/*.log 2>/dev/null | tr "\n" " "'));
});
