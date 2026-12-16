<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use App\Services\Panel\Formats;
use App\Services\SafeName;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

final class DatabaseHealth
{
    public const CACHE_SECONDS = 300;

    public const READ_SECONDS = 15;

    public const TABLES = 10;

    public const CROWDED_PERCENT = 80;

    public const ENGINE_DAYS = 7;

    public function __construct(
        private readonly SSHConnectionManager $connections,
        private readonly PostgresDriver $postgres,
        private readonly MysqlDriver $mysql,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function cached(ManagedDatabase $database): ?array
    {
        $reading = Cache::get($this->key($database));

        return is_array($reading) ? $reading : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function refresh(ManagedDatabase $database): array
    {
        $reading = $this->read($database) ?? ['error' => true];

        Cache::put($this->key($database), $reading, self::CACHE_SECONDS);

        if (($reading['memory_mb'] ?? 0) > 0) {
            Cache::put($this->engineKey($database), [$reading['memory_mb'], $reading['max_connections']], now()->addDays(self::ENGINE_DAYS));
        }

        return $reading;
    }

    /**
     * @param  array<string, mixed>|null  $reading
     * @return array{state: string, size: string|null, version: string|null, running: string|null, connections: int|null, max_connections: int|null, crowded: bool, tables: list<array{name: string, rows: int, size: string, share: int}>}
     */
    public function present(?array $reading): array
    {
        $empty = ['state' => $reading === null ? 'reading' : 'unread', 'size' => null, 'version' => null, 'running' => null, 'connections' => null, 'max_connections' => null, 'crowded' => false, 'tables' => []];

        if ($reading === null || isset($reading['error'])) {
            return $empty;
        }

        $largest = max([1, ...array_column($reading['tables'], 'bytes')]);
        $used = (int) $reading['connections'];
        $most = (int) $reading['max_connections'];

        return [
            'state' => 'read',
            'size' => Formats::bytes((int) $reading['size']),
            'version' => (string) $reading['version'],
            'running' => Str::after((string) Formats::uptime(CarbonImmutable::createFromTimestamp((int) $reading['started'])), 'up '),
            'connections' => $used,
            'max_connections' => $most,
            'crowded' => $most > 0 && $used * 100 >= $most * self::CROWDED_PERCENT,
            'tables' => array_map(fn(array $table): array => [
                'name' => $table['name'],
                'rows' => $table['rows'],
                'size' => Formats::bytes($table['bytes']),
                'share' => (int) round($table['bytes'] * 100 / $largest),
            ], $reading['tables']),
        ];
    }

    /**
     * @return array{version: string, started: int, size: int, connections: int, max_connections: int, memory_mb: int, extensions?: array<string, string>, available?: list<string>, tables: list<array{name: string, rows: int, bytes: int}>}|null
     */
    private function read(ManagedDatabase $database): ?array
    {
        $server = $database->server;

        if ($server === null || !in_array($database->type, [DatabaseType::Postgresql, DatabaseType::Mysql], true)) {
            return null;
        }

        $postgres = $database->type === DatabaseType::Postgresql;

        try {
            $name = SafeName::assertDatabaseIdentifier((string) $database->name);
            $connection = $this->connections->brief($server, self::READ_SECONDS);

            try {
                $output = $connection->execute($postgres ? $this->postgres->reader($name) . ' -At -c ' . escapeshellarg($this->postgresQuery()) : $this->mysql->client() . ' -NB -e ' . escapeshellarg($this->mysqlQuery($name)), sudo: true, timeout: self::READ_SECONDS)->throw()->output;
            } finally {
                $connection->disconnect();
            }

            return $postgres ? $this->fromPostgres($output) : $this->fromMysql($output);
        } catch (Throwable) {
            return null;
        }
    }

    private function postgresQuery(): string
    {
        $tables = self::TABLES;
        $offered = "'" . implode("', '", PostgresExtensions::names()) . "'";

        return <<<SQL
            SELECT json_build_object(
                'version', current_setting('server_version'),
                'started', extract(epoch from pg_postmaster_start_time())::bigint,
                'size', pg_database_size(current_database()),
                'connections', (SELECT count(*) FROM pg_stat_activity WHERE backend_type = 'client backend' AND pid <> pg_backend_pid()),
                'max_connections', current_setting('max_connections')::int,
                'memory_mb', pg_size_bytes(current_setting('shared_buffers')) / 1048576,
                'extensions', (SELECT coalesce(json_object_agg(e.extname, e.extversion), '{}') FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace WHERE e.extname <> 'plpgsql' AND n.nspname <> 'coresmith'),
                'available', (SELECT coalesce(json_agg(name), '[]') FROM pg_available_extensions WHERE name IN ({$offered})),
                'tables', (SELECT coalesce(json_agg(biggest), '[]') FROM (
                    SELECT CASE WHEN n.nspname = 'public' THEN c.relname ELSE n.nspname || '.' || c.relname END AS name, greatest(c.reltuples, 0)::bigint AS rows, pg_total_relation_size(c.oid) AS bytes
                    FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                    WHERE c.relkind IN ('r', 'm') AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg\\_toast%'
                    ORDER BY 3 DESC, 1 LIMIT {$tables}
                ) biggest)
            )
            SQL;
    }

    private function mysqlQuery(string $name): string
    {
        $tables = self::TABLES;

        return <<<SQL
            /*!80000 SET SESSION information_schema_stats_expiry = 0 */;
            SELECT 'version', VERSION();
            SHOW GLOBAL STATUS WHERE Variable_name IN ('Uptime', 'Threads_connected');
            SELECT 'max_connections', @@max_connections;
            SELECT 'memory_mb', @@innodb_buffer_pool_size DIV 1048576;
            SELECT 'size', COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = '{$name}';
            SELECT 'table', table_name, COALESCE(table_rows, 0), COALESCE(data_length + index_length, 0) FROM information_schema.tables WHERE table_schema = '{$name}' AND table_type = 'BASE TABLE' ORDER BY 4 DESC, 2 LIMIT {$tables};
            SQL;
    }

    /**
     * @return array{version: string, started: int, size: int, connections: int, max_connections: int, memory_mb: int, extensions: array<string, string>, available: list<string>, tables: list<array{name: string, rows: int, bytes: int}>}|null
     */
    private function fromPostgres(string $output): ?array
    {
        $read = preg_match('/^\{.*\}$/ms', $output, $match) === 1 ? json_decode($match[0], true) : null;

        if (!is_array($read) || !isset($read['version'], $read['started'], $read['size'], $read['connections'], $read['max_connections'])) {
            return null;
        }

        return [
            'version' => 'PostgreSQL ' . strtok((string) $read['version'], ' '),
            'started' => (int) $read['started'],
            'size' => (int) $read['size'],
            'connections' => (int) $read['connections'],
            'max_connections' => (int) $read['max_connections'],
            'memory_mb' => (int) ($read['memory_mb'] ?? 0),
            'extensions' => array_map(strval(...), (array) ($read['extensions'] ?? [])),
            'available' => array_values(array_map(strval(...), (array) ($read['available'] ?? []))),
            'tables' => array_map(fn(array $table): array => ['name' => (string) $table['name'], 'rows' => (int) $table['rows'], 'bytes' => (int) $table['bytes']], (array) ($read['tables'] ?? [])),
        ];
    }

    /**
     * @return array{version: string, started: int, size: int, connections: int, max_connections: int, memory_mb: int, tables: list<array{name: string, rows: int, bytes: int}>}|null
     */
    private function fromMysql(string $output): ?array
    {
        $read = [];
        $tables = [];

        foreach (preg_split('/\r\n|\n|\r/', trim($output)) ?: [] as $line) {
            $cells = explode("\t", $line);

            if ($cells[0] === 'table' && count($cells) === 4) {
                $tables[] = ['name' => $cells[1], 'rows' => (int) $cells[2], 'bytes' => (int) $cells[3]];
            } elseif (count($cells) === 2) {
                $read[strtolower($cells[0])] = $cells[1];
            }
        }

        if (!isset($read['version'], $read['uptime'], $read['size'], $read['threads_connected'], $read['max_connections'])) {
            return null;
        }

        return [
            'version' => (str_contains(strtolower($read['version']), 'mariadb') ? 'MariaDB ' : 'MySQL ') . strtok($read['version'], '-'),
            'started' => now()->getTimestamp() - (int) $read['uptime'],
            'size' => (int) $read['size'],
            'connections' => max(0, (int) $read['threads_connected'] - 1),
            'max_connections' => (int) $read['max_connections'],
            'memory_mb' => (int) ($read['memory_mb'] ?? 0),
            'tables' => $tables,
        ];
    }

    public function engine(ManagedDatabase $database): ?EngineSettings
    {
        $seen = Cache::get($this->engineKey($database));

        return is_array($seen) ? new EngineSettings((int) $seen[0], (int) $seen[1]) : null;
    }

    public function forget(ManagedDatabase $database): void
    {
        Cache::forget($this->key($database));
        Cache::forget($this->engineKey($database));
    }

    private function engineKey(ManagedDatabase $database): string
    {
        return "database-engine:{$database->server_id}:{$database->type->value}";
    }

    private function key(ManagedDatabase $database): string
    {
        return 'database-health:' . $database->getKey();
    }
}
