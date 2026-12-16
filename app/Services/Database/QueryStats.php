<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class QueryStats
{
    public const CACHE_SECONDS = 120;

    public const READ_SECONDS = 20;

    public const MOST = 100;

    public const LONGEST = 4000;

    private const STATEMENTS = 'select|insert|update|delete|replace|with|merge';

    public function __construct(
        private readonly SSHConnectionManager $connections,
        private readonly PostgresDriver $postgres,
        private readonly MysqlDriver $mysql,
    ) {}

    /**
     * @return array{state: string, since: int|null, total: float, queries: list<array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}>}|null
     */
    public function cached(ManagedDatabase $database): ?array
    {
        $reading = Cache::get($this->key($database));

        return is_array($reading) ? $reading : null;
    }

    /**
     * @return array{state: string, since: int|null, total: float, queries: list<array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}>}
     */
    public function refresh(ManagedDatabase $database): array
    {
        try {
            $connection = $this->connections->brief($database->server, self::READ_SECONDS);

            try {
                $name = SafeName::assertDatabaseIdentifier((string) $database->name);
                $reading = $database->type === DatabaseType::Postgresql
                    ? $this->postgres($connection, $name, !$database->is_external)
                    : $this->mysql($connection, $name);
            } finally {
                $connection->disconnect();
            }
        } catch (Throwable) {
            $reading = $this->empty('unread');
        }

        Cache::put($this->key($database), $reading, self::CACHE_SECONDS);

        return $reading;
    }

    public function restart(SSHConnection $connection, ManagedDatabase $database): void
    {
        $name = SafeName::assertDatabaseIdentifier((string) $database->name);

        if ($database->type === DatabaseType::Postgresql) {
            $schema = $this->schema($connection, !$database->is_external);

            if ($schema !== null) {
                $connection->execute($this->postgres->reader() . ' -At -c ' . escapeshellarg("SELECT {$schema}.pg_stat_statements_reset(0, (SELECT oid FROM pg_database WHERE datname = '{$name}'), 0)"), sudo: true)->throw();
            }
        } else {
            $connection->execute($this->mysql->command('TRUNCATE TABLE performance_schema.events_statements_summary_by_digest'), sudo: true)->throw();
        }

        $this->forget($database);
    }

    public function forget(ManagedDatabase $database): void
    {
        Cache::forget($this->key($database));
    }

    /**
     * @return array{state: string, since: int|null, total: float, queries: list<array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}>}
     */
    private function postgres(SSHConnection $connection, string $name, bool $ours): array
    {
        $schema = $this->schema($connection, $ours);

        if ($schema === null) {
            return $this->empty('off');
        }

        $longest = self::LONGEST;
        $most = self::MOST;
        $statements = self::STATEMENTS;
        $output = $connection->execute($this->postgres->reader() . ' -At -c ' . escapeshellarg(<<<SQL
            WITH seen AS (
                SELECT queryid, query, calls, total_exec_time, rows FROM {$schema}.pg_stat_statements
                WHERE dbid = (SELECT oid FROM pg_database WHERE datname = '{$name}')
                AND userid <> (SELECT oid FROM pg_roles WHERE rolname = current_user)
                AND query ~* '^\s*(/\*.*?\*/\s*)*({$statements})\M'
            )
            SELECT json_build_object('total', (SELECT coalesce(sum(total_exec_time), 0) FROM seen), 'queries', (SELECT coalesce(json_agg(q), '[]') FROM (
                SELECT queryid::text AS id, left(min(query), {$longest}) AS sql, sum(calls)::bigint AS calls, sum(total_exec_time) AS total, sum(rows)::bigint AS rows
                FROM seen GROUP BY queryid ORDER BY sum(total_exec_time) DESC LIMIT {$most}
            ) q))
            SQL), sudo: true, timeout: self::READ_SECONDS)->throw()->output;
        $since = $connection->execute($this->postgres->reader() . ' -At -c ' . escapeshellarg("SELECT 'since ' || extract(epoch from stats_reset)::bigint::text FROM {$schema}.pg_stat_statements_info"), sudo: true, timeout: self::READ_SECONDS)->output;
        $read = preg_match('/^\{.*\}$/ms', $output, $match) === 1 ? json_decode($match[0], true) : null;

        if (!is_array($read)) {
            return $this->empty('unread');
        }

        return [
            'state' => 'read',
            'since' => preg_match('/^since (\d+)$/m', $since, $at) === 1 ? (int) $at[1] : null,
            'total' => (float) ($read['total'] ?? 0),
            'queries' => array_map(fn(array $query): array => [
                'id' => (string) $query['id'],
                'sql' => (string) $query['sql'],
                'calls' => (int) $query['calls'],
                'total' => (float) $query['total'],
                'rows' => (int) $query['rows'],
                'examined' => null,
                'scans' => null,
            ], array_values((array) ($read['queries'] ?? []))),
        ];
    }

    private function schema(SSHConnection $connection, bool $install): ?string
    {
        $ask = $this->postgres->reader() . ' -At -c ' . escapeshellarg("SELECT 'keeps ' || (strpos(current_setting('shared_preload_libraries'), 'pg_stat_statements') > 0)::text || ' ' || coalesce((SELECT extnamespace::regnamespace::text FROM pg_extension WHERE extname = 'pg_stat_statements'), '')");
        $keeps = preg_match('/^keeps true (.*)$/m', $connection->execute($ask, sudo: true, timeout: self::READ_SECONDS)->throw()->output, $match) === 1;

        if (!$keeps || trim($match[1]) !== '' || !$install) {
            return $keeps && trim($match[1]) !== '' ? trim($match[1]) : null;
        }

        $connection->execute($this->postgres->reader() . ' -q -c ' . escapeshellarg('CREATE SCHEMA IF NOT EXISTS coresmith') . ' -c ' . escapeshellarg('CREATE EXTENSION IF NOT EXISTS pg_stat_statements SCHEMA coresmith'), sudo: true, timeout: self::READ_SECONDS)->throw();

        return 'coresmith';
    }

    /**
     * @return array{state: string, since: int|null, total: float, queries: list<array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}>}
     */
    private function mysql(SSHConnection $connection, string $name): array
    {
        $longest = self::LONGEST;
        $most = self::MOST;
        $statements = self::STATEMENTS;
        $seen = "performance_schema.events_statements_summary_by_digest WHERE SCHEMA_NAME = '{$name}' AND DIGEST_TEXT REGEXP '^({$statements}) ' AND DIGEST_TEXT NOT REGEXP '^SELECT (SQL_NO_CACHE|@@)' AND DIGEST_TEXT NOT LIKE '%`information\\_schema`%'";
        $output = $connection->execute($this->mysql->client() . ' -NB -e ' . escapeshellarg(<<<SQL
            SELECT 'on', @@performance_schema;
            SELECT 'all', COALESCE(SUM(SUM_TIMER_WAIT), 0) / 1000000000, COALESCE(UNIX_TIMESTAMP(MIN(FIRST_SEEN)), 0) FROM {$seen};
            SELECT 'query', DIGEST, COUNT_STAR, SUM_TIMER_WAIT / 1000000000, SUM_ROWS_SENT + SUM_ROWS_AFFECTED, SUM_ROWS_EXAMINED, SUM_NO_INDEX_USED, LEFT(DIGEST_TEXT, {$longest}) FROM {$seen} ORDER BY SUM_TIMER_WAIT DESC LIMIT {$most};
            SQL), sudo: true, timeout: self::READ_SECONDS)->throw()->output;

        $rows = array_map(fn(string $line): array => explode("\t", $line), preg_split('/\r\n|\n|\r/', trim($output)) ?: []);

        if (!in_array(['on', '1'], $rows, true)) {
            return $this->empty('off');
        }

        $all = collect($rows)->first(fn(array $row): bool => $row[0] === 'all' && count($row) === 3, ['all', '0', '0']);

        return [
            'state' => 'read',
            'since' => (int) $all[2] ?: null,
            'total' => (float) $all[1],
            'queries' => collect($rows)->filter(fn(array $row): bool => $row[0] === 'query' && count($row) === 8)->map(fn(array $row): array => [
                'id' => $row[1],
                'sql' => $this->tidy($row[7]),
                'calls' => (int) $row[2],
                'total' => (float) $row[3],
                'rows' => (int) $row[4],
                'examined' => (int) $row[5],
                'scans' => (int) $row[6],
            ])->values()->all(),
        ];
    }

    private function tidy(string $digest): string
    {
        return strtr(strtr($digest, ['\\n' => ' ', '\\t' => ' ', '\\\\' => '\\']), [' , ' => ', ', ' . ' => '.', ' ( ' => ' (', '( ' => '(', ' )' => ')', ' ;' => ';']);
    }

    /**
     * @return array{state: string, since: int|null, total: float, queries: list<array{id: string, sql: string, calls: int, total: float, rows: int, examined: int|null, scans: int|null}>}
     */
    private function empty(string $state): array
    {
        return ['state' => $state, 'since' => null, 'total' => 0.0, 'queries' => []];
    }

    private function key(ManagedDatabase $database): string
    {
        return 'database-queries:' . $database->getKey();
    }
}
