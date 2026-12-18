<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\TestCopies;

use App\Enums\DatabaseType;
use App\Exceptions\HidingRefused;
use App\Models\ManagedDatabase;
use App\Services\Database\DataColumn;
use App\Services\Database\DataQueries;
use App\Services\Database\DataTable;
use App\Services\Database\MysqlDriver;
use App\Services\Database\PostgresDriver;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;
use Illuminate\Support\Str;

final readonly class DataHider
{
    public const SECONDS = 2400;

    private const POSTGRES_TEXT = ['text', 'character', 'citext'];

    private const MYSQL_TEXT = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];

    private const EMAILS = '/^(e_?mail|email_?address|.+_email)$/i';

    private const PEOPLE = '/(^|_)(users?|customers?|members?|people|persons?|contacts?|profiles?|accounts?|employees?|subscribers?|clients?|patients?|students?|authors?)$/i';

    private const PERSONAL = '/^(first_?name|last_?name|full_?name|name|surname|given_?name|family_?name|display_?name|nick_?name|phone|phone_?number|mobile|telephone|address|address_?line_?[12]|street|city|post_?code|zip|zip_?code|ip|ip_address|last_login_ip)$/i';

    private const MARK = 'coresmith-hiding';

    private const TRIGGER = 'coresmith-trigger';

    private const VIEW = 'coresmith-view';

    private const ENABLE = ['O' => 'ENABLE', 'R' => 'ENABLE REPLICA', 'A' => 'ENABLE ALWAYS'];

    public function __construct(private PostgresDriver $postgres, private MysqlDriver $mysql) {}

    public static function hideable(DatabaseType $type, DataColumn $column): bool
    {
        return $column->key === null && !str_ends_with($column->type, '[]') && $column->is($type === DatabaseType::Postgresql ? self::POSTGRES_TEXT : self::MYSQL_TEXT);
    }

    /**
     * @param  list<DataTable>  $tables
     * @return list<HiddenColumn>
     */
    public static function suggest(DatabaseType $type, array $tables): array
    {
        $suggested = [];

        foreach ($tables as $table) {
            foreach ($table->view || $table->foreign ? [] : $table->columns as $column) {
                $as = match (true) {
                    !self::hideable($type, $column) => null,
                    preg_match(self::EMAILS, $column->name) === 1 => HiddenColumn::EMAIL,
                    preg_match(self::PEOPLE, $table->name) === 1 && preg_match(self::PERSONAL, $column->name) === 1 => HiddenColumn::TEXT,
                    default => null,
                };

                $as === null || $suggested[] = new HiddenColumn($table->schema, $table->name, $column->name, $as);
            }
        }

        return $suggested;
    }

    /**
     * @param  list<HiddenColumn>  $hides
     */
    public static function facts(DatabaseType $type, array $hides): string
    {
        $text = fn(string $value): string => DataQueries::text($type, $value);
        $tables = implode(', ', array_unique(array_map(fn(HiddenColumn $hide): string => $type === DatabaseType::Postgresql ? "({$text($hide->schema ?? 'public')}, {$text($hide->table)})" : $text($hide->table), $hides)));

        if ($type === DatabaseType::Postgresql) {
            $wanted = implode(', ', array_map(fn(HiddenColumn $hide): string => "({$text($hide->schema ?? 'public')}, {$text($hide->table)}, {$text($hide->column)})", $hides));
            $hidden = "SELECT coalesce(p.relid::oid, c.oid) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace LEFT JOIN LATERAL pg_partition_tree(c.oid) p ON true WHERE (n.nspname, c.relname) IN ({$tables})";

            return "SELECT '" . self::MARK . " ' || json_build_array(nullif(c.table_schema, 'public'), c.table_name, c.column_name, c.character_maximum_length, c.is_nullable = 'YES') FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE' WHERE c.table_schema NOT IN ('pg_catalog', 'information_schema') AND c.table_schema !~ '^pg_' AND (c.data_type IN ('text', 'character varying', 'character') OR c.udt_name = 'citext') AND (c.table_schema, c.table_name, c.column_name) IN ({$wanted});\n"
                . "SELECT '" . self::TRIGGER . " ' || json_build_array(n.nspname, c.relname, t.tgname, t.tgenabled::text) FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE NOT t.tgisinternal AND t.tgenabled <> 'D' AND t.tgrelid IN ({$hidden}) ORDER BY n.nspname, c.relname, t.tgname;\n"
                . "WITH RECURSIVE uses (oid, depth) AS (SELECT r.ev_class, 1 FROM pg_depend d JOIN pg_rewrite r ON r.oid = d.objid WHERE d.classid = 'pg_rewrite'::regclass AND d.refclassid = 'pg_class'::regclass AND d.refobjid IN ({$hidden}) AND r.ev_class <> d.refobjid UNION SELECT r.ev_class, u.depth + 1 FROM uses u JOIN pg_depend d ON d.refclassid = 'pg_class'::regclass AND d.refobjid = u.oid AND d.classid = 'pg_rewrite'::regclass JOIN pg_rewrite r ON r.oid = d.objid WHERE r.ev_class <> u.oid AND u.depth < 50) "
                . "SELECT '" . self::VIEW . " ' || json_build_array(n.nspname, c.relname) FROM (SELECT oid, max(depth) AS depth FROM uses GROUP BY oid) u JOIN pg_class c ON c.oid = u.oid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind = 'm' AND c.relispopulated ORDER BY u.depth, n.nspname, c.relname;";
        }

        $wanted = implode(', ', array_map(fn(HiddenColumn $hide): string => "({$text($hide->table)}, {$text($hide->column)})", $hides));

        return "SELECT CONCAT('" . self::MARK . " ', JSON_ARRAY(NULL, c.TABLE_NAME, c.COLUMN_NAME, c.CHARACTER_MAXIMUM_LENGTH, c.IS_NULLABLE = 'YES')) FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE' WHERE c.TABLE_SCHEMA = DATABASE() AND c.DATA_TYPE IN ('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext') AND (c.TABLE_NAME, c.COLUMN_NAME) IN ({$wanted});\n"
            . "SELECT CONCAT('" . self::TRIGGER . " ', JSON_ARRAY(NULL, EVENT_OBJECT_TABLE, TRIGGER_NAME, 'O')) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_MANIPULATION = 'UPDATE' AND EVENT_OBJECT_TABLE IN ({$tables});";
    }

    /**
     * @param  list<HiddenColumn>  $hides
     * @return array<string, array{length: int|null, nullable: bool}>
     */
    public static function read(DatabaseType $type, array $hides, string $output): array
    {
        $found = [];
        $fold = fn(string $key): string => $type === DatabaseType::Mysql ? mb_strtolower($key) : $key;

        foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
            $row = str_starts_with($line, self::MARK . ' ') ? json_decode(substr($line, strlen(self::MARK) + 1), true) : null;

            if (is_array($row) && count($row) === 5) {
                $found[$fold((new HiddenColumn(is_string($row[0]) ? $row[0] : null, (string) $row[1], (string) $row[2], HiddenColumn::TEXT))->key())] = ['length' => is_numeric($row[3]) ? (int) $row[3] : null, 'nullable' => (bool) $row[4]];
            }
        }

        $facts = [];

        foreach ($hides as $hide) {
            isset($found[$fold($hide->key())]) && $facts[$hide->key()] = $found[$fold($hide->key())];
        }

        return $facts;
    }

    /**
     * @return list<list<mixed>>
     */
    public static function marked(string $output, string $mark): array
    {
        $rows = [];

        foreach (preg_split('/\r\n|\n|\r/', $output) ?: [] as $line) {
            $row = str_starts_with($line, $mark . ' ') ? json_decode(substr($line, strlen($mark) + 1), true) : null;
            is_array($row) && array_is_list($row) && $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param  list<HiddenColumn>  $hides
     * @param  array<string, array{length: int|null, nullable: bool}>  $facts
     * @param  list<list<mixed>>  $triggers
     * @param  list<list<mixed>>  $views
     */
    public static function statements(DatabaseType $type, array $hides, array $facts, string $salt, array $triggers = [], array $views = []): string
    {
        $postgres = $type === DatabaseType::Postgresql;
        $quote = fn(mixed $name): string => DataQueries::quote($type, (string) $name);
        $tables = [];

        foreach ($hides as $hide) {
            $tables[($hide->schema ?? '') . "\0" . $hide->table][] = $hide;
        }

        if (!$postgres) {
            $fired = array_map(fn(array $trigger): string => mb_strtolower((string) ($trigger[1] ?? '')), $triggers);
            uasort($tables, fn(array $a, array $b): int => (int) in_array(mb_strtolower($b[0]->table), $fired, true) <=> (int) in_array(mb_strtolower($a[0]->table), $fired, true));
        }

        $named = array_map(fn(array $columns): string => ($postgres ? $quote($columns[0]->schema ?? 'public') . '.' : '') . $quote($columns[0]->table), array_values($tables));
        $updates = array_map(function (array $columns, string $table) use ($type, $facts, $salt, $quote): string {
            $sets = implode(', ', array_map(fn(HiddenColumn $hide): string => $quote($hide->column) . ' = ' . self::value($type, $hide, $facts[$hide->key()] ?? ['length' => null, 'nullable' => true], $salt), $columns));

            return 'SELECT ' . DataQueries::text($type, self::MARK . ' ' . $columns[0]->table) . ";\nUPDATE {$table} SET {$sets};";
        }, array_values($tables), $named);

        if (!$postgres) {
            return "SET SESSION FOREIGN_KEY_CHECKS = 0;\nSTART TRANSACTION;\n" . implode("\n", $updates) . "\nCOMMIT;\n";
        }

        $relation = fn(array $row): string => $quote($row[0]) . '.' . $quote($row[1]);
        $off = array_map(fn(array $trigger): string => "ALTER TABLE ONLY {$relation($trigger)} DISABLE TRIGGER {$quote($trigger[2])};", $triggers);
        $on = array_map(fn(array $trigger): string => "ALTER TABLE ONLY {$relation($trigger)} " . (self::ENABLE[$trigger[3] ?? ''] ?? 'ENABLE') . " TRIGGER {$quote($trigger[2])};", $triggers);
        $refreshes = array_map(fn(array $view): string => 'SELECT ' . DataQueries::text($type, self::MARK . ' ' . $view[1]) . ";\nREFRESH MATERIALIZED VIEW {$relation($view)};", $views);
        $analyses = array_map(fn(string $name): string => "ANALYZE {$name};", [...$named, ...array_map($relation, $views)]);

        return implode("\n", [
            'BEGIN;',
            'SET LOCAL search_path = pg_catalog;',
            'SET LOCAL row_security = off;',
            ...$off,
            ...$updates,
            ...$on,
            ...($refreshes === [] ? [] : ['SET LOCAL search_path TO DEFAULT;', ...$refreshes]),
            'COMMIT;',
            ...$analyses,
        ]) . "\n";
    }

    /**
     * @param  list<HiddenColumn>  $hides
     */
    public function hide(SSHConnection $connection, ManagedDatabase $copy, array $hides, #[\SensitiveParameter] string $password): void
    {
        if ($hides === []) {
            return;
        }

        $type = $copy->type;
        $postgres = $type === DatabaseType::Postgresql;
        $reader = $postgres ? $this->postgres->reader((string) $copy->name) . ' -Atq' : $this->mysql->client() . ' -NBr -D ' . escapeshellarg((string) $copy->name);
        $read = $connection->executeWithInput($reader, self::facts($type, $hides), sudo: true);

        if (!$read->successful()) {
            throw new HidingRefused(null, self::said($read->output));
        }

        $facts = self::read($type, $hides, $read->output);
        $missing = collect($hides)->first(fn(HiddenColumn $hide): bool => !isset($facts[$hide->key()]));

        if ($missing !== null) {
            throw HidingRefused::missing($missing);
        }

        $statements = self::statements($type, $hides, $facts, Str::random(32), self::marked($read->output, self::TRIGGER), $postgres ? self::marked($read->output, self::VIEW) : []);
        $done = $postgres ? $this->asOwner($connection, $copy, $password, $statements) : $connection->executeWithInput($reader, $statements, sudo: true, timeout: self::SECONDS);

        if (!$done->successful()) {
            preg_match_all('/^' . self::MARK . ' (.+)$/m', $done->output, $marks);

            throw new HidingRefused(($marks[1] === [] ? null : end($marks[1])) ?: null, self::said($done->output));
        }
    }

    private function asOwner(SSHConnection $connection, ManagedDatabase $copy, #[\SensitiveParameter] string $password, string $statements): SSHResult
    {
        $name = (string) $copy->name;
        $user = (string) $copy->db_user;
        $port = (int) $copy->port;
        $passfile = trim($connection->execute('mktemp', sudo: true)->throw()->output);

        try {
            $connection->uploadContent($this->postgres->passfile($name, $user, $port, $password), $passfile);
            $connection->execute('chown nobody ' . escapeshellarg($passfile), sudo: true)->throw();

            return $connection->executeWithInput($this->postgres->owner($passfile, $port, $user, $name) . ' -Atq', $statements, timeout: self::SECONDS, sudo: true);
        } finally {
            $connection->execute('rm -f ' . escapeshellarg($passfile), sudo: true);
        }
    }

    private static function said(string $output): string
    {
        return preg_match('/^ERROR(?: \d+ \(\w+\))?(?: at line \d+)?:\s*(.+)$/m', $output, $error) === 1 ? Str::limit(trim($error[1]), 300) : 'it gave no reason';
    }

    /**
     * @param  array{length: int|null, nullable: bool}  $facts
     */
    private static function value(DatabaseType $type, HiddenColumn $hide, array $facts, string $salt): string
    {
        $postgres = $type === DatabaseType::Postgresql;
        $column = DataQueries::quote($type, $hide->column);
        $hash = $postgres ? 'left(md5(' . DataQueries::text($type, $salt) . " || {$column}::text), 16)" : 'LEFT(MD5(CONCAT(' . DataQueries::text($type, $salt) . ", {$column})), 16)";
        $value = match ($hide->as) {
            HiddenColumn::EMAIL => $postgres ? "'user_' || {$hash} || '@example.invalid'" : "CONCAT('user_', {$hash}, '@example.invalid')",
            HiddenColumn::EMPTY => $facts['nullable'] ? 'NULL' : "''",
            default => $postgres ? "'hidden_' || {$hash}" : "CONCAT('hidden_', {$hash})",
        };

        if ($hide->as === HiddenColumn::EMPTY) {
            return $value;
        }

        $value = $facts['length'] === null ? $value : ($postgres ? "left({$value}, {$facts['length']})" : "LEFT({$value}, {$facts['length']})");

        return "CASE WHEN {$column} IS NULL OR {$column} = '' THEN {$column} ELSE {$value} END";
    }
}
