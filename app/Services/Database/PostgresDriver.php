<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseAccess;
use App\Enums\PrivilegeLevel;
use App\Services\SafeName;

final class PostgresDriver
{
    public const PORT = 5432;

    public const SAFE_EXTENSIONS = ['vector', 'postgis', 'postgis_topology', 'pg_stat_statements', 'earthdistance', 'pg_buffercache', 'amcheck', 'intagg'];

    public const LOADABLE = <<<'AWK'
        /^COPY .* FROM stdin;$/ { copy = 1 } copy && /^\\\.$/ { copy = 0; print; next } !copy && /^COMMENT ON EXTENSION / { next } !copy && /^SET transaction_timeout = / { next } !copy && /^\\(un)?restrict / { next } !copy && /^CREATE SCHEMA [^ ]+;$/ { sub(/SCHEMA/, "SCHEMA IF NOT EXISTS") } { print }
        AWK;

    private const ASKS_FOR = <<<'BASH'
        gunzip -c "$1" 2> /dev/null | awk '/^(CREATE TABLE|COPY) / { exit } /^CREATE EXTENSION /' | head -n 200
        BASH;

    private const LOAD = <<<'BASH'
        set -o pipefail
        guard=
        case "$(psql --help=commands 2>/dev/null)" in *'\restrict'*) guard=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n') ;; esac
        { [ -z "$guard" ] || printf '\\restrict %s\n' "$guard"; gunzip -c "$1" | awk "$2"; } | runuser -u nobody -- env PGPASSFILE="$3" psql -X -h 127.0.0.1 -p "$4" -U "$5" -d "$6" -v ON_ERROR_STOP=1 --single-transaction -q
        BASH;

    public const ADMIT = <<<'SQL'
        GRANT CONNECT ON DATABASE :"DBNAME" TO :"user";
        SELECT format('GRANT USAGE ON SCHEMA %1$I TO %2$I; GRANT %3$s ON ALL TABLES IN SCHEMA %1$I TO %2$I; GRANT %4$s ON ALL SEQUENCES IN SCHEMA %1$I TO %2$I', n.nspname, :'user', :'tables', :'sequences')
        FROM pg_namespace n WHERE n.nspname NOT LIKE 'pg\_%' AND n.nspname <> 'information_schema'
        \gexec
        ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" GRANT USAGE ON SCHEMAS TO :"user";
        ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" GRANT :tables ON TABLES TO :"user";
        ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" GRANT :sequences ON SEQUENCES TO :"user";

        SQL;

    public function admit(string $database, string $owner, string $user, DatabaseAccess $access): string
    {
        $variables = ['owner' => SafeName::assertDatabaseIdentifier($owner), 'user' => SafeName::assertDatabaseIdentifier($user), 'tables' => $access->tables(), 'sequences' => $access->sequences()];

        return $this->reader($database) . ' -q ' . implode(' ', array_map(fn(string $name, string $value): string => '-v ' . escapeshellarg("{$name}={$value}"), array_keys($variables), $variables));
    }

    /**
     * @return list<string>
     */
    public function sendAway(string $database, string $user): array
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return [
            $this->reader() . ' -c ' . escapeshellarg("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename = '{$user}'"),
            $this->reader($database) . ' -c ' . escapeshellarg("DROP OWNED BY \"{$user}\""),
            $this->reader() . ' -c ' . escapeshellarg($this->dropUser($user)),
        ];
    }

    public function createDatabase(string $name, string $owner): string
    {
        $name = SafeName::assertDatabaseIdentifier($name);
        $owner = SafeName::assertDatabaseIdentifier($owner);

        return "CREATE DATABASE \"{$name}\" OWNER \"{$owner}\";";
    }

    public function keepOthersOut(string $database): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);

        return "REVOKE CONNECT, TEMPORARY ON DATABASE \"{$database}\" FROM PUBLIC;";
    }

    public function createUser(string $user, string $password): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);
        $escaped = $this->quoteLiteral($password);

        return "CREATE ROLE \"{$user}\" LOGIN PASSWORD {$escaped} NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT;";
    }

    public function changePassword(string $user, #[\SensitiveParameter] string $password): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return "ALTER ROLE \"{$user}\" WITH PASSWORD {$this->quoteLiteral($password)};";
    }

    public function lockUser(string $user, bool $locked): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return "ALTER ROLE \"{$user}\" " . ($locked ? 'NOLOGIN' : 'LOGIN') . ';';
    }

    public function grant(string $database, string $user, PrivilegeLevel $level): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $user = SafeName::assertDatabaseIdentifier($user);

        $statements = [
            'REVOKE CREATE ON SCHEMA public FROM PUBLIC;',
            "GRANT CONNECT ON DATABASE \"{$database}\" TO \"{$user}\";",
            "GRANT USAGE, CREATE ON SCHEMA public TO \"{$user}\";",
            "GRANT SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER ON ALL TABLES IN SCHEMA public TO \"{$user}\";",
            "GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO \"{$user}\";",
            "ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER ON TABLES TO \"{$user}\";",
            "ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO \"{$user}\";",
        ];

        if ($level !== PrivilegeLevel::Standard) {
            $statements[] = "GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO \"{$user}\";";
            $statements[] = "ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT EXECUTE ON FUNCTIONS TO \"{$user}\";";
        }

        return implode(' ', $statements);
    }

    public function dropDatabase(string $name): string
    {
        $name = SafeName::assertDatabaseIdentifier($name);

        return "DROP DATABASE IF EXISTS \"{$name}\";";
    }

    public function endSessions(string $database): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);

        return "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$database}' AND pid <> pg_backend_pid();";
    }

    public function dropUser(string $user): string
    {
        $user = SafeName::assertDatabaseIdentifier($user);

        return "DROP ROLE IF EXISTS \"{$user}\";";
    }

    public function dump(string $database, bool $redHat = false): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $program = $redHat ? '"$(command -v ' . PostgresRedHat::DUMP . ' || echo pg_dump)"' : 'pg_dump';

        return "sudo -u postgres {$program} --no-owner --no-acl " . escapeshellarg($database);
    }

    public function passfile(string $database, string $user, int $port, #[\SensitiveParameter] string $password): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $user = SafeName::assertDatabaseIdentifier($user);

        return "127.0.0.1:{$port}:{$database}:{$user}:" . addcslashes($password, '\\:') . "\n";
    }

    public function outsidePassfile(DataSource $source): string
    {
        return implode(':', array_map(fn(string $part): string => addcslashes($part, '\\:'), [$source->host, (string) $source->port, $source->name, $source->user, $source->password])) . "\n";
    }

    public function restore(string $database, string $user, int $port, string $source, string $passfile): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $user = SafeName::assertDatabaseIdentifier($user);

        return implode(' ', array_map(escapeshellarg(...), ['bash', '-c', self::LOAD, 'load', $source, self::LOADABLE, $passfile, (string) $port, $user, $database]));
    }

    public function asksFor(string $source): string
    {
        return implode(' ', array_map(escapeshellarg(...), ['bash', '-c', self::ASKS_FOR, 'asks', $source]));
    }

    /**
     * @return array<string, string|null>
     */
    public static function asked(string $output): array
    {
        preg_match_all('/^CREATE EXTENSION (?:IF NOT EXISTS )?"?([a-z][a-z0-9_-]{0,62})"?(?:(?: WITH)? SCHEMA "?([a-z_][a-z0-9_]{0,62})"?)?\b.*;$/m', $output, $lines, PREG_SET_ORDER);

        return array_column(array_map(fn(array $line): array => [$line[1], preg_match('/^(|public|topology|information_schema|(pg_|coresmith).*)$/', $line[2] ?? '') === 1 ? null : $line[2]], $lines), 1, 0);
    }

    /**
     * @param  list<string>  $schemas
     */
    public function handOver(string $database, string $user, array $schemas): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $user = SafeName::assertDatabaseIdentifier($user);
        $schemas = array_map(SafeName::assertDatabaseIdentifier(...), $schemas);

        return implode(' ', [
            ...array_map(fn(string $schema): string => "CREATE SCHEMA IF NOT EXISTS \"{$schema}\"; ALTER SCHEMA \"{$schema}\" OWNER TO \"{$user}\"; GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA \"{$schema}\" TO \"{$user}\";", $schemas),
            "ALTER DATABASE \"{$database}\" SET search_path TO \"\$user\", public, " . implode(', ', array_map(fn(string $schema): string => "\"{$schema}\"", $schemas)) . ';',
        ]);
    }

    public function explain(string $database, string $user, int $port, string $passfile, string $sql): string
    {
        $database = SafeName::assertDatabaseIdentifier($database);
        $user = SafeName::assertDatabaseIdentifier($user);

        return implode(' ', array_map(escapeshellarg(...), [
            'runuser', '-u', 'nobody', '--', 'env', "PGPASSFILE={$passfile}", 'PGOPTIONS=-c default_transaction_read_only=on -c statement_timeout=5000',
            'psql', '-X', '-At', '-v', 'ON_ERROR_STOP=1', '-h', '127.0.0.1', '-p', (string) $port, '-U', $user, '-d', $database, '-c', "EXPLAIN (GENERIC_PLAN) {$sql}",
        ]));
    }

    public function start(): string
    {
        return 'if [ -L ' . PostgresRedHat::ALIAS . ' ]; then systemctl start postgresql; else { test -s /var/lib/pgsql/data/PG_VERSION || postgresql-setup --initdb; } && systemctl enable --now postgresql; fi';
    }

    public function passwordLogins(): string
    {
        $loopback = '^(host[[:space:]]+all[[:space:]]+all[[:space:]]+(127\\.0\\.0\\.1/32|::1/128)[[:space:]]+)ident[[:space:]]*$';

        return 'hba="$(sudo -u postgres psql -Atc ' . escapeshellarg('SHOW hba_file') . ')"'
            . ' && if grep -Eq ' . escapeshellarg($loopback) . ' "$hba"; then'
            . ' sed -E ' . escapeshellarg("s#{$loopback}#\\1scram-sha-256#") . ' "$hba" > "$hba.coresmith"'
            . ' && cat "$hba.coresmith" > "$hba" && rm -f "$hba.coresmith"'
            . ' && sudo -u postgres psql -c ' . escapeshellarg("ALTER SYSTEM SET password_encryption = 'scram-sha-256';") . ' -c ' . escapeshellarg('SELECT pg_reload_conf();') . '; fi';
    }

    /**
     * @param  array<string, string>  $settings
     * @param  list<string>  $libraries
     * @return list<string>
     */
    public function tune(array $settings, array $libraries): array
    {
        $statements = array_map(fn(string $name, string $value): string => "ALTER SYSTEM SET {$name} = {$this->quoteLiteral($value)};", array_keys($settings), $settings);

        if ($libraries !== []) {
            $statements[] = 'ALTER SYSTEM SET shared_preload_libraries = ' . implode(', ', array_map($this->quoteLiteral(...), $libraries)) . ';';
        }

        return array_merge(...array_map(fn(string $statement): array => ['-c', $statement], $statements));
    }

    public function runsWith(EngineSettings $settings): string
    {
        return "SELECT pg_size_bytes(current_setting('shared_buffers')) = pg_size_bytes('{$settings->memoryMb}MB') AND current_setting('max_connections')::int = {$settings->connections}";
    }

    public function bindToLoopback(): string
    {
        return 'test "$(sudo -u postgres psql -Atc ' . escapeshellarg('SHOW listen_addresses') . ')" = 127.0.0.1'
            . " || { sudo -u postgres psql -c \"ALTER SYSTEM SET listen_addresses = '127.0.0.1';\" && systemctl restart postgresql; }";
    }

    public function command(string $sql, ?string $database = null): string
    {
        return $this->client($database) . ' -c ' . escapeshellarg($sql);
    }

    public function owner(string $passfile, int $port, string $user, string $database): string
    {
        return 'runuser -u nobody -- env PGPASSFILE=' . escapeshellarg($passfile) . " psql -X -h 127.0.0.1 -p {$port} -U " . escapeshellarg(SafeName::assertDatabaseIdentifier($user)) . ' -d ' . escapeshellarg(SafeName::assertDatabaseIdentifier($database)) . ' -v ON_ERROR_STOP=1';
    }

    public function reader(string $database = 'postgres'): string
    {
        return "sudo -u postgres env PGOPTIONS='-c search_path=pg_catalog' psql -X -v ON_ERROR_STOP=1 -d " . escapeshellarg(SafeName::assertDatabaseIdentifier($database));
    }

    public function client(?string $database = null): string
    {
        $client = 'sudo -u postgres psql -v ON_ERROR_STOP=1';

        if ($database !== null) {
            $client .= ' -d ' . escapeshellarg(SafeName::assertDatabaseIdentifier($database));
        }

        return $client;
    }

    private function quoteLiteral(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
