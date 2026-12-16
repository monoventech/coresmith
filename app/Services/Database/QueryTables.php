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

final class QueryTables
{
    public const MOST = 6;

    private const READ_SECONDS = 20;

    public function __construct(private readonly PostgresDriver $postgres, private readonly MysqlDriver $mysql) {}

    /**
     * @return array<string, array{rows: int, columns: list<string>, indexes: list<string>}>
     */
    public function in(SSHConnection $connection, ManagedDatabase $database, string $sql): array
    {
        $name = SafeName::assertDatabaseIdentifier((string) $database->name);

        return $database->type === DatabaseType::Postgresql ? $this->postgres($connection, $name, $sql) : $this->mysql($connection, $name, $sql);
    }

    public function plan(SSHConnection $connection, ManagedDatabase $database, string $sql): ?string
    {
        if ($database->type !== DatabaseType::Postgresql || !is_string($database->db_password) || str_ends_with($sql, '...')) {
            return null;
        }

        $secret = trim($connection->execute('mktemp', sudo: true)->throw()->output);

        try {
            $connection->uploadContent($this->postgres->passfile((string) $database->name, (string) $database->db_user, (int) $database->port, $database->db_password), $secret);
            $connection->execute('chown nobody ' . escapeshellarg($secret) . ' && chmod 600 ' . escapeshellarg($secret), sudo: true)->throw();
            $plan = $connection->execute($this->postgres->explain((string) $database->name, (string) $database->db_user, (int) $database->port, $secret, $sql), sudo: true, timeout: self::READ_SECONDS);
        } finally {
            $connection->execute('rm -f ' . escapeshellarg($secret), sudo: true);
        }

        return $plan->successful() && trim($plan->output) !== '' ? trim($plan->output) : null;
    }

    /**
     * @return array<string, array{rows: int, columns: list<string>, indexes: list<string>}>
     */
    private function postgres(SSHConnection $connection, string $name, string $sql): array
    {
        $output = $connection->execute($this->postgres->reader($name) . ' -At -c ' . escapeshellarg(<<<'SQL'
            SELECT json_object_agg(t.name, json_build_object('rows', t.rows, 'columns', t.columns, 'indexes', t.indexes)) FROM (
                SELECT c.relname AS name, greatest(c.reltuples, 0)::bigint AS rows,
                    (SELECT json_agg(a.attname::text || ' ' || format_type(a.atttypid, a.atttypmod) ORDER BY a.attnum) FROM pg_attribute a WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped) AS columns,
                    (SELECT coalesce(json_agg(pg_get_indexdef(i.indexrelid)), '[]') FROM pg_index i WHERE i.indrelid = c.oid) AS indexes
                FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE c.relkind IN ('r', 'p', 'm') AND n.nspname NOT IN ('pg_catalog', 'information_schema') ORDER BY c.reltuples DESC LIMIT 500
            ) t
            SQL), sudo: true, timeout: self::READ_SECONDS)->throw()->output;
        $tables = preg_match('/^\{.*\}$/ms', $output, $match) === 1 ? json_decode($match[0], true) : null;

        return $this->named(is_array($tables) ? $tables : [], $sql);
    }

    /**
     * @return array<string, array{rows: int, columns: list<string>, indexes: list<string>}>
     */
    private function mysql(SSHConnection $connection, string $name, string $sql): array
    {
        $output = $connection->execute($this->mysql->client() . ' -NB -e ' . escapeshellarg(<<<SQL
            SELECT 'table', TABLE_NAME, COALESCE(TABLE_ROWS, 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$name}' AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_ROWS DESC LIMIT 500;
            SELECT 'column', TABLE_NAME, CONCAT(COLUMN_NAME, ' ', COLUMN_TYPE) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '{$name}' ORDER BY TABLE_NAME, ORDINAL_POSITION LIMIT 10000;
            SELECT 'index', TABLE_NAME, CONCAT(IF(NON_UNIQUE = 0, 'UNIQUE ', ''), 'INDEX ', INDEX_NAME, ' (', GROUP_CONCAT(COALESCE(COLUMN_NAME, 'an expression') ORDER BY SEQ_IN_INDEX SEPARATOR ', '), ')') FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '{$name}' GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE;
            SQL), sudo: true, timeout: self::READ_SECONDS)->throw()->output;
        $tables = [];

        foreach (preg_split('/\r\n|\n|\r/', trim($output)) ?: [] as $line) {
            $row = explode("\t", $line);

            if (count($row) !== 3) {
                continue;
            }

            [$kind, $table, $value] = $row;

            match (true) {
                $kind === 'table' => $tables[$table] = ['rows' => (int) $value, 'columns' => [], 'indexes' => []],
                $kind === 'column' && isset($tables[$table]) => $tables[$table]['columns'][] = $value,
                $kind === 'index' && isset($tables[$table]) => $tables[$table]['indexes'][] = $value,
                default => null,
            };
        }

        return $this->named($tables, $sql);
    }

    /**
     * @param  array<string, array{rows: int, columns: list<string>, indexes: list<string>}>  $tables
     * @return array<string, array{rows: int, columns: list<string>, indexes: list<string>}>
     */
    private function named(array $tables, string $sql): array
    {
        return array_slice(array_filter($tables, fn(string $table): bool => preg_match('/(?<![\w$])["`]?' . preg_quote($table, '/') . '["`]?(?![\w$])/i', $sql) === 1, ARRAY_FILTER_USE_KEY), 0, self::MOST, true);
    }
}
