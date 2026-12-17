<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\PrivilegeLevel;
use App\Exceptions\BackupNotFoundException;
use App\Exceptions\ExtensionRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Exceptions\UnsafeNameException;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\MysqlDriver;
use App\Services\Database\PostgresDriver;
use App\Services\Database\PostgresExtensions;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

function databaseManager(): DatabaseManager
{
    return new DatabaseManager(new MysqlDriver, new PostgresDriver);
}

function databaseConnection(FakeSSHTransport $transport, string $os = 'ubuntu'): SSHConnection
{
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => $os]);

    return (new SSHConnection($server, $transport))->connect();
}

test('a database name carrying sql metacharacters is refused', function (string $name) {
    (new MysqlDriver)->createDatabase($name);
})->with([
    'app`; DROP DATABASE mysql; --',
    "app'; DROP DATABASE mysql; --",
    'app` UNION SELECT',
    'app; rm -rf /',
    'app-with-hyphen',
    'app name',
    '',
])->throws(UnsafeNameException::class);

test('a database user carrying sql metacharacters is refused', function () {
    (new MysqlDriver)->createUser("evil'@'%' IDENTIFIED BY 'x'; GRANT ALL ON *.* TO 'evil", 'secret');
})->throws(UnsafeNameException::class);

test('a postgres identifier carrying a double quote is refused', function () {
    (new PostgresDriver)->createDatabase('app" ; DROP DATABASE postgres; --', 'owner');
})->throws(UnsafeNameException::class);

test('a password containing a quote cannot break out of the sql literal', function () {
    $sql = (new MysqlDriver)->createUser('app_user', "pa'ss\\word");

    expect($sql)->toContain("pa\\'ss")->and($sql)->not->toContain("BY 'pa'ss");
});

test('a postgres password quote is doubled rather than escaped', function () {
    expect((new PostgresDriver)->createUser('app_user', "pa'ss"))->toContain("'pa''ss'");
});

test('standard grants exclude every administrative privilege', function (string $forbidden) {
    $sql = (new MysqlDriver)->grant('app_db', 'app_user', PrivilegeLevel::Standard);

    expect($sql)->not->toContain($forbidden);
})->with(['GRANT OPTION', 'SUPER', 'FILE', 'PROCESS', 'CREATE USER', 'RELOAD', 'SHUTDOWN', 'ALL PRIVILEGES']);

test('grants are scoped to the apps own database only', function () {
    $sql = (new MysqlDriver)->grant('app_db', 'app_user', PrivilegeLevel::Standard);

    expect($sql)->toContain('ON `app\\_db`.*')
        ->and($sql)->not->toContain('ON *.*')
        ->and($sql)->toContain("TO 'app_user'@'localhost'");
});

test('extended adds view and routine privileges to standard', function () {
    $extended = (new MysqlDriver)->grant('app_db', 'app_user', PrivilegeLevel::Extended);

    expect($extended)->toContain('CREATE VIEW')->and($extended)->toContain('CREATE ROUTINE');
});

test('even full privileges withhold grant option and super', function () {
    $full = (new MysqlDriver)->grant('app_db', 'app_user', PrivilegeLevel::Full);

    expect($full)->not->toContain('GRANT OPTION')->and($full)->not->toContain('SUPER');
});

test('a postgres role cannot create databases, roles or superusers', function () {
    $sql = (new PostgresDriver)->createUser('app_user', 'secret');

    expect($sql)->toContain('NOSUPERUSER')
        ->and($sql)->toContain('NOCREATEDB')
        ->and($sql)->toContain('NOCREATEROLE');
});

test('generated passwords are long', function () {
    expect(strlen(DatabaseManager::generatePassword()))->toBe(32);
});

test('generated passwords differ every time', function () {
    expect(DatabaseManager::generatePassword())->not->toBe(DatabaseManager::generatePassword());
});

test('creating a mysql database makes the db, the user and the grant', function () {
    $transport = new FakeSSHTransport;
    $database = ManagedDatabase::factory()->create([
        'type' => DatabaseType::Mysql,
        'name' => 'app_db',
        'db_user' => 'app_user',
        'privilege_level' => 'standard',
    ]);

    databaseManager()->create(databaseConnection($transport), $database, 'secret-password');

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain('CREATE DATABASE IF NOT EXISTS `app_db`')
        ->and(implode("\n", array_column($transport->sent(), 1)))->toContain('CREATE USER IF NOT EXISTS')
        ->and($commands)->toContain('GRANT SELECT, INSERT')
        ->and((new MysqlDriver)->createUser('app_user', 'x'))->toContain("'app_user'@'localhost'");
});

test('a MySQL or PostgreSQL server binds to loopback only', function (DatabaseType $type, string $expected) {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);

    databaseManager()->ensureServerInstalled(databaseConnection($transport), $type);

    expect(implode("\n", $transport->commands()))->toContain($expected);
})->with([
    [DatabaseType::Mysql, 'bind-address = 127.0.0.1'],
    [DatabaseType::Postgresql, "listen_addresses = '127.0.0.1'"],
]);

function databaseBindRun(string $command, array $environment): array
{
    $directory = sys_get_temp_dir() . '/coresmith bind ' . Str::random(12);
    File::ensureDirectoryExists("{$directory}/conf");

    try {
        foreach ([
            'sudo' => 'echo "sudo $*" >> "$LOG"; if [ "$1" = -u ]; then shift 2; fi; exec "$@"',
            'psql' => 'if [ "$1" = -Atc ] && [ "$2" = "SHOW listen_addresses" ]; then cat "$STATE"; else echo "psql $*" >> "$LOG"; fi',
            'mysql' => 'if [ "$2" = -NBe ] && [ "$3" = "SELECT @@bind_address" ]; then cat "$STATE"; else echo "mysql $*" >> "$LOG"; fi',
            'systemctl' => 'echo "systemctl $*" >> "$LOG"; if [ -z "$OVERRIDDEN" ]; then echo 127.0.0.1 > "$STATE"; fi',
        ] as $name => $body) {
            File::put("{$directory}/{$name}", "#!/bin/bash\n{$body}\n");
            chmod("{$directory}/{$name}", 0755);
        }

        File::put("{$directory}/state", $environment['LISTENING'] . "\n");
        $command = str_replace(['/etc/mysql/conf.d', '/etc/my.cnf.d'], "{$directory}/conf", $command);
        $process = new Process(['bash', '-c', 'bash -c ' . escapeshellarg($command)], null, ['PATH' => "{$directory}:" . getenv('PATH'), 'LOG' => "{$directory}/log", 'STATE' => "{$directory}/state", 'OVERRIDDEN' => $environment['OVERRIDDEN'] ?? '']);
        $process->run();

        return [
            'ok' => $process->isSuccessful(),
            'error' => $process->getErrorOutput(),
            'log' => File::exists("{$directory}/log") ? File::get("{$directory}/log") : '',
            'file' => File::exists("{$directory}/conf/coresmith-bind.cnf") ? File::get("{$directory}/conf/coresmith-bind.cnf") : null,
        ];
    } finally {
        File::deleteDirectory($directory);
    }
}

test('PostgreSQL restarts to bind to loopback only while it listens somewhere else', function (string $listening, bool $restarts) {
    $run = databaseBindRun((new PostgresDriver)->bindToLoopback(), ['LISTENING' => $listening]);

    expect($run['ok'])->toBeTrue($run['error'])
        ->and(str_contains($run['log'], 'sudo -u postgres psql -Atc SHOW listen_addresses'))->toBeTrue()
        ->and(str_contains($run['log'], "psql -c ALTER SYSTEM SET listen_addresses = '127.0.0.1';"))->toBe($restarts)
        ->and(str_contains($run['log'], 'systemctl restart postgresql'))->toBe($restarts);
})->with([
    'already on loopback' => ['127.0.0.1', false],
    'on localhost' => ['localhost', true],
    'on every address' => ['*', true],
]);

test('MySQL writes its loopback file and restarts only while it listens somewhere else, on every layout', function (string $unit, string $listening, bool $restarts) {
    $run = databaseBindRun((new MysqlDriver)->bindToLoopback($unit), ['LISTENING' => $listening]);

    expect($run['ok'])->toBeTrue($run['error'])
        ->and(str_contains($run['log'], "systemctl restart {$unit}\n"))->toBe($restarts)
        ->and($run['file'])->toBe($restarts ? "[mysqld]\nbind-address = 127.0.0.1\nloose-mysqlx-bind-address = 127.0.0.1\n" : null);
})->with([
    'Debian, already on loopback' => ['mysql', '127.0.0.1', false],
    'Debian, on every address' => ['mysql', '*', true],
    'Debian, on 0.0.0.0' => ['mysql', '0.0.0.0', true],
    'Debian, on two addresses' => ['mysql', '127.0.0.1,::1', true],
    'Red Hat, already on loopback' => ['mysqld', '127.0.0.1', false],
    'Red Hat, on every address' => ['mysqld', '*', true],
    'Amazon, on every address' => ['mariadb', '*', true],
]);

test('MySQL refuses to carry on when another setting keeps it off loopback after the restart', function () {
    $run = databaseBindRun((new MysqlDriver)->bindToLoopback(), ['LISTENING' => '*', 'OVERRIDDEN' => '1']);

    expect($run['ok'])->toBeFalse()
        ->and($run['error'])->toContain("MySQL still doesn't listen on 127.0.0.1 only: a setting elsewhere overrides the bind-address in")
        ->and($run['log'])->toContain('systemctl restart mysql');
});

function databaseLockRun(array $environment): array
{
    $directory = sys_get_temp_dir() . '/coresmith lock ' . Str::random(12);
    File::ensureDirectoryExists($directory);

    try {
        foreach ([
            'mysql' => 'if [ "$2 $3" = "-NBe $OPEN_ROOT" ]; then echo "$OPEN"; elif [ "$2 $3" = "-NBe $SOCKET_PLUGIN" ]; then echo "$LOADED"; elif [ "$2" = -e ]; then echo "mysql $*" >> "$LOG"; [ -z "$REFUSE" ]; else echo "unexpected mysql $*" >> "$LOG"; exit 1; fi',
        ] as $name => $body) {
            File::put("{$directory}/{$name}", "#!/bin/bash\n{$body}\n");
            chmod("{$directory}/{$name}", 0755);
        }

        $process = new Process(['bash', '-c', (new MysqlDriver)->lockRoot()], null, ['PATH' => "{$directory}:" . getenv('PATH'), 'LOG' => "{$directory}/log", 'OPEN_ROOT' => MysqlDriver::OPEN_ROOT, 'SOCKET_PLUGIN' => MysqlDriver::SOCKET_PLUGIN, 'OPEN' => '0', 'LOADED' => '0', 'REFUSE' => '', ...$environment]);
        $process->run();

        return ['ok' => $process->isSuccessful(), 'log' => File::exists("{$directory}/log") ? File::get("{$directory}/log") : ''];
    } finally {
        File::deleteDirectory($directory);
    }
}

test('a MySQL root without a password is locked to the server\'s root user', function (array $environment, string $log) {
    $run = databaseLockRun($environment);

    expect($run['ok'])->toBeTrue()
        ->and($run['log'])->toBe($log);
})->with([
    'open, without the plugin' => [['OPEN' => '1'], "mysql --protocol=socket -e INSTALL PLUGIN auth_socket SONAME 'auth_socket.so'\nmysql --protocol=socket -e ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket\n"],
    'open, with the plugin loaded' => [['OPEN' => '1', 'LOADED' => '1'], "mysql --protocol=socket -e ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket\n"],
    'already closed' => [[], ''],
]);

test('a MySQL root that cannot be locked, or a MySQL that does not answer, stops the setup', function (array $environment) {
    expect(databaseLockRun($environment)['ok'])->toBeFalse();
})->with([
    'the lock is refused' => [['OPEN' => '1', 'LOADED' => '1', 'REFUSE' => '1']],
    'MySQL does not answer' => [['OPEN' => '', 'LOADED' => '', 'REFUSE' => '1']],
]);

test('MySQL root is locked after the server starts and before it binds, on Debian and Red Hat layouts, and PostgreSQL has no root to lock', function (string $os, DatabaseType $type, bool $locks) {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);

    databaseManager()->ensureServerInstalled(databaseConnection($transport, $os), $type);

    $commands = collect($transport->commands());
    $lock = $commands->search(fn(string $command): bool => str_contains($command, 'mysql.user'));
    $bind = $commands->search(fn(string $command): bool => str_contains($command, 'coresmith-bind.cnf') || str_contains($command, 'listen_addresses'));
    $start = $commands->search(fn(string $command): bool => str_contains($command, 'enable --now'));

    expect($lock !== false)->toBe($locks)
        ->and($bind)->not->toBeFalse();

    if ($locks) {
        expect($lock)->toBeLessThan($bind);
    }

    if ($locks && $start !== false) {
        expect($start)->toBeLessThan($lock);
    }
})->with([
    'MySQL on Ubuntu' => ['ubuntu', DatabaseType::Mysql, true],
    'MySQL on Rocky Linux' => ['rocky', DatabaseType::Mysql, true],
    'PostgreSQL on Rocky Linux' => ['rocky', DatabaseType::Postgresql, false],
]);

test('on a Red Hat family server a new database server is started and bound the way that system lays it out', function (string $os, DatabaseType $type, array $starts, string $binds, string $debianOnly) {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);

    databaseManager()->ensureServerInstalled(databaseConnection($transport, $os), $type);

    $commands = $transport->commands();
    $install = collect($commands)->search(fn(string $command): bool => str_contains($command, 'dnf install -y'));
    $start = collect($commands)->search(fn(string $command): bool => collect($starts)->every(fn(string $part): bool => str_contains($command, $part)));
    $bind = collect($commands)->search(fn(string $command): bool => str_contains($command, $binds));

    expect($install)->not->toBeFalse()
        ->and($start)->not->toBeFalse()
        ->and($bind)->not->toBeFalse()
        ->and($install)->toBeLessThan($start)
        ->and($start)->toBeLessThan($bind)
        ->and(implode("\n", $commands))->not->toContain($debianOnly);
})->with([
    'PostgreSQL on Rocky Linux' => ['rocky', DatabaseType::Postgresql, ['postgresql-setup --initdb', 'systemctl enable --now postgresql', 'SHOW hba_file', 'scram-sha-256'], "listen_addresses = '127.0.0.1'", '/etc/postgresql'],
    'PostgreSQL on Fedora' => ['fedora', DatabaseType::Postgresql, ['postgresql-setup --initdb', 'systemctl enable --now postgresql'], "listen_addresses = '127.0.0.1'", '/etc/postgresql'],
    'MySQL on AlmaLinux' => ['almalinux', DatabaseType::Mysql, ['systemctl enable --now mysqld'], "'/etc/my.cnf.d/coresmith-bind.cnf' && systemctl restart mysqld", '/etc/mysql/conf.d'],
    'MySQL on Amazon Linux' => ['amzn', DatabaseType::Mysql, ['systemctl enable --now mariadb'], "'/etc/my.cnf.d/coresmith-bind.cnf' && systemctl restart mariadb", '/etc/mysql/conf.d'],
    'PostgreSQL on Amazon Linux' => ['amzn', DatabaseType::Postgresql, ['postgresql-setup --initdb', 'systemctl enable --now postgresql'], "listen_addresses = '127.0.0.1'", '/etc/postgresql'],
]);

test('each system gets the database packages it has', function (string $os, string $version, DatabaseType $type, string $package) {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);
    $connection = databaseConnection($transport, $os);
    $connection->server()->forceFill(['os_version' => $version])->save();

    databaseManager()->ensureServerInstalled($connection, $type);

    expect(collect($transport->commands())->contains(fn(string $command): bool => preg_match("/ install -y (--\\S+ )*'{$package}'/", $command) === 1))->toBeTrue(implode("\n", $transport->commands()));
})->with([
    ['ubuntu', '24.04', DatabaseType::Mysql, 'mysql-server'],
    ['debian', '13', DatabaseType::Mysql, 'default-mysql-server'],
    ['debian', '12', DatabaseType::Postgresql, 'postgresql'],
    ['rocky', '9.8', DatabaseType::Mysql, 'mysql-server'],
    ['rocky', '10.3', DatabaseType::Mysql, 'mysql8.4-server'],
    ['almalinux', '10.1', DatabaseType::Postgresql, 'postgresql-server'],
    ['fedora', '44', DatabaseType::Mysql, 'mysql-server'],
    ['amzn', '2023', DatabaseType::Mysql, 'mariadb118-server'],
    ['amzn', '2023', DatabaseType::Postgresql, 'postgresql17-server'],
    ['amzn', '2023', DatabaseType::Postgresql, 'postgresql17-contrib'],
    ['rocky', '9.8', DatabaseType::Postgresql, 'postgresql-contrib'],
]);

test('where Redis comes under another name, it answers to its usual one', function (string $os, string $version, string $package) {
    $transport = (new FakeSSHTransport)->respondTo("rpm -q '{$package}'", '', 1);
    $connection = databaseConnection($transport, $os);
    $connection->server()->forceFill(['os_version' => $version])->save();

    databaseManager()->ensureServerInstalled($connection, DatabaseType::Redis);

    $commands = $transport->commands();

    expect($commands)->toContain("systemctl disable --now {$package}")
        ->and(implode("\n", $commands))->toContain("dnf install -y '{$package}' && for try in")
        ->toContain('ln -s $name-$tool /usr/bin/redis-$tool');
})->with([['amzn', '2023', 'redis6'], ['rocky', '10.3', 'valkey'], ['almalinux', '10.1', 'valkey'], ['rocky', '9.8', 'redis']]);

test('on Debian and Ubuntu the packages start the database server, and MySQL keeps its Debian paths', function (DatabaseType $type) {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);

    databaseManager()->ensureServerInstalled(databaseConnection($transport, 'debian'), $type);

    $commands = implode("\n", $transport->commands());

    expect($commands)->not->toContain('enable --now')
        ->and($commands)->not->toContain('postgresql-setup')
        ->and($commands)->not->toContain('/etc/my.cnf.d');
})->with([DatabaseType::Postgresql, DatabaseType::Mysql]);

test('a Red Hat family PostgreSQL takes password logins over loopback once, and leaves its other rules alone', function () {
    $directory = sys_get_temp_dir() . '/coresmith hba ' . Str::random(12);
    $hba = "{$directory}/pg_hba.conf";
    $rules = implode("\n", [
        'local   all             all                                     peer',
        'host    all             all             127.0.0.1/32            ident',
        'host    all             all             ::1/128                 ident',
        'local   replication     all                                     peer',
        'host    replication     all             127.0.0.1/32            ident',
        'host    replication     all             ::1/128                 ident',
    ]) . "\n";
    File::ensureDirectoryExists($directory);
    File::put($hba, $rules);

    try {
        foreach ([
            'sudo' => 'if [ "$1" = -u ]; then shift 2; fi; exec "$@"',
            'psql' => 'if [ "$1" = -Atc ]; then echo "$HBA"; else echo "psql $*" >> "$LOG"; fi',
        ] as $name => $body) {
            File::put("{$directory}/{$name}", "#!/bin/bash\n{$body}\n");
            chmod("{$directory}/{$name}", 0755);
        }

        $run = function () use ($directory, $hba): Process {
            $process = new Process(['bash', '-c', (new PostgresDriver)->passwordLogins()], null, ['PATH' => "{$directory}:" . getenv('PATH'), 'HBA' => $hba, 'LOG' => "{$directory}/log"]);
            $process->run();

            return $process;
        };

        expect($run()->isSuccessful())->toBeTrue()
            ->and(File::get($hba))->toBe(implode("\n", [
                'local   all             all                                     peer',
                'host    all             all             127.0.0.1/32            scram-sha-256',
                'host    all             all             ::1/128                 scram-sha-256',
                'local   replication     all                                     peer',
                'host    replication     all             127.0.0.1/32            ident',
                'host    replication     all             ::1/128                 ident',
            ]) . "\n")
            ->and(File::get("{$directory}/log"))->toContain("ALTER SYSTEM SET password_encryption = 'scram-sha-256';")
            ->and(File::get("{$directory}/log"))->toContain('SELECT pg_reload_conf();')
            ->and(File::exists("{$hba}.coresmith"))->toBeFalse();

        $log = File::get("{$directory}/log");

        expect($run()->isSuccessful())->toBeTrue()
            ->and(File::get("{$directory}/log"))->toBe($log);
    } finally {
        File::deleteDirectory($directory);
    }
});

test('a database server is only installed when missing, and set up once the server takes commands again', function () {
    $transport = (new FakeSSHTransport)->respondTo('systemctl is-active --quiet', '', 3);

    databaseManager()->ensureServerInstalled(databaseConnection($transport), DatabaseType::Mysql);

    expect($transport->commands()[1])->toContain('dpkg-query')
        ->and($transport->commands()[1])->toContain(' || { ')
        ->and($transport->commands()[1])->toMatch('/apt-get install .+ && for try in \$\(seq 1 40\); do systemctl show --property=Version .+; done; \}$/');
});

test('a backup is compressed and readable only by root', function () {
    $transport = new FakeSSHTransport;
    $database = ManagedDatabase::factory()->create([
        'type' => DatabaseType::Mysql,
        'name' => 'app_db',
    ]);

    $path = databaseManager()->backup(databaseConnection($transport), $database, '20260730120000');

    $commands = implode("\n", $transport->commands());

    expect($path)->toBe('/var/coresmith/backups/app_db/app_db-20260730120000.sql.gz')
        ->and($commands)->toContain('mysqldump --loose-set-gtid-purged=OFF --single-transaction')
        ->and($commands)->toContain('gzip')
        ->and($commands)->toContain('chmod 600');
});

test('a dump waits its turn, stops short of filling the disk past 85%, and one that failed or was cut off leaves no file', function (string $disk, string $dump, int $lock, int $exit, bool $kept) {
    $root = sys_get_temp_dir() . '/coresmith dump ' . Str::random(12);
    File::ensureDirectoryExists("{$root}/bin");
    File::ensureDirectoryExists("{$root}/backups/shop");
    File::put("{$root}/bin/df", "#!/bin/sh\nprintf 'Filesystem 1-blocks Used Available Capacity Mounted\\n/dev/vda1 {$disk} 0%% /\\n'\n");
    File::put("{$root}/bin/flock", "#!/bin/sh\nexit {$lock}\n");
    chmod("{$root}/bin/df", 0755);
    chmod("{$root}/bin/flock", 0755);

    try {
        $transport = new FakeSSHTransport;
        $database = ManagedDatabase::factory()->create(['type' => DatabaseType::Postgresql, 'name' => 'shop']);
        databaseManager()->backup(databaseConnection($transport), $database, '20261215023000');
        $script = collect($transport->commands())->first(fn(string $command): bool => str_starts_with($command, 'set -o pipefail'));
        $script = str_replace([DatabaseManager::BACKUP_ROOT, "sudo -u postgres pg_dump --no-owner --no-acl 'shop'"], ["{$root}/backups", str_replace('{root}', $root, $dump)], (string) $script);
        File::put("{$root}/backups/shop/shop-20261214023000.sql.gz.part", 'cut off');

        $process = new Process(['bash', '-c', $script], null, ['PATH' => "{$root}/bin:" . getenv('PATH')]);
        $process->run();

        expect($process->getExitCode())->toBe($exit)
            ->and(file_exists("{$root}/backups/shop/shop-20261215023000.sql.gz"))->toBe($kept)
            ->and(str_contains($process->getErrorOutput(), "shop-20261215023000.sql.gz\n"))->toBeFalse()
            ->and(glob("{$root}/backups/shop/*.part"))->toBe($exit === 76 ? ["{$root}/backups/shop/shop-20261214023000.sql.gz.part"] : [])
            ->and(str_contains($process->getOutput(), 'coresmith-backup-would-fill-disk'))->toBe($exit === 75)
            ->and(str_contains($process->getOutput(), 'coresmith-backup-busy'))->toBe($exit === 76);
    } finally {
        File::deleteDirectory($root);
    }
})->with([
    'room to spare' => ['1000000 100000 900000', 'printf hello', 0, 0, true],
    'the list looks while it runs' => ['1000000 100000 900000', 'ls "{root}/backups/shop" >&2; printf hello', 0, 0, true],
    'a disk of several terabytes' => ['8000000000000 1000000000 7999000000000', 'printf hello', 0, 0, true],
    'a disk already past 85%' => ['1000000 900000 100000', 'printf hello', 0, 75, false],
    'past 85% of what can be used, with space held back for root' => ['1000000 820000 130000', 'printf hello', 0, 75, false],
    'a dump bigger than the room left' => ['1000000 840000 160000', 'head -c 50000 /dev/urandom', 0, 75, false],
    'a dump that failed' => ['1000000 100000 900000', 'false', 0, 1, false],
    'another backup still running on the server' => ['1000000 100000 900000', 'printf hello', 1, 76, false],
]);

function databaseManagerLoads(string $load): string
{
    return "exec 8>'/var/coresmith/backups/.load.lock' && flock -s -w 300 8 && { {$load}; }";
}

function databaseManagerRestoreTransport(): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo('mktemp', "/tmp/tmp.ReStOrE123\n");
}

test('restoring mysql recreates the database as root, then runs the dump as its own user', function () {
    $transport = databaseManagerRestoreTransport();
    $database = ManagedDatabase::factory()->create(['type' => DatabaseType::Mysql, 'name' => 'app_db', 'db_user' => 'app_user', 'db_password' => 'S3cretPassw0rd', 'privilege_level' => PrivilegeLevel::Standard->value]);
    $mysql = new MysqlDriver;

    databaseManager()->restore(databaseConnection($transport), $database, '/var/coresmith/backups/app_db/app_db-20261110023000.sql.gz');

    expect($transport->commands())->toBe([
        "test -f '/var/coresmith/backups/app_db/app_db-20261110023000.sql.gz'",
        'mktemp',
        "chown nobody '/tmp/tmp.ReStOrE123'",
        "mysql --protocol=socket -e 'SET SESSION lock_wait_timeout = 30; DROP DATABASE IF EXISTS `app_db`; CREATE DATABASE `app_db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'",
        "mysql --protocol=socket -NBe 'SELECT @@log_bin AND NOT @@log_bin_trust_function_creators'",
        "mysql --protocol=socket -e 'GRANT ALL PRIVILEGES ON `app\\_db`.* TO '\\''app_user'\\''@'\\''localhost'\\'';'",
        databaseManagerLoads($mysql->restore('app_db', '/var/coresmith/backups/app_db/app_db-20261110023000.sql.gz', '/tmp/tmp.ReStOrE123')),
        $mysql->command($mysql->revokeAll('app_db', 'app_user')),
        $mysql->command($mysql->grant('app_db', 'app_user', PrivilegeLevel::Standard)),
        "rm -f '/tmp/tmp.ReStOrE123'",
    ])
        ->and($transport->uploads())->toBe(['/tmp/tmp.ReStOrE123' => "[client]\nuser=\"app_user\"\npassword=\"S3cretPassw0rd\"\nprotocol=socket\n"]);
});

test('a MySQL dump loads as the database user, without the lines only an administrator may run', function (string $gtids, string $end) {
    $head = "-- MySQL dump 10.13  Distrib 8.0.46\n/*!40101 SET NAMES utf8mb4 */;\n";
    $body = "CREATE TABLE `t` (`a` text);\nINSERT INTO `t` VALUES ('SET @@GLOBAL.GTID_PURGED=1'),('b');\n" . str_repeat("INSERT INTO `t` VALUES ('x');\n", 60);
    $path = tempnam(sys_get_temp_dir(), 'dump');
    file_put_contents($path, gzencode($head . $gtids . $body . $end));
    $command = (new MysqlDriver)->restore('shop', $path, '/tmp/credentials');
    $loaded = new Process(['bash', '-c', Str::before($command, ' | runuser')]);
    $loaded->run();
    unlink($path);

    expect($loaded->isSuccessful())->toBeTrue()->and($loaded->getOutput())->toBe($head . $body)
        ->and($command)->toEndWith(" | runuser -u nobody -- mysql --defaults-file='/tmp/credentials' --binary-mode --local-infile=0 'shop'");
})->with([
    'an ordinary one' => ['', ''],
    'from a MySQL with transaction IDs' => ["SET @@SESSION.SQL_LOG_BIN= 0;\nSET @@GLOBAL.GTID_PURGED=/*!80000 '+'*/ '119b95f2-f959-11f1-895d-525555e88f1c:1-14';\n", "SET @@SESSION.SQL_LOG_BIN = @MYSQLDUMP_TEMP_LOG_BIN;\n"],
    'with the IDs of several servers' => ["SET @@SESSION.SQL_LOG_BIN= 0;\nSET @@GLOBAL.GTID_PURGED=/*!80000 '+'*/ '119b95f2-f959-11f1-895d-525555e88f1c:1-14,\n219b95f2-f959-11f1-895d-525555e88f1c:1-5';\n", "SET @@SESSION.SQL_LOG_BIN = @MYSQLDUMP_TEMP_LOG_BIN;\n"],
]);

test('restoring postgres recreates it owned by its user with its grants and extensions, then runs the dump as that user in one transaction', function () {
    $transport = databaseManagerRestoreTransport();
    $database = ManagedDatabase::factory()->create(['type' => DatabaseType::Postgresql, 'name' => 'app_db', 'db_user' => 'app_user', 'db_password' => 'S3cretPassw0rd', 'port' => 5432, 'extensions' => ['pg_trgm'], 'privilege_level' => PrivilegeLevel::Standard->value]);
    $postgres = new PostgresDriver;
    (new PostgresExtensions)->turnOn(databaseConnection($turnedOn = new FakeSSHTransport), $database, 'pg_trgm');

    databaseManager()->restore(databaseConnection($transport), $database, '/var/coresmith/backups/app_db/app_db-20261110023000.sql.gz');

    expect($transport->commands())->toBe([
        "test -f '/var/coresmith/backups/app_db/app_db-20261110023000.sql.gz'",
        'mktemp',
        "chown nobody '/tmp/tmp.ReStOrE123'",
        $postgres->command($postgres->endSessions('app_db')),
        $postgres->command($postgres->dropDatabase('app_db')),
        $postgres->command($postgres->createDatabase('app_db', 'app_user')),
        $postgres->command($postgres->keepOthersOut('app_db')),
        $postgres->command($postgres->grant('app_db', 'app_user', PrivilegeLevel::Standard), 'app_db'),
        $postgres->asksFor('/var/coresmith/backups/app_db/app_db-20261110023000.sql.gz'),
        ...$turnedOn->commands(),
        databaseManagerLoads($postgres->restore('app_db', 'app_user', 5432, '/var/coresmith/backups/app_db/app_db-20261110023000.sql.gz', '/tmp/tmp.ReStOrE123')),
        "rm -f '/tmp/tmp.ReStOrE123'",
    ])
        ->and($transport->uploads())->toBe(['/tmp/tmp.ReStOrE123' => "127.0.0.1:5432:app_db:app_user:S3cretPassw0rd\n"]);
});

test('where MySQL keeps a binary log, triggers are let in only while the data loads, even when it fails', function (bool $fails) {
    $transport = databaseManagerRestoreTransport()->respondTo('SELECT @@log_bin', "1\n");
    $database = ManagedDatabase::factory()->create(['type' => DatabaseType::Mysql, 'name' => 'app_db', 'db_user' => 'app_user', 'db_password' => 'S3cretPassw0rd']);

    if ($fails) {
        $transport->respondTo('gunzip -c', 'ERROR 1064 (42000) at line 3', 1);
    }

    rescue(fn() => databaseManager()->restore(databaseConnection($transport), $database, '/tmp/app_db.sql.gz'), report: false);

    $steps = array_values(array_filter(array_map(fn(string $command): ?string => match (true) {
        str_contains($command, 'creators = 1') => 'let in',
        str_contains($command, 'gunzip -c') => 'load',
        str_contains($command, 'creators = 0') => 'shut out',
        str_contains($command, 'REVOKE ALL') => 'take back',
        default => null,
    }, $transport->commands())));

    expect($steps)->toBe(['let in', 'load', 'shut out', 'take back']);
})->with([false, true]);

test('extensions go back where the dump had them, and its user finds them there', function () {
    $transport = databaseManagerRestoreTransport()->respondTo('CREATE TABLE|COPY', "CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA extensions;\nCREATE EXTENSION IF NOT EXISTS \"uuid-ossp\" WITH SCHEMA extensions;\nCREATE EXTENSION IF NOT EXISTS postgis WITH SCHEMA geo;\nCREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;\n");
    $database = ManagedDatabase::factory()->create(['type' => DatabaseType::Postgresql, 'name' => 'app_db', 'db_user' => 'app_user', 'db_password' => 'S3cretPassw0rd', 'port' => 5432, 'extensions' => ['vector', 'pg_trgm']]);
    $postgres = new PostgresDriver;

    databaseManager()->restore(databaseConnection($transport), $database, '/tmp/app_db.sql.gz');

    $commands = collect($transport->commands());
    $turnedOn = $commands->filter(fn(string $command): bool => str_contains($command, 'coresmith-extension'))->values();
    $handed = $commands->search($postgres->command($postgres->handOver('app_db', 'app_user', ['extensions', 'geo']), 'app_db'));

    expect($turnedOn)->toHaveCount(2)
        ->and($turnedOn[0])->toEndWith("'SCHEMA \"extensions\"' 'extensions'")
        ->and($turnedOn[1])->toEndWith("'SCHEMA \"public\"' ''")
        ->and($handed)->toBeGreaterThan($commands->search($turnedOn[1]))
        ->and($handed)->toBeLessThan($commands->search(fn(string $command): bool => str_contains($command, "'load'")))
        ->and($postgres->handOver('app_db', 'app_user', ['extensions']))->toContain('SET search_path TO "$user", public, "extensions";');
});

test('an extension that can not be turned on stops a restore only when the dump needs it', function (string $asked, bool $stops) {
    Exceptions::fake();
    $transport = (new FakeSSHTransport)->respondTo('coresmith-extension', "coresmith-extension: absent\n", 3)->respondTo('CREATE TABLE|COPY', $asked)->respondTo('mktemp', "/tmp/tmp.ReStOrE123\n");
    $database = ManagedDatabase::factory()->create(['type' => DatabaseType::Postgresql, 'name' => 'app_db', 'db_user' => 'app_user', 'db_password' => 'S3cretPassw0rd', 'port' => 5432, 'extensions' => ['vector']]);
    $restore = fn() => databaseManager()->restore(databaseConnection($transport), $database, '/tmp/app_db.sql.gz');

    $stops ? expect($restore)->toThrow(ExtensionRefused::class) : $restore();

    expect(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, "'load'")))->toBe(!$stops);
})->with([
    'it needs it' => ["CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public;\n", true],
    'it does not' => ["CREATE EXTENSION IF NOT EXISTS citext WITH SCHEMA public;\n", false],
]);

test('what a dump asks for is read with its place, however it was written', function () {
    expect(PostgresDriver::asked(implode("\n", [
        'CREATE EXTENSION IF NOT EXISTS pg_stat_statements WITH SCHEMA heroku_ext;',
        'CREATE EXTENSION IF NOT EXISTS "uuid-ossp" WITH SCHEMA "extensions";',
        'CREATE EXTENSION hstore;',
        'CREATE EXTENSION citext SCHEMA types;',
        'CREATE EXTENSION IF NOT EXISTS plpgsql WITH SCHEMA pg_catalog;',
        'CREATE EXTENSION IF NOT EXISTS postgis_topology WITH SCHEMA topology;',
        'CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;',
        'CREATE EXTENSION IF NOT EXISTS unaccent WITH SCHEMA information_schema;',
        'CREATE EXTENSION IF NOT EXISTS ltree WITH SCHEMA coresmith_pooler;',
        'CREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA "Robert\'); DROP TABLE x";',
    ])))->toBe(['pg_stat_statements' => 'heroku_ext', 'uuid-ossp' => 'extensions', 'hstore' => null, 'citext' => 'types', 'plpgsql' => null, 'postgis_topology' => null, 'pg_trgm' => null, 'unaccent' => null, 'ltree' => null, 'vector' => null]);
});

test('on a server reached as a sudo user, the credentials file belongs to root, so root can write it in /tmp', function () {
    $transport = (new FakeSSHTransport)->respondTo('coresmith-upload', "/tmp/coresmith-upload.AbCdEfGhIj\n")->respondTo('mktemp', "/tmp/tmp.ReStOrE123\n");
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'ssh_user' => 'deploy']);
    $database = ManagedDatabase::factory()->for($server)->create(['type' => DatabaseType::Mysql, 'name' => 'app_db', 'db_user' => 'app_user', 'db_password' => 'S3cretPassw0rd']);

    databaseManager()->restore((new SSHConnection($server, $transport))->connect(), $database, '/tmp/app_db.sql.gz');

    expect($transport->commands())->toContain('sudo mktemp')
        ->and(collect($transport->commands())->last())->toBe("sudo rm -f '/tmp/tmp.ReStOrE123'");
});

test('a dump never runs through the superuser, or as root', function (DatabaseType $type) {
    $transport = databaseManagerRestoreTransport();
    $database = ManagedDatabase::factory()->create(['type' => $type, 'name' => 'app_db', 'db_user' => 'app_user', 'db_password' => 'S3cretPassw0rd']);

    databaseManager()->restore(databaseConnection($transport), $database, '/tmp/app_db.sql.gz');

    $dump = collect($transport->commands())->last(fn(string $command): bool => str_contains($command, 'gunzip -c'));

    expect($dump)->not->toContain('sudo -u postgres')
        ->and($dump)->not->toContain('mysql --protocol=socket')
        ->and($dump)->toContain(...($type === DatabaseType::Mysql ? ['| runuser -u nobody -- mysql --defaults-file='] : ['| runuser -u nobody -- env PGPASSFILE=', "'app_user' 'app_db'"]));
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

test('the credentials file goes even when the dump fails', function (DatabaseType $type) {
    $transport = databaseManagerRestoreTransport()->respondTo('gunzip -c', 'ERROR 1050 (42S01) at line 25: Table already exists', 1);
    $database = ManagedDatabase::factory()->create(['type' => $type, 'name' => 'app_db', 'db_user' => 'app_user', 'db_password' => 'S3cretPassw0rd']);

    expect(fn() => databaseManager()->restore(databaseConnection($transport), $database, '/tmp/app_db.sql.gz'))->toThrow(SSHCommandFailedException::class);

    expect($transport->commands())->toContain("rm -f '/tmp/tmp.ReStOrE123'");
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

test('a missing backup is refused before the database is touched', function (DatabaseType $type) {
    $transport = databaseManagerRestoreTransport()->respondTo('test -f', '', 1);
    $database = ManagedDatabase::factory()->create(['type' => $type, 'name' => 'app_db', 'db_user' => 'app_user', 'db_password' => 'S3cretPassw0rd']);

    expect(fn() => databaseManager()->restore(databaseConnection($transport), $database, '/tmp/missing.sql.gz'))
        ->toThrow(BackupNotFoundException::class);

    expect(implode("\n", $transport->commands()))->not->toContain('DROP')
        ->and(implode("\n", $transport->commands()))->not->toContain('gunzip');
})->with([DatabaseType::Mysql, DatabaseType::Postgresql]);

test('quotes, colons and backslashes in a password cannot break out of either credentials file', function () {
    expect((new MysqlDriver)->credentials('app_user', 'pa"ss\\wo#rd'))->toBe("[client]\nuser=\"app_user\"\npassword=\"pa\\\"ss\\\\wo#rd\"\nprotocol=socket\n")
        ->and((new PostgresDriver)->passfile('app_db', 'app_user', 5432, 'pa:ss\\word'))->toBe("127.0.0.1:5432:app_db:app_user:pa\\:ss\\\\word\n");
});

test('the dump filter keeps data rows and drops only what an older version or another owner would refuse', function () {
    $dump = "SET transaction_timeout = 0;\n"
        . "SET client_encoding = 'UTF8';\n"
        . "CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;\n"
        . "COMMENT ON EXTENSION pg_trgm IS 'text similarity measurement and index searching based on trigrams';\n"
        . "COPY public.notes (id, body) FROM stdin;\n"
        . "1\tCOMMENT ON EXTENSION is my note\n"
        . "SET transaction_timeout = 0;\tis a row\n"
        . "\\.\n"
        . "COMMENT ON TABLE public.notes IS 'kept';\n";

    $filtered = (new Process(['awk', PostgresDriver::LOADABLE]))->setInput("CREATE SCHEMA extensions;\nCREATE SCHEMA \"Odd one\";\n" . $dump)->mustRun()->getOutput();

    expect($filtered)->toBe("CREATE SCHEMA IF NOT EXISTS extensions;\nCREATE SCHEMA \"Odd one\";\nSET client_encoding = 'UTF8';\n"
        . "CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;\n"
        . "COPY public.notes (id, body) FROM stdin;\n"
        . "1\tCOMMENT ON EXTENSION is my note\n"
        . "SET transaction_timeout = 0;\tis a row\n"
        . "\\.\n"
        . "COMMENT ON TABLE public.notes IS 'kept';\n");
});

test('a mysql password change keeps the user and quotes the new password', function () {
    expect((new MysqlDriver)->changePassword('app_user', "pa'ss"))->toBe("ALTER USER 'app_user'@'localhost' IDENTIFIED BY 'pa\\'ss';");
});

test('a postgres password change keeps the role and doubles a quote', function () {
    expect((new PostgresDriver)->changePassword('app_user', "pa'ss"))->toBe("ALTER ROLE \"app_user\" WITH PASSWORD 'pa''ss';");
});

test('a password change refuses a user name carrying sql metacharacters', function (string $driver) {
    (new $driver)->changePassword("evil'@'%", 'secret');
})->with([MysqlDriver::class, PostgresDriver::class])->throws(UnsafeNameException::class);

test('changing a database password sends the statement to the engine\'s own client, never on the command line', function (DatabaseType $type, string $client, string $statement) {
    $transport = new FakeSSHTransport;
    $database = ManagedDatabase::factory()->create(['type' => $type, 'name' => 'app_db', 'db_user' => 'app_user']);

    databaseManager()->changePassword(databaseConnection($transport), $database, 'N3wPassw0rdValue');

    expect($transport->sent())->toBe([[$client, $statement]])
        ->and(implode("\n", $transport->commands()))->not->toContain('N3wPassw0rdValue');
})->with([
    'mysql' => [DatabaseType::Mysql, 'mysql --protocol=socket', "ALTER USER 'app_user'@'localhost' IDENTIFIED BY 'N3wPassw0rdValue';"],
    'postgres' => [DatabaseType::Postgresql, 'sudo -u postgres psql -v ON_ERROR_STOP=1', "ALTER ROLE \"app_user\" WITH PASSWORD 'N3wPassw0rdValue';"],
]);

test('creating a database never puts its password on the command line', function (DatabaseType $type, string $statement) {
    $transport = new FakeSSHTransport;
    $database = ManagedDatabase::factory()->create(['type' => $type, 'name' => 'app_db', 'db_user' => 'app_user', 'privilege_level' => 'standard']);

    databaseManager()->create(databaseConnection($transport), $database, 'Cr3atedPassw0rdValue');

    expect(implode("\n", $transport->commands()))->not->toContain('Cr3atedPassw0rdValue')
        ->and(array_column($transport->sent(), 1))->toContain($statement);
})->with([
    'mysql' => [DatabaseType::Mysql, "CREATE USER IF NOT EXISTS 'app_user'@'localhost' IDENTIFIED BY 'Cr3atedPassw0rdValue';"],
    'postgres' => [DatabaseType::Postgresql, "CREATE ROLE \"app_user\" LOGIN PASSWORD 'Cr3atedPassw0rdValue' NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT;"],
]);

test('a failed password change on the server is reported, not swallowed', function () {
    $transport = (new FakeSSHTransport)->respondTo('mysql --protocol=socket', "ERROR 1396 (HY000): Operation ALTER USER failed for 'app_user'@'localhost'", 1);
    $database = ManagedDatabase::factory()->create(['type' => DatabaseType::Mysql, 'name' => 'app_db', 'db_user' => 'app_user']);

    databaseManager()->changePassword(databaseConnection($transport), $database, 'N3wPassw0rdValue');
})->throws(SSHCommandFailedException::class);
