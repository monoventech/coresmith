<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Enums\RowTest;

final class DataQueries
{
    private const BINARY_BYTES = 64;

    private const COMPARED_AS_TEXT = ['json', 'xml'];

    public function tables(DatabaseType $type, int $tables, int $columns): string
    {
        return $type === DatabaseType::Postgresql ? <<<SQL
            SELECT json_build_object(
                'schema', nullif(n.nspname, 'public'), 'name', c.relname, 'view', c.relkind IN ('v', 'm'), 'foreign', c.relkind = 'f',
                'rows', CASE WHEN c.relkind = 'p' THEN (SELECT sum(greatest(leaf.reltuples, 0))::bigint FROM pg_partition_tree(c.oid) part JOIN pg_class leaf ON leaf.oid = part.relid WHERE part.isleaf) WHEN c.reltuples >= 0 THEN c.reltuples::bigint END,
                'bytes', CASE c.relkind WHEN 'p' THEN (SELECT coalesce(sum(pg_total_relation_size(part.relid)), 0)::bigint FROM pg_partition_tree(c.oid) part) WHEN 'v' THEN NULL WHEN 'f' THEN NULL ELSE pg_total_relation_size(c.oid) END,
                'columns', (SELECT json_agg(json_build_array(a.attname, format_type(a.atttypid, a.atttypmod), (SELECT k.place FROM pg_index i, unnest(i.indkey::int2[]) WITH ORDINALITY k (number, place) WHERE i.indrelid = c.oid AND i.indisprimary AND k.number = a.attnum AND k.place <= i.indnkeyatts)) ORDER BY a.attnum) FROM pg_attribute a WHERE a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped)
            )
            FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind IN ('r', 'p', 'v', 'm', 'f') AND NOT c.relispartition AND n.nspname <> 'information_schema' AND n.nspname !~ '^pg_'
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
                AND has_schema_privilege(n.oid, 'USAGE') AND has_table_privilege(c.oid, 'SELECT')
            ORDER BY n.nspname <> 'public', n.nspname, c.relname LIMIT {$tables};
            SQL : <<<SQL
            SELECT JSON_OBJECT('name', TABLE_NAME, 'view', TABLE_TYPE LIKE '%VIEW', 'rows', TABLE_ROWS, 'bytes', DATA_LENGTH + INDEX_LENGTH) AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME LIMIT {$tables};
            SELECT JSON_ARRAY(TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IF(COLUMN_KEY = 'PRI', ORDINAL_POSITION, NULL)) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION LIMIT {$columns};
            SQL;
    }

    public function rows(DatabaseType $type, DataTable $table, RowsAsked $asked, int $characters, int $perPage): string
    {
        return $this->cells($type, $table, $characters)
            . $this->clause(' WHERE ', $this->matching($type, $table, $asked, 't.'))
            . $this->clause(' ORDER BY ', $this->order($type, $table, $asked, 't.'))
            . ' LIMIT ' . ($perPage + 1) . ' OFFSET ' . (($asked->page - 1) * $perPage) . ';';
    }

    public function starter(DatabaseType $type, DataTable $table, RowsAsked $asked, int $perPage): string
    {
        $from = ($table->schema === null ? '' : self::quote($type, $table->schema) . '.') . self::quote($type, $table->name);

        return "SELECT *\nFROM {$from}"
            . $this->clause("\nWHERE ", $this->matching($type, $table, $asked))
            . $this->clause("\nORDER BY ", $this->order($type, $table, $asked))
            . "\nLIMIT {$perPage};";
    }

    public function export(DatabaseType $type, DataTable $table, RowsAsked $asked, int $rows): string
    {
        $postgres = $type === DatabaseType::Postgresql;
        $rest = " FROM {$this->table($type, $table)} t" . $this->clause(' WHERE ', $this->matching($type, $table, $asked, 't.')) . $this->clause(' ORDER BY ', $this->order($type, $table, $asked, 't.')) . " LIMIT {$rows}";

        if ($postgres) {
            return 'COPY (SELECT ' . implode(', ', array_map(fn(DataColumn $column): string => 't.' . self::quote($type, $column->name), $table->columns)) . "{$rest}) TO STDOUT WITH (FORMAT csv, HEADER true);";
        }

        $heads = implode(',', array_map(fn(DataColumn $column): string => '"' . str_replace('"', '""', $column->name) . '"', $table->columns));
        $cells = implode(", ',', ", array_map(function (DataColumn $column) use ($type): string {
            $name = 't.' . self::quote($type, $column->name);
            $text = match (true) {
                $column->binary($type) => "CONCAT('0x', LOWER(HEX({$name})))",
                $column->is(['bit']) => "BIN({$name} + 0)",
                $column->shape() => "ST_AsText({$name})",
                default => "REPLACE(CAST({$name} AS CHAR), '\"', '\"\"')",
            };

            return "IF({$name} IS NULL, '', CONCAT('\"', {$text}, '\"'))";
        }, $table->columns));

        return "SELECT {$this->literal($type, $heads)};\nSELECT CONCAT({$cells}){$rest};";
    }

    public function count(DatabaseType $type, DataTable $table, RowsAsked $asked): string
    {
        return "SELECT COUNT(*) FROM {$this->table($type, $table)} t" . $this->clause(' WHERE ', $this->matching($type, $table, $asked, 't.')) . ';';
    }

    /**
     * @param  list<string>  $values
     */
    public function row(DatabaseType $type, DataTable $table, array $values, int $characters): string
    {
        return $this->cells($type, $table, $characters) . ' WHERE ' . implode(' AND ', $this->keyed($type, $table, $values)) . ' LIMIT 1;';
    }

    /**
     * @param  list<string>  $key
     * @param  array<string, string|null>  $before
     * @param  array<string, string|null>  $set
     */
    public function change(DatabaseType $type, DataTable $table, array $key, array $before, array $set): string
    {
        $postgres = $type === DatabaseType::Postgresql;
        $of = $this->rowOf($type, $table);
        $same = array_map(function (string $name) use ($type, $postgres, $before, $of): string {
            $column = "{$of}." . self::quote($type, $name);
            $was = $this->value($type, $before[$name] ?? null);

            return $postgres ? "{$column}::text IS NOT DISTINCT FROM {$was}" : "CAST({$column} AS CHAR) COLLATE utf8mb4_bin <=> {$was}";
        }, array_keys($set));
        $where = implode(' AND ', [...$this->keyed($type, $table, $key, $of), ...$same]);
        $values = implode(', ', array_map(fn(string $name, ?string $value): string => self::quote($type, $name) . " = {$this->value($type, $value)}", array_keys($set), $set));

        return $this->alone($type, $table, $where, 'UPDATE ' . $this->table($type, $table) . ($postgres ? ' t' : '') . " SET {$values} WHERE {$where}" . ($postgres ? ';' : ' LIMIT 1;'));
    }

    /**
     * @param  list<string>  $key
     */
    public function remove(DatabaseType $type, DataTable $table, array $key): string
    {
        $postgres = $type === DatabaseType::Postgresql;
        $where = implode(' AND ', $this->keyed($type, $table, $key, $this->rowOf($type, $table)));

        return $this->alone($type, $table, $where, 'DELETE FROM ' . $this->table($type, $table) . ($postgres ? ' t' : '') . " WHERE {$where}" . ($postgres ? ';' : ' LIMIT 1;'));
    }

    /**
     * @param  array<string, string|null>  $set
     */
    public function add(DatabaseType $type, DataTable $table, array $set): string
    {
        if ($set === []) {
            return "INSERT INTO {$this->table($type, $table)} " . ($type === DatabaseType::Postgresql ? 'DEFAULT VALUES;' : '() VALUES ();');
        }

        $names = implode(', ', array_map(fn(string $name): string => self::quote($type, $name), array_keys($set)));
        $values = implode(', ', array_map(fn(?string $value): string => $this->value($type, $value), $set));

        return "INSERT INTO {$this->table($type, $table)} ({$names}) VALUES ({$values});";
    }

    private function alone(DatabaseType $type, DataTable $table, string $where, string $change): string
    {
        $postgres = $type === DatabaseType::Postgresql;

        return ($postgres ? 'BEGIN' : 'START TRANSACTION') . ";\nSELECT 1 AS found FROM {$this->table($type, $table)}" . ($postgres ? ' t' : '') . " WHERE {$where} FOR UPDATE;\n{$change}\nCOMMIT;";
    }

    private function rowOf(DatabaseType $type, DataTable $table): string
    {
        return $type === DatabaseType::Postgresql ? 't' : $this->table($type, $table);
    }

    /**
     * @param  list<string>  $key
     * @return list<string>
     */
    private function keyed(DatabaseType $type, DataTable $table, array $key, string $of = 't'): array
    {
        return array_map(fn(DataColumn $column, string $value): string => "{$of}." . self::quote($type, $column->name) . " = {$this->literal($type, $value, $column)}", $table->key(), $key);
    }

    private function value(DatabaseType $type, ?string $value): string
    {
        return $value === null ? 'NULL' : $this->literal($type, $value);
    }

    private function cells(DatabaseType $type, DataTable $table, int $characters): string
    {
        $cells = array_map(fn(DataColumn $column): string => "{$this->readable($type, $column, $characters + 1)} AS " . self::quote($type, $column->name), $table->columns);

        return 'SELECT ' . implode(', ', $cells) . " FROM {$this->table($type, $table)} t";
    }

    private function readable(DatabaseType $type, DataColumn $column, int $characters): string
    {
        $name = 't.' . self::quote($type, $column->name);
        $bytes = self::BINARY_BYTES;

        return match (true) {
            $type === DatabaseType::Postgresql => $column->binary($type)
                ? "'0x' || encode(substring({$name} FROM 1 FOR {$bytes}), 'hex') || CASE WHEN octet_length({$name}) > {$bytes} THEN '... (' || octet_length({$name}) || ' bytes)' ELSE '' END"
                : "left({$name}::text, {$characters})",
            $column->binary($type) => "CONCAT('0x', LOWER(HEX(LEFT({$name}, {$bytes}))), IF(LENGTH({$name}) > {$bytes}, CONCAT('... (', LENGTH({$name}), ' bytes)'), ''))",
            $column->is(['bit']) => "BIN({$name} + 0)",
            $column->shape() => "LEFT(ST_AsText({$name}), {$characters})",
            default => "LEFT(CAST({$name} AS CHAR), {$characters})",
        };
    }

    private function clause(string $word, string $rest): string
    {
        return $rest === '' ? '' : $word . $rest;
    }

    private function order(DatabaseType $type, DataTable $table, RowsAsked $asked, string $of = ''): string
    {
        $sort = $table->column($asked->sort);
        $columns = [...($sort === null ? [] : [$sort]), ...array_filter($table->key(), fn(DataColumn $column): bool => $column !== $sort)];

        return implode(', ', array_map(fn(DataColumn $column): string => $of . self::quote($type, $column->name) . ($asked->descending ? ' DESC' : ' ASC'), $columns));
    }

    private function matching(DatabaseType $type, DataTable $table, RowsAsked $asked, string $of = ''): string
    {
        $column = $table->column($asked->column);

        if ($column === null || $asked->test === null) {
            return '';
        }

        $postgres = $type === DatabaseType::Postgresql;
        $name = $of . self::quote($type, $column->name);
        $text = $postgres ? "{$name}::text" : "CAST({$name} AS CHAR) COLLATE utf8mb4_unicode_ci";
        $same = $postgres && $column->is(self::COMPARED_AS_TEXT) ? $text : $name;
        $value = $this->literal($type, $asked->value, $column);
        $escaped = preg_replace('/[|%_\\\\]/', '|$0', $asked->value);
        $like = ($postgres ? 'ILIKE ' : 'LIKE ') . $this->literal($type, ($asked->test === RowTest::Has ? '%' : '') . $escaped . '%') . ($escaped === $asked->value ? '' : " ESCAPE '|'");

        return match ($asked->test) {
            RowTest::Is => "{$same} = {$value}",
            RowTest::Not => $postgres ? "{$same} IS DISTINCT FROM {$value}" : "NOT ({$same} <=> {$value})",
            RowTest::Has, RowTest::Starts => "{$text} {$like}",
            RowTest::More => "{$name} > {$value}",
            RowTest::Less => "{$name} < {$value}",
            RowTest::Nothing => "{$name} IS NULL",
            RowTest::Something => "{$name} IS NOT NULL",
        };
    }

    private function table(DatabaseType $type, DataTable $table): string
    {
        return ($type === DatabaseType::Postgresql ? self::quote($type, $table->schema ?? 'public') . '.' : '') . self::quote($type, $table->name);
    }

    public static function quote(DatabaseType $type, string $name): string
    {
        $mark = $type === DatabaseType::Postgresql ? '"' : '`';

        return $mark . str_replace($mark, $mark . $mark, $name) . $mark;
    }

    private function literal(DatabaseType $type, string $value, ?DataColumn $column = null): string
    {
        $postgres = $type === DatabaseType::Postgresql;

        if ($column?->binary($type) && preg_match('/^(?:0x|\\\\x)?((?:[0-9a-f]{2})*)$/iD', $value, $hex) === 1) {
            return $postgres ? "'\\x{$hex[1]}'" : "x'{$hex[1]}'";
        }

        return self::text($type, $value);
    }

    public static function text(DatabaseType $type, string $value): string
    {
        if (!str_contains($value, '\\')) {
            return "'" . str_replace("'", "''", $value) . "'";
        }

        return $type === DatabaseType::Postgresql ? "E'" . str_replace(['\\', "'"], ['\\\\', "''"], $value) . "'" : "_utf8mb4 x'" . bin2hex($value) . "'";
    }
}
