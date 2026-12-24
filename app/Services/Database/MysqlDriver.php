<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseAccess;
use App\Enums\PrivilegeLevel;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;

final class MysqlDriver
{
    public const PORT = 3306;

    public const DEBIAN_UNIT = 'mysql';

    public const RED_HAT_UNIT = 'mysqld';

    public const MARIADB_UNIT = 'mariadb';

    public const LOG = 'coresmith-log';

    public const LOOPBACK = '[mysqld]\nbind-address = 127.0.0.1\nloose-mysqlx-bind-address = 127.0.0.1\n';

    public const WITHOUT_DEFINERS = '/^(\/\*!|CREATE )/s/DEFINER=`[^`]+`@`[^`]+`//g';

    public const WITHOUT_GTIDS = 'skips { if (/;[ \t\r]*$/) skips = 0; next } /^SET @@(GLOBAL|SESSION)\.(GTID_PURGED|SQL_LOG_BIN)/ { if (!/;[ \t\r]*$/) skips = 1; next } { print }';

    public function createDatabase(string $name): string
    {
        $name = SafeName::assertDatabaseIdentifier($name);

        return "CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
    }

    public const LOGS_PASSWORDS = "SELECT VERSION() LIKE '%Maria%' AND @@log_bin AND NOT EXISTS (SELECT 1 FROM information_schema.PLUGINS WHERE PLUGIN_TYPE = 'PASSWORD VALIDATION' AND PLUGIN_STATUS = 'ACTIVE')";

    public function createUser(string $user, #[\SensitiveParameter] string $password, bool $new = false, bool $hashed = false): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return 'CREATE USER ' . ($new ? '' : 'IF NOT EXISTS ') . "'{$user}'@'localhost' IDENTIFIED BY {$this->secret($password, $hashed)};";
    }

    public function admit(string $database, string $user, DatabaseAccess $access): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return "GRANT {$access->tables()}, SHOW VIEW ON {$this->exactly($database)}.* TO '{$user}'@'localhost';";
    }

    public function changePassword(string $user, #[\SensitiveParameter] string $password, bool $hashed = false): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return "ALTER USER '{$user}'@'localhost' IDENTIFIED BY {$this->secret($password, $hashed)};";
    }

    public function lockUser(string $user, bool $locked): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return "ALTER USER '{$user}'@'localhost' ACCOUNT " . ($locked ? 'LOCK' : 'UNLOCK') . ';';
    }

    /**
     * @param  list<string>  $users
     */
    public function endSessions(string $database, array $users = []): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $client = $this->client();
        $named = implode(', ', array_map(fn(string $user): string => "'" . SafeName::assertDatabaseIdentifier($user) . "'", $users));
        $whose = $named === '' ? '' : " OR USER IN ({$named})";

        return "{$client} -NB -e " . escapeshellarg("SELECT ID FROM information_schema.PROCESSLIST WHERE (DB = '{$database}'{$whose}) AND ID <> CONNECTION_ID()") . " | while read -r id; do {$client} -e \"KILL \$id\" 2> /dev/null; done; true";
    }

    public function logsPasswords(SSHConnection $connection): bool
    {
        return preg_match('/^1$/m', $connection->execute($this->client() . ' -NBe ' . escapeshellarg(self::LOGS_PASSWORDS), sudo: true)->output) === 1;
    }

    public function grant(string $database, string $user, PrivilegeLevel $level): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $user = SafeName::assertDatabaseIdentifier($user);
        $grants = implode(', ', $level->mysqlGrants());

        return "GRANT {$grants} ON {$this->exactly($database)}.* TO '{$user}'@'localhost'; FLUSH PRIVILEGES;";
    }

    public function revokeAll(string $database, string $user): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $user = SafeName::assertDatabaseIdentifier($user);

        return "REVOKE ALL PRIVILEGES ON {$this->exactly($database)}.* FROM '{$user}'@'localhost'; FLUSH PRIVILEGES;";
    }

    public function dropDatabase(string $name): string
    {
        $name = SafeName::assertDatabaseIdentifier($name);

        return "DROP DATABASE IF EXISTS `{$name}`;";
    }

    public function dropUser(string $user): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return "DROP USER IF EXISTS '{$user}'@'localhost';";
    }

    public function dump(string $database): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);

        return 'mysqldump --loose-set-gtid-purged=OFF --single-transaction --quick --routines --triggers ' . escapeshellarg($database);
    }

    public function recreateDatabase(string $name): string
    {
        $name = SafeName::assertDatabaseIdentifier($name);

        return 'SET SESSION lock_wait_timeout = 30; ' . $this->dropDatabase($name) . " CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
    }

    public function credentials(string $user, #[\SensitiveParameter] string $password): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return "[client]\nuser=\"{$user}\"\npassword=\"" . addcslashes($password, '\\"') . "\"\nprotocol=socket\n";
    }

    public const REFUSES_TRIGGERS = 'SELECT @@log_bin AND NOT @@log_bin_trust_function_creators';

    public function lend(string $database, string $user): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $user = SafeName::assertDatabaseIdentifier($user);

        return "GRANT ALL PRIVILEGES ON {$this->exactly($database)}.* TO '{$user}'@'localhost';";
    }

    public function trustTriggers(bool $trust): string
    {
        return 'SET GLOBAL log_bin_trust_function_creators = ' . ($trust ? '1' : '0') . ';';
    }

    public function outsideCredentials(DataSource $source): string
    {
        $quoted = fn(string $value): string => '"' . addcslashes($value, '\\"') . '"';

        return "[client]\nhost={$quoted($source->host)}\nport={$source->port}\nuser={$quoted($source->user)}\npassword={$quoted($source->password)}\nprotocol=tcp\n";
    }

    public function restore(string $database, string $source, string $credentials, bool $anotherOwner = false): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);

        $dump = 'gunzip -c ' . escapeshellarg($source);
        $definers = $anotherOwner ? ' | sed -E ' . escapeshellarg(self::WITHOUT_DEFINERS) : '';

        return "if [ \"\$({$dump} 2>/dev/null | head -n 40 | grep -c '^SET @@SESSION.SQL_LOG_BIN')\" != 0 ]; then clean() { LC_ALL=C awk " . escapeshellarg(self::WITHOUT_GTIDS) . '; }; else clean() { cat; }; fi; '
            . "set -o pipefail; {$dump} | clean{$definers} | runuser -u nobody -- mysql --defaults-file=" . escapeshellarg($credentials) . ' --binary-mode --local-infile=0 ' . escapeshellarg($database);
    }

    public function start(string $unit = self::RED_HAT_UNIT): string
    {
        return "systemctl enable --now {$unit}";
    }

    public static function isMariaDb(?string $osName): bool
    {
        return in_array($osName, ['debian', 'amzn'], true);
    }

    public static function unit(?string $osName): string
    {
        return match ($osName) {
            'ubuntu', 'debian' => self::DEBIAN_UNIT,
            'amzn' => self::MARIADB_UNIT,
            default => self::RED_HAT_UNIT,
        };
    }

    private function file(string $unit, string $name): string
    {
        return ($unit === self::DEBIAN_UNIT ? '/etc/mysql/conf.d' : '/etc/my.cnf.d') . "/coresmith-{$name}.cnf";
    }

    public function historyFile(?string $osName): string
    {
        return $osName === 'debian' ? '/etc/mysql/mariadb.conf.d/coresmith-history.cnf' : $this->file(self::unit($osName), 'history');
    }

    public function carriedFile(?string $osName): string
    {
        return ($osName === 'debian' ? '/etc/mysql/mariadb.conf.d' : dirname($this->file(self::unit($osName), 'carried'))) . '/coresmith-carried.cnf';
    }

    public function replicaFile(?string $osName): string
    {
        return match ($osName) {
            'debian' => '/etc/mysql/mariadb.conf.d',
            'ubuntu' => '/etc/mysql/mysql.conf.d',
            default => '/etc/my.cnf.d',
        } . '/zz-coresmith-replica.cnf';
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    public function tune(EngineSettings $settings, ?string $osName): array
    {
        $unit = self::unit($osName);

        return [
            $this->file($unit, 'memory'),
            $unit,
            $settings->mysql(self::isMariaDb($osName)),
            'SET GLOBAL max_connections = ' . $settings->connections . '; SET GLOBAL innodb_buffer_pool_size = ' . ($settings->memoryMb * 1024 * 1024),
        ];
    }

    public function runsWith(EngineSettings $settings): string
    {
        return "SELECT @@max_connections = {$settings->connections}";
    }

    public function bindFirst(string $unit): string
    {
        $file = escapeshellarg($this->file($unit, 'bind'));

        return "systemctl is-active --quiet {$unit} || [ -e {$file} ] || printf " . escapeshellarg(self::LOOPBACK) . " > {$file}";
    }

    public function bindToLoopback(string $unit = self::DEBIAN_UNIT): string
    {
        $file = $this->file($unit, 'bind');
        $check = 'test "$(' . $this->client() . ' -NBe ' . escapeshellarg('SELECT @@bind_address') . ')" = 127.0.0.1';
        $overridden = "MySQL still doesn't listen on 127.0.0.1 only: a setting elsewhere overrides the bind-address in {$file}. Remove that setting, then try again.";

        return "{$check} || { printf " . escapeshellarg(self::LOOPBACK) . ' > ' . escapeshellarg($file) . " && systemctl restart {$unit}"
            . " && { {$check} || { echo " . escapeshellarg($overridden) . ' >&2; exit 1; }; }; }';
    }

    public const OPEN_ROOT = "SELECT COUNT(*) FROM mysql.user WHERE user = 'root' AND host = 'localhost' AND authentication_string = '' AND plugin NOT IN ('auth_socket', 'unix_socket')";

    public const SOCKET_PLUGIN = "SELECT COUNT(*) FROM information_schema.PLUGINS WHERE PLUGIN_NAME = 'auth_socket' AND PLUGIN_STATUS = 'ACTIVE'";

    public function lockRoot(): string
    {
        $closed = 'test "$(' . $this->client() . ' -NBe ' . escapeshellarg(self::OPEN_ROOT) . ')" = 0';
        $loaded = 'test "$(' . $this->client() . ' -NBe ' . escapeshellarg(self::SOCKET_PLUGIN) . ')" = 1';

        return "{$closed} || { { {$loaded} || " . $this->command("INSTALL PLUGIN auth_socket SONAME 'auth_socket.so'") . '; } && '
            . $this->command("ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket") . '; }';
    }

    public function command(string $sql): string
    {
        return $this->client() . ' -e ' . escapeshellarg($sql);
    }

    public function client(): string
    {
        return 'mysql --protocol=socket';
    }

    public function exactly(string $database): string
    {
        return '`' . str_replace('_', '\\_', SafeName::assertDatabaseIdentifier($database)) . '`';
    }

    private function secret(#[\SensitiveParameter] string $password, bool $hashed): string
    {
        return $hashed ? "PASSWORD '*" . strtoupper(sha1(sha1($password, true))) . "'" : $this->quoteLiteral($password);
    }

    private function quoteLiteral(#[\SensitiveParameter] string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }
}
