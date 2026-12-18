<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Enums\PrivilegeLevel;
use App\Exceptions\BackupNotFoundException;
use App\Exceptions\BackupServerBusy;
use App\Exceptions\BackupWouldFillDisk;
use App\Exceptions\DatabaseServerSetupFailed;
use App\Exceptions\ExistingDatabaseServerRefused;
use App\Exceptions\ExtensionRefused;
use App\Exceptions\NoSqliteFiles;
use App\Exceptions\RestoreWouldFillDisk;
use App\Exceptions\SSHCommandFailedException;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\SqliteDatabase;
use App\Services\Server\PackageManagerFactory;
use App\Services\Server\PackageNames;
use App\Services\Server\ServerMemory;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

final class DatabaseManager
{
    public const PASSWORD_LENGTH = 32;

    public const BACKUP_ROOT = '/var/coresmith/backups';

    public const LOCK = self::BACKUP_ROOT . '/.backup.lock';

    public const LOAD_LOCK = self::BACKUP_ROOT . '/.load.lock';

    public const KEEP_ON_SERVER = 7;

    public const DISK_LIMIT_PERCENT = 85;

    public const DUMP_SECONDS = 1200;

    public const LOCK_SECONDS = 300;

    private const DISK_FULL = 'coresmith-backup-would-fill-disk';

    private const BUSY = 'coresmith-backup-busy';

    private const UNTIL_SYSTEMD_ANSWERS = 'for try in $(seq 1 40); do systemctl show --property=Version >/dev/null 2>&1 && break; sleep 0.5; done';

    private const REDIS_NAMES = 'for tool in server cli; do for name in valkey redis6; do if [ ! -e /usr/bin/redis-$tool ] && [ -e /usr/bin/$name-$tool ]; then ln -s $name-$tool /usr/bin/redis-$tool; fi; done; done';

    private const SERVICES = [
        'mysql' => ['mysql', 'mysqld', 'mariadb'],
        'postgresql' => ['postgresql', 'postgresql-[0-9]*.service'],
    ];

    public function __construct(
        private readonly MysqlDriver $mysql,
        private readonly PostgresDriver $postgres,
        private readonly RedisInstance $redis = new RedisInstance,
        private readonly CoresmithDatabase $own = new CoresmithDatabase([]),
        private readonly SqliteBackups $sqlite = new SqliteBackups,
        private readonly DatabaseUsers $users = new DatabaseUsers,
        private readonly PostgresExtensions $extensions = new PostgresExtensions,
    ) {}

    public static function generatePassword(): string
    {
        return Str::password(self::PASSWORD_LENGTH, symbols: false);
    }

    public function ensureServerInstalled(SSHConnection $connection, DatabaseType $type, ?ManagedDatabase $for = null): bool
    {
        if ($type === DatabaseType::Redis) {
            $this->ensureRedisPackage($connection);

            return false;
        }

        $server = $connection->server();
        $meta = (array) $server->meta;
        $installed = array_values((array) ($meta['installed_databases'] ?? []));
        $managed = in_array($type->value, $installed, true)
            || ManagedDatabase::query()
                ->where('server_id', $server->getKey())
                ->where('type', $type->value)
                ->where('is_external', false)
                ->when($for !== null, fn($query) => $query->whereKeyNot($for->getKey()))
                ->exists();

        if (!$managed && $this->alreadyRunning($connection, $type)) {
            $this->assertCanAdminister($connection, $type);

            return true;
        }

        $packages = PackageManagerFactory::for($server);
        $package = $this->packageFor($server, $type);
        $debian = $this->debian($server->os_name);

        try {
            [$there, $install] = [$packages->isInstalled($package), $packages->install([$package])];

            if ($type === DatabaseType::Postgresql) {
                [$there, $install] = $this->postgresPackages($server, $there, $install);
            }

            if ($type === DatabaseType::Mysql) {
                $install = $this->mysqlPackages($server, $install);
            }

            $connection->execute("{$there} || { {$install} && " . self::UNTIL_SYSTEMD_ANSWERS . '; }', sudo: true, timeout: SSHTransport::PACKAGE_SECONDS)->throw();

            if (!in_array($type->value, $installed, true)) {
                $server->forceFill(['meta' => [...$meta, 'installed_databases' => [...$installed, $type->value]]])->save();
            }

            if (!$debian) {
                $connection->execute($this->startCommand($type, $server->os_name), sudo: true, timeout: SSHTransport::PACKAGE_SECONDS)->throw();
            }

            if ($type === DatabaseType::Mysql) {
                $connection->execute($this->mysql->lockRoot(), sudo: true)->throw();
            } else {
                $this->installExtensions($connection)?->throw();
            }

            $connection->execute($this->bindCommand($type, $server->os_name), sudo: true)->throw();
        } catch (SSHCommandFailedException $e) {
            throw DatabaseServerSetupFailed::on($type === DatabaseType::Mysql ? 'MySQL' : 'PostgreSQL', $e);
        }

        if (!$managed) {
            $this->fitToServer($connection, $type);
        }

        if ($type === DatabaseType::Postgresql) {
            $this->noteVersion($connection);
        }

        return false;
    }

    private function noteVersion(SSHConnection $connection): void
    {
        $engine = DatabaseEngine::query()->where('server_id', $connection->server()->getKey())->where('type', DatabaseType::Postgresql)->whereNull('version')->first();

        if ($engine !== null && preg_match('/^runs (\d+(?:\.\d+)*)/m', $connection->execute($this->postgres->reader() . ' -Atc ' . escapeshellarg("SELECT 'runs ' || current_setting('server_version')"), sudo: true)->output, $runs) === 1) {
            $engine->forceFill(['version' => $runs[1]])->save();
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function postgresPackages(Server $server, string $there, string $install): array
    {
        $major = DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', DatabaseType::Postgresql)->value('starts_on') ?? PostgresVersions::usualOn($server);

        return [
            $this->debian($server->os_name) ? 'ls /usr/lib/postgresql/*/bin/postgres >/dev/null 2>&1' : "{ {$there} || ls " . PostgresRedHat::MADE . '; } >/dev/null 2>&1',
            $major === null || (int) $major === PostgresVersions::shippedOn($server) ? $install : PostgresVersions::install($server, (int) $major),
        ];
    }

    private function mysqlPackages(Server $server, string $install): string
    {
        $major = DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', DatabaseType::Mysql)->value('starts_on');

        if (MysqlVersions::fromOracle($server)) {
            return $major !== null && MysqlVersions::startsOn($server, (int) $major)
                ? 'mkdir -p /etc/mysql/conf.d && ' . $this->mysql->bindFirst(MysqlDriver::DEBIAN_UNIT) . ' && ' . MysqlOracle::install((int) $major)
                : MysqlOracle::clear() . " && {$install}";
        }

        $stream = $major === null ? null : MysqlVersions::streamFor($server, (int) $major);

        return $stream === null ? $install : 'dnf -y -q module enable ' . escapeshellarg($stream) . " && {$install}";
    }

    private function fitToServer(SSHConnection $connection, DatabaseType $type): void
    {
        $server = $connection->server();
        $memory = ServerMemory::mb($server);
        $settings = EngineSettings::suggested($type, $memory);

        try {
            (new EngineTuner($this->postgres, $this->mysql))->apply($connection, $type, $settings, $memory);
            DatabaseEngine::of($server, $type)->took($settings, true);
        } catch (RuntimeException) {
            return;
        }
    }

    public function installExtensions(SSHConnection $connection): ?SSHResult
    {
        $server = $connection->server();

        if ($this->debian($server->os_name)) {
            return null;
        }

        $packages = PackageManagerFactory::for($server);
        $package = (string) PackageNames::on($server, 'postgresql-contrib');

        return $connection->execute('[ -L ' . PostgresRedHat::ALIAS . " ] || {$packages->isInstalled($package)} || {$packages->install([$package])}", sudo: true, timeout: SSHTransport::PACKAGE_SECONDS);
    }

    private function ensureRedisPackage(SSHConnection $connection): void
    {
        $server = $connection->server();
        $packages = PackageManagerFactory::for($server);
        $package = $this->packageFor($server, DatabaseType::Redis);

        if (!$connection->execute($packages->isInstalled($package), sudo: true)->successful()) {
            $connection->execute($packages->install([$package]) . ' && ' . self::UNTIL_SYSTEMD_ANSWERS, sudo: true, timeout: SSHTransport::PACKAGE_SECONDS)->throw();
            $connection->execute('systemctl disable --now ' . $package, sudo: true);
        }

        if (!$this->debian($server->os_name)) {
            $connection->execute(self::REDIS_NAMES, sudo: true)->throw();
        }
    }

    private function alreadyRunning(SSHConnection $connection, DatabaseType $type): bool
    {
        $checks = array_map(fn(string $service): string => 'systemctl is-active --quiet ' . escapeshellarg($service), self::SERVICES[$type->value]);

        return $connection->execute(($type === DatabaseType::Postgresql ? '! ls ' . PostgresRedHat::MADE . ' >/dev/null 2>&1 && ' : '') . '{ ' . implode(' || ', $checks) . '; }')->successful();
    }

    private function assertCanAdminister(SSHConnection $connection, DatabaseType $type): void
    {
        $server = $connection->server()->name;

        [$command, $engine, $advice] = match ($type) {
            DatabaseType::Mysql => [$this->mysql->command('SELECT 1'), 'MySQL', 'Let root sign in through the local socket, or grant it CREATE, CREATE USER and GRANT OPTION, then try again.'],
            DatabaseType::Postgresql => [$this->postgres->command('SELECT 1'), 'PostgreSQL', 'Make sure the postgres system user can run psql, then try again.'],
            DatabaseType::Redis => throw new LogicException('Every Redis database gets an instance of its own.'),
        };

        if ($connection->execute($command, sudo: true)->successful()) {
            return;
        }

        throw new ExistingDatabaseServerRefused("{$engine} is already running on {$server}, but Coresmith cannot create databases on it. {$advice}");
    }

    public function create(SSHConnection $connection, ManagedDatabase $database, string $password): void
    {
        $this->refuseCoresmithsOwn($database);

        $level = PrivilegeLevel::tryFrom((string) $database->privilege_level) ?? PrivilegeLevel::Standard;
        $name = (string) $database->name;
        $user = (string) $database->db_user;

        match ($database->type) {
            DatabaseType::Mysql => $this->createMysql($connection, $name, $user, $password, $level),
            DatabaseType::Postgresql => $this->createPostgres($connection, $name, $user, $password, $level, $database),
            DatabaseType::Redis => $database->onSharedRedis() ? null : $this->createRedis($connection, $database, $password),
        };
    }

    public function restoreRedis(SSHConnection $connection, ManagedDatabase $database, string $dump): void
    {
        $memory = $this->redis->restore($connection, (int) $database->port, (string) $database->db_password, $dump, $database->redisMemoryMb(), $database->redisRole());

        $database->forceFill([
            'max_memory_mb' => $memory === $database->redisMemoryMb() ? $database->max_memory_mb : $memory,
            'redis_written_at' => now(),
            'redis_error' => null,
        ])->save();
    }

    private function changeRedisPassword(SSHConnection $connection, ManagedDatabase $database, #[\SensitiveParameter] string $password): void
    {
        $memory = $this->redis->changePassword($connection, (int) $database->port, (string) $database->db_password, $password, $database->redisMemoryMb(), $database->redisRole());

        if ($memory !== $database->redisMemoryMb()) {
            $database->forceFill(['max_memory_mb' => $memory])->save();
        }
    }

    private function createRedis(SSHConnection $connection, ManagedDatabase $database, #[\SensitiveParameter] string $password): void
    {
        $this->redis->create($connection, (int) $database->port, $password, $database->redisMemoryMb(), $database->redisRole());

        $database->forceFill(['redis_written_at' => now(), 'redis_error' => null])->save();
    }

    public function changePassword(SSHConnection $connection, ManagedDatabase $database, #[\SensitiveParameter] string $password): void
    {
        $this->refuseCoresmithsOwn($database);

        $user = (string) $database->db_user;

        match ($database->type) {
            DatabaseType::Mysql => $this->send($connection, $this->mysql->client(), $this->mysql->changePassword($user, $password, $this->mysql->logsPasswords($connection))),
            DatabaseType::Postgresql => $this->send($connection, $this->postgres->client(), $this->postgres->changePassword($user, $password)),
            DatabaseType::Redis => $database->onSharedRedis()
                ? throw new LogicException('A Redis database on the shared instance has no password of its own to change.')
                : $this->changeRedisPassword($connection, $database, $password),
        };
    }

    public function drop(SSHConnection $connection, ManagedDatabase $database): void
    {
        $this->refuseCoresmithsOwn($database);

        $name = (string) $database->name;
        $users = [(string) $database->db_user, ...($database->type === DatabaseType::Redis ? [] : $database->extraUsers()->pluck('name')->all())];

        match ($database->type) {
            DatabaseType::Mysql => $this->run($connection, [
                $this->mysql->command('SET SESSION lock_wait_timeout = 30; ' . $this->mysql->dropDatabase($name)),
                ...array_map(fn(string $user): string => $this->mysql->command($this->mysql->dropUser($user)), $users),
            ]),
            DatabaseType::Postgresql => $this->run($connection, [
                $this->postgres->command($this->postgres->endSessions($name)),
                $this->postgres->command($this->postgres->dropDatabase($name)),
                ...array_map(fn(string $user): string => $this->postgres->command($this->postgres->dropUser($user)), $users),
            ]),
            DatabaseType::Redis => $database->onSharedRedis() ? null : $this->redis->drop($connection, (int) $database->port),
        };
    }

    public function backup(SSHConnection $connection, ManagedDatabase $database, string $timestamp): string
    {
        $this->refuseCoresmithsOwn($database);

        $name = (string) $database->name;
        $directory = self::BACKUP_ROOT . '/' . $name;
        $destination = $directory . '/' . $name . '-' . $timestamp . '.' . $database->backupExtension();

        $connection->execute('mkdir -p ' . escapeshellarg($directory), sudo: true)->throw();

        $application = $database instanceof SqliteDatabase ? $database->application : null;
        $dump = match ($database->type) {
            DatabaseType::Mysql => $this->mysql->dump($name),
            DatabaseType::Postgresql => $this->postgres->dump($name, PostgresVersions::redHat($connection->server())),
            DatabaseType::Sqlite => $application === null ? null : $this->sqlite->dump($application),
            DatabaseType::Redis => null,
        };

        if ($dump === null) {
            return $destination;
        }

        $result = $connection->execute($this->dumpWithinDisk($dump, $directory, $destination, $application), sudo: true, timeout: self::DUMP_SECONDS);

        if (str_contains($result->output, self::DISK_FULL)) {
            throw BackupWouldFillDisk::on($database);
        }

        if (str_contains($result->output, self::BUSY)) {
            throw BackupServerBusy::on($database);
        }

        if ($database instanceof SqliteDatabase && str_contains($result->output, SqliteBackups::NO_FILES)) {
            $database->forceFill(['files' => []])->save();

            throw NoSqliteFiles::on($database);
        }

        $result->throw();
        $connection->execute('chmod 600 ' . escapeshellarg($destination), sudo: true)->throw();

        if ($application !== null) {
            $database->forceFill(['files' => $this->sqlite->files($application, $result->output)])->save();
        }

        return $destination;
    }

    public function prune(SSHConnection $connection, ManagedDatabase $database, string $dumpPath): void
    {
        $extension = $database->backupExtension();
        $pattern = '/' . preg_quote((string) $database->name, '/') . '-[0-9]{14}\.' . preg_quote($extension, '/') . '$';

        $connection->execute(
            'ls -1 ' . escapeshellarg(dirname($dumpPath)) . '/*.' . $extension . ' 2>/dev/null | grep -E ' . escapeshellarg($pattern)
            . ' | sort -r | tail -n +' . (self::KEEP_ON_SERVER + 1) . ' | while read -r dump; do rm -f -- "$dump"; done',
            sudo: true,
        );
    }

    public function restore(SSHConnection $connection, ManagedDatabase $database, string $source, bool $anotherOwner = false, #[\SensitiveParameter] ?string $password = null): void
    {
        $this->refuseCoresmithsOwn($database);

        if ($connection->execute('test -f ' . escapeshellarg($source), sudo: true)->failed()) {
            throw BackupNotFoundException::at($source);
        }

        if (!$database->takesBackups()) {
            return;
        }

        if ($database instanceof SqliteDatabase) {
            if ($database->application !== null) {
                $connection->execute($this->sqlite->putBack($database->application, $source), sudo: true, timeout: self::DUMP_SECONDS)->throw();
            }

            return;
        }

        $name = (string) $database->name;
        $user = (string) $database->db_user;
        $port = (int) $database->port;
        $credentials = trim($connection->execute('mktemp', sudo: true)->throw()->output);

        try {
            $connection->uploadContent($database->type === DatabaseType::Mysql
                ? $this->mysql->credentials($user, $password ?? (string) $database->db_password)
                : $this->postgres->passfile($name, $user, $port, $password ?? (string) $database->db_password), $credentials);
            $connection->execute('chown nobody ' . escapeshellarg($credentials), sudo: true)->throw();

            $this->recreate($connection, $database, $source);

            if ($database->type === DatabaseType::Mysql) {
                $this->loadMysql($connection, $database, $this->besideRestarts($this->mysql->restore($name, $source, $credentials, $anotherOwner)));
            } else {
                $connection->execute($this->besideRestarts($this->postgres->restore($name, $user, $port, $source, $credentials)), sudo: true)->throw();
            }
        } finally {
            $connection->execute('rm -f ' . escapeshellarg($credentials), sudo: true);
        }
    }

    private function besideRestarts(string $load): string
    {
        return 'exec 8>' . escapeshellarg(self::LOAD_LOCK) . ' && flock -s -w ' . self::LOCK_SECONDS . ' 8 && { ' . $load . '; }';
    }

    private function loadMysql(SSHConnection $connection, ManagedDatabase $database, string $load): void
    {
        $name = (string) $database->name;
        $user = (string) $database->db_user;
        $refuses = trim($connection->execute($this->mysql->client() . ' -NBe ' . escapeshellarg(MysqlDriver::REFUSES_TRIGGERS), sudo: true)->output) === '1';

        $this->run($connection, [$this->mysql->command($this->mysql->lend($name, $user)), ...($refuses ? [$this->mysql->command($this->mysql->trustTriggers(true))] : [])]);

        try {
            $connection->execute($load, sudo: true)->throw();
        } finally {
            foreach ([
                ...($refuses ? [$this->mysql->trustTriggers(false)] : []),
                $this->mysql->revokeAll($name, $user),
                $this->mysql->grant($name, $user, PrivilegeLevel::tryFrom((string) $database->privilege_level) ?? PrivilegeLevel::Standard),
            ] as $statement) {
                $connection->execute($this->mysql->command($statement), sudo: true);
            }
        }
    }

    public function assertRoomFor(SSHConnection $connection, ManagedDatabase $database, string $dump): void
    {
        $output = $connection->execute(implode('; ', [
            'need=$(gunzip -c ' . escapeshellarg($dump) . ' | wc -c)',
            'room=$(' . $this->room('/var/lib') . ')',
            'if [ -n "$room" ] && [ "$((need * 3 / 2))" -ge "$room" ]; then echo ' . self::DISK_FULL . '; fi',
        ]), sudo: true, timeout: self::DUMP_SECONDS)->throw()->output;

        if (str_contains($output, self::DISK_FULL)) {
            throw RestoreWouldFillDisk::on($database);
        }
    }

    public function room(string $directory): string
    {
        return 'df -P -B1 ' . escapeshellarg($directory) . " | awk 'NR==2 {r = int((\$3 + \$4) * " . self::DISK_LIMIT_PERCENT . " / 100) - \$3; printf \"%.0f\\n\", (r > 0 ? r : 0)}'";
    }

    public function empty(SSHConnection $connection, ManagedDatabase $database): void
    {
        $this->refuseCoresmithsOwn($database);
        $this->recreate($connection, $database, null);
    }

    private function recreate(SSHConnection $connection, ManagedDatabase $database, ?string $source): void
    {
        $name = (string) $database->name;
        $user = (string) $database->db_user;

        if ($database->type === DatabaseType::Mysql) {
            $this->run($connection, [$this->mysql->command($this->mysql->recreateDatabase($name))]);

            return;
        }

        $this->run($connection, [
            $this->postgres->command($this->postgres->endSessions($name)),
            $this->postgres->command($this->postgres->dropDatabase($name)),
            $this->postgres->command($this->postgres->createDatabase($name, $user)),
            $this->postgres->command($this->postgres->keepOthersOut($name)),
            $this->postgres->command($this->postgres->grant($name, $user, PrivilegeLevel::tryFrom((string) $database->privilege_level) ?? PrivilegeLevel::Standard), $name),
        ]);

        foreach ($database->extraUsers as $extra) {
            $this->users->admit($connection, $database, $extra);
        }

        $asked = $source === null ? [] : PostgresDriver::asked($connection->execute($this->postgres->asksFor($source), sudo: true)->output);

        foreach ((array) $database->extensions as $extension) {
            try {
                $this->extensions->turnOn($connection, $database, (string) $extension, $asked[$extension] ?? null);
            } catch (ExtensionRefused $refused) {
                array_key_exists($extension, $asked) ? throw $refused : report($refused);
            }
        }

        $schemas = array_values(array_unique(array_filter($asked)));

        if ($schemas !== []) {
            $this->run($connection, [$this->postgres->command($this->postgres->handOver($name, $user, $schemas), $name)]);
        }
    }

    private function createMysql(SSHConnection $connection, string $name, string $user, string $password, PrivilegeLevel $level): void
    {
        $this->run($connection, [$this->mysql->command($this->mysql->createDatabase($name))]);
        $this->send($connection, $this->mysql->client(), $this->mysql->createUser($user, $password, hashed: $this->mysql->logsPasswords($connection)));
        $this->run($connection, [$this->mysql->command($this->mysql->grant($name, $user, $level))]);
    }

    private function createPostgres(SSHConnection $connection, string $name, string $user, string $password, PrivilegeLevel $level, ManagedDatabase $database): void
    {
        $this->send($connection, $this->postgres->client(), $this->postgres->createUser($user, $password));
        $this->run($connection, [
            $this->postgres->command($this->postgres->createDatabase($name, $user)),
            $this->postgres->command($this->postgres->keepOthersOut($name)),
            $this->postgres->command($this->postgres->grant($name, $user, $level), $name),
        ]);

        foreach ((array) $database->extensions as $extension) {
            $this->extensions->turnOn($connection, $database, (string) $extension);
        }
    }

    private function send(SSHConnection $connection, string $client, #[\SensitiveParameter] string $statement): void
    {
        $connection->executeWithInput($client, $statement, sudo: true)->throw();
    }

    /**
     * @param  list<string>  $commands
     */
    private function run(SSHConnection $connection, array $commands): void
    {
        foreach ($commands as $command) {
            $connection->execute($command, sudo: true)->throw();
        }
    }

    private function startCommand(DatabaseType $type, ?string $osName): string
    {
        return match ($type) {
            DatabaseType::Mysql => $this->mysql->start(MysqlDriver::unit($osName)),
            DatabaseType::Postgresql => $this->postgres->start() . ' && ' . $this->postgres->passwordLogins(),
            DatabaseType::Redis => throw new LogicException('Every Redis database gets an instance of its own.'),
        };
    }

    private function bindCommand(DatabaseType $type, ?string $osName): string
    {
        return match ($type) {
            DatabaseType::Mysql => $this->mysql->bindToLoopback(MysqlDriver::unit($osName)),
            DatabaseType::Postgresql => $this->postgres->bindToLoopback(),
            DatabaseType::Redis => throw new LogicException('Every Redis database gets an instance of its own.'),
        };
    }

    private function debian(?string $osName): bool
    {
        return in_array($osName, ['ubuntu', 'debian'], true);
    }

    private function packageFor(Server $server, DatabaseType $type): string
    {
        $debian = $this->debian($server->os_name);

        return (string) PackageNames::on($server, match ($type) {
            DatabaseType::Mysql => 'mysql-server',
            DatabaseType::Postgresql => $debian ? 'postgresql' : 'postgresql-server',
            DatabaseType::Redis => $debian ? 'redis-server' : 'redis',
        });
    }

    private function dumpWithinDisk(string $dump, string $directory, string $destination, ?Application $sqlite = null): string
    {
        $file = escapeshellarg($destination);
        $part = escapeshellarg($destination . '.part');
        $full = 'rm -f ' . $part . '; echo ' . self::DISK_FULL . '; exit 75';

        return implode('; ', [
            'set -o pipefail',
            'umask 077',
            'exec 9>' . escapeshellarg(self::LOCK),
            'flock -w ' . self::LOCK_SECONDS . ' 9 || { echo ' . self::BUSY . '; exit 76; }',
            'rm -f ' . escapeshellarg($directory) . '/*.part',
            'room=$(' . $this->room($directory) . ')',
            'if [ "$room" = 0 ]; then ' . $full . '; fi',
            ...($sqlite === null ? [] : $this->sqlite->before($sqlite, $this->room(...), $full)),
            'if [ -n "$room" ]; then ' . $dump . ' | gzip | head -c "$room" > ' . $part . '; else ' . $dump . ' | gzip > ' . $part . '; fi',
            'status=$?',
            'if [ -n "$room" ] && [ "$(wc -c < ' . $part . ')" -ge "$room" ]; then ' . $full . '; fi',
            'if [ $status -ne 0 ]; then rm -f ' . $part . '; elif mv -f ' . $part . ' ' . $file . '; then ' . ($sqlite === null ? ':' : $this->sqlite->told()) . '; else status=1; fi',
            'exit $status',
        ]);
    }

    private function refuseCoresmithsOwn(ManagedDatabase $database): void
    {
        if ($this->own->holds($database)) {
            throw new RuntimeException("{$database->name} is the database Coresmith itself uses on this machine, so Coresmith won't change it from here.");
        }
    }
}
