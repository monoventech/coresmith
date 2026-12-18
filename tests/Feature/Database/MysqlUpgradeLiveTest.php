<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\BackupDatabase;
use App\Jobs\ChangeEngineVersion;
use App\Jobs\CreateDatabase;
use App\Jobs\RemoveOldEngine;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\EngineWatch;
use App\Services\Database\MysqlUpgrade;
use App\Services\Database\MysqlVersions;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_MYSQL_UPGRADE') === false) {
        $this->markTestSkipped('No live server configured. Set CORESMITH_LIVE_MYSQL_UPGRADE as "SSH port|os name|os version" for a fresh Rocky or Alma 9 machine, plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Notification::fake();
    Queue::fake([BackupDatabase::class]);
});

test('MySQL on a real Rocky or Alma 9 server goes up to 8.4 and back to 8.0, keeping its data, its user and its settings', function () {
    [$port, $os, $version] = explode('|', (string) getenv('CORESMITH_LIVE_MYSQL_UPGRADE'));
    $team = Team::factory()->create(['slug' => 'live-' . Str::lower(Str::random(5))]);
    $owner = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $server = Server::factory()->for($team)->active()->create(['name' => 'db-01', 'ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os, 'os_version' => $version, 'meta' => ['memory_mb' => 2048]]);
    $say = fn(string $line) => fwrite(STDERR, "  {$line}\n");
    $root = fn(string $command): string => trim(app(SSHConnectionManager::class)->fresh($server->fresh())->execute('bash -c ' . escapeshellarg("cd /; {$command}"), sudo: true, timeout: 600)->output);
    $root('command -v mysql || true') === '' || $server->forceFill(['meta' => [...$server->meta, 'installed_databases' => ['mysql']]])->save();
    $name = 'live_upgrade_' . Str::lower(Str::random(5));
    $password = Str::random(24);
    $shop = ManagedDatabase::factory()->for($server)->for($team)->create(['type' => DatabaseType::Mysql, 'name' => $name, 'db_user' => $name, 'db_password' => $password, 'port' => 3306, 'privilege_level' => 'standard', 'status' => ManagedDatabase::CREATING, 'is_external' => false]);
    app()->call([new CreateDatabase($shop), 'handle']);
    $password = (string) $shop->fresh()->db_password;
    $sql = fn(string $query): string => $root('mysql --protocol=socket -NB -D ' . escapeshellarg($name) . ' -e ' . escapeshellarg($query) . ' 2>&1 | tail -3');
    $seen = fn(): string => $root('MYSQL_PWD=' . escapeshellarg($password) . " mysql --protocol=tcp -h 127.0.0.1 -u {$name} -NB -D {$name} -e 'SELECT GROUP_CONCAT(note ORDER BY id) FROM kept' 2>&1 | tail -1");
    $settings = fn(): string => $root("mysql --protocol=socket -NB -e 'SELECT @@max_connections, @@bind_address' 2>&1 | tail -1");
    $sql("CREATE TABLE kept (id INT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(100)); INSERT INTO kept (note) VALUES ('before');");
    app(EngineWatch::class)->check(app(SSHConnectionManager::class)->fresh($server->fresh()));
    $engine = DatabaseEngine::of($server, DatabaseType::Mysql);
    $before = $settings();
    $say("runs {$engine->version}, settings {$before}, the app sees {$seen()}");
    expect(MysqlVersions::newerThan($server, $engine->version))->toBe([804]);

    $change = function (int $from, int $to, bool $back, string $ends = 'done') use ($engine, $owner, $say): void {
        expect(EngineUpgrade::claim($engine->refresh(), $from, $to, $back, (string) $owner->id))->toBeTrue();
        $began = microtime(true);
        ChangeEngineVersion::dispatchSync($engine->refresh(), $from, $to, $back, []);
        $engine->refresh();
        $say(sprintf('%s in %.1f s: %s, %s %s', $back ? 'went back' : 'upgraded', microtime(true) - $began, $engine->version, json_encode($engine->upgrade['steps'] ?? []), $engine->upgrade['error'] ?? ''));
        expect($engine->upgrade['state'])->toBe($ends, (string) ($engine->upgrade['error'] ?? ''));
    };

    $root('mount --bind /var/lib/mysql /var/lib/mysql');
    $refused = rescue(fn() => app(MysqlUpgrade::class)->prepare(app(SSHConnectionManager::class)->fresh($server->fresh()), 800, 804), fn(Throwable $e): string => $e->getMessage(), false);
    $root('umount -l /var/lib/mysql');
    $say("with its data on a disk of its own: {$refused}");
    expect($refused)->toContain('on a disk of its own');

    $root('dnf -y -q install python3-dnf-plugin-versionlock > /dev/null 2>&1; dnf -q versionlock add ' . MysqlVersions::PACKAGES);
    $change(800, 804, false, 'failed');
    $root('dnf -q versionlock delete ' . MysqlVersions::PACKAGES);
    expect($engine->upgrade['error'])->toContain('stayed on 8.0.')->and($engine->version)->toStartWith('8.0.')->and($seen())->toBe('before')
        ->and($root('ls -d /var/lib/mysql-upgrade-* 2>/dev/null | wc -l'))->toBe('0');

    $change(800, 804, false);
    $say("after the upgrade: settings {$settings()}, the app sees {$seen()}");
    expect($engine->version)->toStartWith('8.4.')->and($seen())->toBe('before')->and($settings())->toBe($before);
    $sql("INSERT INTO kept (note) VALUES ('after the upgrade')");

    $change(804, 800, true);
    $say("after going back: settings {$settings()}, the app sees {$seen()}");
    expect($engine->version)->toStartWith('8.0.')->and($seen())->toBe('before')->and($settings())->toBe($before);

    app()->call([new RemoveOldEngine($engine->refresh()), 'handle']);
    expect($root('ls -d /var/lib/mysql-upgrade-* 2>/dev/null | wc -l'))->toBe('0')->and($engine->refresh()->upgrade['kept'] ?? null)->toBeNull()
        ->and($root('ausearch --input-logs -m avc -c mysqld < /dev/null 2>/dev/null | grep -c denied || true'))->toBe('0');
});
