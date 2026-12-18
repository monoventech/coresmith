<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\BackupDatabase;
use App\Jobs\ChangeEngineVersion;
use App\Jobs\CreateDatabase;
use App\Jobs\GoBackInTime;
use App\Jobs\RemoveOldEngine;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineUpgrade;
use App\Services\Database\EngineWatch;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\MysqlHistory;
use App\Services\Database\MysqlOracle;
use App\Services\Database\MysqlUpgrade;
use App\Services\Database\MysqlVersions;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('CORESMITH_LIVE_MYSQL_UPGRADE') === false) {
        $this->markTestSkipped('No live server configured. Set CORESMITH_LIVE_MYSQL_UPGRADE as "SSH port|os name|os version" for a fresh Rocky or Alma 9 machine, or Ubuntu 22.04 or 24.04 on x86_64, plus CORESMITH_LIVE_DB_SSH_USER and CORESMITH_LIVE_DB_SSH_KEY.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
    Notification::fake();
    Queue::fake([BackupDatabase::class]);
});

/**
 * @return array{0: Server, 1: User, 2: Closure, 3: Closure}
 */
function mysqlUpgradeLiveServer(): array
{
    [$port, $os, $version] = explode('|', (string) getenv('CORESMITH_LIVE_MYSQL_UPGRADE'));
    $team = Team::factory()->create(['slug' => 'live-' . Str::lower(Str::random(5))]);
    $owner = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $server = Server::factory()->for($team)->active()->create(['name' => 'db-01', 'ip_address' => '127.0.0.1', 'ssh_port' => (int) $port, 'ssh_user' => (string) getenv('CORESMITH_LIVE_DB_SSH_USER'), 'ssh_private_key' => (string) file_get_contents((string) getenv('CORESMITH_LIVE_DB_SSH_KEY')), 'host_key_fingerprint' => null, 'os_name' => $os, 'os_version' => $version, 'meta' => ['memory_mb' => 2048]]);
    $say = fn(string $line) => fwrite(STDERR, "  {$line}\n");
    $root = fn(string $command): string => trim(app(SSHConnectionManager::class)->fresh($server->fresh())->execute('bash -c ' . escapeshellarg("cd /; {$command}"), sudo: true, timeout: 600)->output);
    $root('command -v mysql || true') === '' || $server->forceFill(['meta' => [...$server->meta, 'installed_databases' => ['mysql']]])->save();

    return [$server, $owner, $say, $root];
}

function mysqlUpgradeLiveDenials(Server $server): string
{
    return $server->os_name === 'ubuntu'
        ? "journalctl -k -b --no-pager 2> /dev/null | grep 'apparmor=\"DENIED\"' | grep mysqld | tail -n 3 || true"
        : 'ausearch --input-logs -m avc -c mysqld < /dev/null 2>/dev/null | grep denied | tail -n 3 || true';
}

test('MySQL on a real Rocky or Alma 9 or Ubuntu server goes up to 8.4 and back to 8.0, keeping its data, its user and its settings', function () {
    [$server, $owner, $say, $root] = mysqlUpgradeLiveServer();
    $ubuntu = $server->os_name === 'ubuntu';
    $held = 'mysql-server mysql-server-8.0 mysql-server-core-8.0 mysql-common';
    $oracle = fn(): string => $root("dpkg-query -W -f '\${db:Status-Abbrev} \${Version}\\n' 2> /dev/null | awk 'substr(\$1, 2, 1) == \"i\" && \$2 ~ /-1ubuntu2[0-9][.]04\$/' | wc -l");
    $defaults = fn(): string => $root("my_print_defaults --mysqld | grep -vE '^--(loose-)?(mysqlx-)?bind-address=127.0.0.1\$' | sort -u");
    $made = fn(): string => $root("mysql --protocol=socket -NBe 'SELECT @@version_comment'");
    $repository = fn(): string => $ubuntu ? $root('ls /etc/apt/sources.list.d/coresmith-mysql.list /etc/apt/preferences.d/coresmith-mysql* /usr/share/keyrings/coresmith-mysql.asc /etc/apt/apt.conf.d/52coresmith-mysql /var/lib/apt/lists/repo.mysql.com_* 2> /dev/null | wc -l') : '0';
    $team = $server->team;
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
    $read = $defaults();
    $say("runs {$engine->version} ({$made()}), settings {$before}, the app sees {$seen()}");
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

    $root($ubuntu ? "apt-mark hold {$held} > /dev/null" : 'dnf -y -q install python3-dnf-plugin-versionlock > /dev/null 2>&1; dnf -q versionlock add ' . MysqlVersions::PACKAGES);
    $change(800, 804, false, 'failed');
    $root($ubuntu ? "apt-mark unhold {$held} > /dev/null" : 'dnf -q versionlock delete ' . MysqlVersions::PACKAGES);
    expect($engine->upgrade['error'])->toContain('stayed on 8.0.')->and($engine->version)->toStartWith('8.0.')->and($seen())->toBe('before')
        ->and($root('ls -d /var/lib/mysql-upgrade-* 2>/dev/null | wc -l'))->toBe('0')->and($repository())->toBe('0');

    $change(800, 804, false);
    $say("after the upgrade: {$made()}, settings {$settings()}, the app sees {$seen()}");
    expect($engine->version)->toStartWith('8.4.')->and($seen())->toBe('before')->and($settings())->toBe($before)->and($defaults())->toBe($read)
        ->and($ubuntu ? [$oracle(), str_contains($made(), 'Community')] : ['8', true])->toBe(['8', true]);
    $sql("INSERT INTO kept (note) VALUES ('after the upgrade')");

    $change(804, 800, true);
    $say("after going back: {$made()}, settings {$settings()}, the app sees {$seen()}");
    expect($engine->version)->toStartWith('8.0.')->and($seen())->toBe('before')->and($settings())->toBe($before)->and($defaults())->toBe($read)
        ->and($ubuntu ? $oracle() : '0')->toBe('0')->and($repository())->toBe('0');

    app()->call([new RemoveOldEngine($engine->refresh()), 'handle']);
    expect($root('ls -d /var/lib/mysql-upgrade-* 2>/dev/null | wc -l'))->toBe('0')->and($engine->refresh()->upgrade['kept'] ?? null)->toBeNull()
        ->and($root(mysqlUpgradeLiveDenials($server)))->toBe('');
});

test('a minute from before the upgrade comes back on 8.4, rebuilt from the copy and the log 8.0 kept, here and on another server', function () {
    $bucket = getenv('CORESMITH_LIVE_MYSQL_UPGRADE_BUCKET');

    if ($bucket === false) {
        $this->markTestSkipped('Set CORESMITH_LIVE_MYSQL_UPGRADE_BUCKET as "S3 endpoint|bucket|key|secret" as well. The endpoint has to work from here and from the server. CORESMITH_LIVE_MYSQL_UPGRADE_ON ("SSH port|os name|os version") adds a second server with MySQL 8.4.');
    }

    [$endpoint, $bucketName, $key, $secret] = explode('|', $bucket);
    [$server, $owner, $say, $root] = mysqlUpgradeLiveServer();
    Http::allowStrayRequests();
    BackupDestination::factory()->create(['team_id' => $server->team_id, 'endpoint' => $endpoint, 'region' => 'us-east-1', 'bucket' => $bucketName, 'prefix' => 'live-' . Str::lower(Str::random(6)), 'path_style' => true, 'access_key_id' => $key, 'secret_access_key' => $secret]);
    $name = 'live_minute_' . Str::lower(Str::random(5));
    $make = fn(Server $on, string $made, array $more = []): ManagedDatabase => ManagedDatabase::factory()->for($on)->for($server->team)->create(['type' => DatabaseType::Mysql, 'name' => $made, 'db_user' => $made, 'db_password' => DatabaseManager::generatePassword(), 'port' => 3306, 'privilege_level' => 'standard', 'is_external' => false, ...$more]);
    $shop = $make($server, $name, ['status' => ManagedDatabase::CREATING]);
    app()->call([new CreateDatabase($shop), 'handle']);
    $sql = fn(string $query, ?string $on = null, ?Closure $as = null): string => ($as ?? $root)('mysql --protocol=socket -NB -D ' . escapeshellarg($on ?? $name) . ' -e ' . escapeshellarg($query) . ' 2>&1 | tail -3');
    $histories = app(DatabaseHistories::class);
    $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Mysql, 'state' => DatabaseHistory::STARTING]);
    $engine = null;
    $made = [];
    $until = function (?CarbonImmutable $moment) use ($histories, $history, $server, $root): DatabaseHistoryCopy {
        for ($check = 0; $check < 60; $check++) {
            $histories->keep(app(SSHConnectionManager::class)->for($server->fresh()), $history->refresh());
            $copy = $moment === null ? $history->usable()->orderBy('taken_at')->first() : $histories->copyFor($history, $moment);

            if ($copy !== null) {
                return $copy;
            }

            sleep(3);
        }

        $copies = json_encode($history->copies()->get()->map->only(['state', 'error', 'major', 'taken_at', 'covers_until'])->all());
        $there = $root('ls -la /var/coresmith/history-mysql 2>&1 | tail -20; for file in said gap at; do [ ! -e "/var/coresmith/history-mysql/$file" ] || echo "$file: $(tail -c 400 "/var/coresmith/history-mysql/$file")"; done; systemctl list-units --all --no-legend "coresmith-history*" 2>&1 | head -5');

        throw new RuntimeException('Nothing covers ' . ($moment ?? 'anything') . ': ' . ($history->refresh()->error ?? 'no error') . " in state {$history->state}, copies {$copies}\n{$there}");
    };

    try {
        $sql("CREATE TABLE kept (id INT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(100)); INSERT INTO kept (note) VALUES ('before the copy'); CREATE USER 'old_style'@'localhost' IDENTIFIED WITH mysql_native_password BY 'Old-Style-1'");
        $histories->begin(app(SSHConnectionManager::class)->for($server), $history);
        expect($history->refresh()->state)->toBe(DatabaseHistory::ON, (string) $history->error);
        $until(null);
        $sql("ALTER USER 'old_style'@'localhost' IDENTIFIED WITH mysql_native_password BY 'Old-Style-2'; ALTER TABLE kept ADD COLUMN b INT DEFAULT 3; CREATE TABLE late (a INT); INSERT INTO late VALUES (1); INSERT INTO kept (note) VALUES ('just before')");
        sleep(2);
        $moment = CarbonImmutable::now()->setMicrosecond(0);
        sleep(2);
        $sql("INSERT INTO kept (note) VALUES ('too late')");
        $found = $until($moment);
        expect($found->major)->toBe(800);

        app(EngineWatch::class)->check(app(SSHConnectionManager::class)->fresh($server->fresh()));
        $engine = DatabaseEngine::of($server, DatabaseType::Mysql);
        expect(EngineUpgrade::claim($engine, 800, 804, false, (string) $owner->id))->toBeTrue();
        ChangeEngineVersion::dispatchSync($engine->refresh(), 800, 804, false, []);
        $say("upgraded to {$engine->refresh()->version}; the minute's copy was kept by " . MysqlVersions::label($found->major));
        expect($engine->upgrade['state'])->toBe('done', (string) ($engine->upgrade['error'] ?? ''))->and($engine->version)->toStartWith('8.4.');

        $places = [[$server, $root]];
        $elsewhere = getenv('CORESMITH_LIVE_MYSQL_UPGRADE_ON');

        if ($elsewhere !== false) {
            [$port, $os, $version] = explode('|', $elsewhere);
            $second = Server::factory()->for($server->team)->active()->create([...$server->only(['ip_address', 'ssh_user', 'ssh_private_key']), 'host_key_fingerprint' => null, 'name' => 'db-02', 'ssh_port' => (int) $port, 'os_name' => $os, 'os_version' => $version, 'meta' => ['memory_mb' => 2048]]);
            $there = fn(string $command): string => trim(app(SSHConnectionManager::class)->fresh($second->fresh())->execute('bash -c ' . escapeshellarg("cd /; {$command}"), sudo: true, timeout: 600)->output);
            $places[] = [$second, $there];
        }

        foreach ($places as [$on, $as]) {
            $back = $made[] = $make($on, "{$name}_" . $on->name[4], ['status' => ManagedDatabase::READY, 'restore' => ['copy_of' => $name, 'back' => true]]);
            $began = microtime(true);
            app()->call([new GoBackInTime($back, $found->id, $moment->format('YmdHis'), ''), 'handle']);
            $restore = $back->fresh()->restore;
            $rows = $sql('SELECT CONCAT_WS(\' \', GROUP_CONCAT(note ORDER BY id), MAX(b), (SELECT COUNT(*) FROM late)) FROM kept', $back->name, $as);
            $say(sprintf('rebuilt on %s (MySQL %s) in %.1f s: %s', $on->name, $as("mysql --protocol=socket -NBe 'SELECT VERSION()'"), microtime(true) - $began, $rows));

            expect($restore['state'])->toBe('done', (string) ($restore['error'] ?? ''))
                ->and($rows)->toBe('before the copy,just before 3 1')
                ->and($as(mysqlUpgradeLiveDenials($on)))->toBe('');
        }
    } finally {
        $connection = app(SSHConnectionManager::class)->for($server->fresh());
        rescue(fn() => app(MysqlHistory::class)->turnOff($connection), report: false);
        rescue(fn() => $histories->end($history->refresh()), report: false);

        foreach ([$shop, ...$made] as $database) {
            rescue(fn() => app(DatabaseManager::class)->drop(app(SSHConnectionManager::class)->for($database->fresh()->server), $database->fresh()), report: false);
        }

        rescue(fn() => $root("mysql --protocol=socket -e \"DROP USER IF EXISTS 'old_style'@'localhost'\""), report: false);

        if ($engine !== null && str_starts_with((string) $engine->refresh()->version, '8.4.') && EngineUpgrade::claim($engine, 804, 800, true, (string) $owner->id)) {
            ChangeEngineVersion::dispatchSync($engine->refresh(), 804, 800, true, []);
            $say("went back to {$engine->refresh()->version} for the next run");
        }
    }
});

test("a fresh Ubuntu server asked for MySQL 8.4 gets Oracle's, kept to this machine from its first start", function () {
    [$server, $owner, $say, $root] = mysqlUpgradeLiveServer();

    if ($server->os_name !== 'ubuntu') {
        $this->markTestSkipped("Oracle's repository is for Ubuntu 22.04 and 24.04.");
    }

    expect($root('command -v mysqld || true'))->toBe('', 'This test needs a machine without MySQL.');
    $name = 'live_fresh_' . Str::lower(Str::random(5));
    $shop = ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Mysql, 'name' => $name, 'db_user' => $name, 'db_password' => Str::random(24), 'port' => 3306, 'privilege_level' => 'standard', 'status' => ManagedDatabase::CREATING, 'is_external' => false]);
    DatabaseEngine::startOn($server, 804, DatabaseType::Mysql);

    try {
        app()->call([new CreateDatabase($shop), 'handle']);
        $runs = $root("mysql --protocol=socket -NBe 'SELECT VERSION(), @@version_comment, @@bind_address'");
        $listens = $root("ss -ltnH '( sport = :3306 or sport = :33060 )' | awk '{ print \$4 }' | sort | paste -sd ' ' -");
        $bound = $root("grep -o \"Bind-address: '[^']*'\" /var/log/mysql/error.log | sort -u | paste -sd ' ' -");
        $say("a fresh server got {$runs}, listening on {$listens}, logged {$bound}");

        expect($shop->fresh()->status)->toBe(ManagedDatabase::READY)
            ->and($runs)->toStartWith('8.4.')->toContain('Community')->toContain('127.0.0.1')
            ->and($listens)->toBe('127.0.0.1:3306 127.0.0.1:33060')
            ->and($bound)->toBe("Bind-address: '127.0.0.1'")
            ->and($root("dpkg-query -W -f '\${db:Status-Abbrev}' libmysqlclient24 2> /dev/null | cut -c2"))->not->toBe('i')
            ->and($root(mysqlUpgradeLiveDenials($server)))->toBe('');
    } finally {
        $root('systemctl stop mysql 2> /dev/null; DEBIAN_FRONTEND=noninteractive apt-get purge -y -q mysql-server mysql-client mysql-common mysql-community-server mysql-community-server-core mysql-community-client mysql-community-client-core mysql-community-client-plugins > /dev/null 2>&1; rm -rf /var/lib/mysql /var/log/mysql /etc/mysql/mysql.conf.d /etc/mysql/debian.cnf /etc/mysql/conf.d/coresmith-*.cnf; true');
        $root(MysqlOracle::clear());
    }
});
