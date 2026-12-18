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
            foreach ($table->view ? [] : $table->columns as $column) {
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

        if ($type === DatabaseType::Postgresql) {
            $wanted = implode(', ', array_map(fn(HiddenColumn $hide): string => "({$text($hide->schema ?? 'public')}, {$text($hide->table)}, {$text($hide->column)})", $hides));

            return "SELECT '" . self::MARK . " ' || json_build_array(nullif(c.table_schema, 'public'), c.table_name, c.column_name, c.character_maximum_length, c.is_nullable = 'YES') FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE' WHERE c.table_schema NOT IN ('pg_catalog', 'information_schema') AND c.table_schema !~ '^pg_' AND (c.data_type IN ('text', 'character varying', 'character') OR c.udt_name = 'citext') AND (c.table_schema, c.table_name, c.column_name) IN ({$wanted});";
        }

        $wanted = implode(', ', array_map(fn(HiddenColumn $hide): string => "({$text($hide->table)}, {$text($hide->column)})", $hides));

        return "SELECT CONCAT('" . self::MARK . " ', JSON_ARRAY(NULL, c.TABLE_NAME, c.COLUMN_NAME, c.CHARACTER_MAXIMUM_LENGTH, c.IS_NULLABLE = 'YES')) FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE' WHERE c.TABLE_SCHEMA = DATABASE() AND c.DATA_TYPE IN ('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext') AND (c.TABLE_NAME, c.COLUMN_NAME) IN ({$wanted});";
    }

    /**
     * @param  list<HiddenColumn>  $hides
     * @return array<string, array{length: int|null, nullable: bool}>
     */
    public static function read(DatabaseType $type, array $hides, string $output): array
    {
        $found = [];
        $fold = fn(string $key): string => $type === DatabaseType::Mysql ? mb_strtolower($key) : $key;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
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
     * @param  list<HiddenColumn>  $hides
     * @param  array<string, array{length: int|null, nullable: bool}>  $facts
     */
    public static function statements(DatabaseType $type, array $hides, array $facts, string $salt): string
    {
        $postgres = $type === DatabaseType::Postgresql;
        $tables = [];

        foreach ($hides as $hide) {
            $tables[($hide->schema ?? '') . "\0" . $hide->table][] = $hide;
        }

        $statements = array_map(function (array $columns) use ($type, $postgres, $facts, $salt): string {
            $first = $columns[0];
            $table = ($postgres ? DataQueries::quote($type, $first->schema ?? 'public') . '.' : '') . DataQueries::quote($type, $first->table);
            $sets = implode(', ', array_map(fn(HiddenColumn $hide): string => DataQueries::quote($type, $hide->column) . ' = ' . self::value($type, $hide, $facts[$hide->key()] ?? ['length' => null, 'nullable' => true], $salt), $columns));
            $mark = DataQueries::text($type, self::MARK . ' ' . $first->table);

            return "SELECT {$mark};\nUPDATE {$table} SET {$sets};";
        }, array_values($tables));

        return $postgres
            ? "BEGIN;\nSET LOCAL session_replication_role = replica;\n" . implode("\n", $statements) . "\nCOMMIT;\n"
            : "SET SESSION FOREIGN_KEY_CHECKS = 0;\nSTART TRANSACTION;\n" . implode("\n", $statements) . "\nCOMMIT;\n";
    }

    /**
     * @param  list<HiddenColumn>  $hides
     */
    public function hide(SSHConnection $connection, ManagedDatabase $copy, array $hides): void
    {
        if ($hides === []) {
            return;
        }

        $type = $copy->type;
        $name = (string) $copy->name;
        $client = $type === DatabaseType::Postgresql ? $this->postgres->reader($name) . ' -Atq' : $this->mysql->client() . ' -NB -D ' . escapeshellarg($name);
        $read = $connection->executeWithInput($client, self::facts($type, $hides), sudo: true);

        if (!$read->successful()) {
            throw new HidingRefused(null, self::said($read->output));
        }

        $facts = self::read($type, $hides, $read->output);
        $missing = collect($hides)->first(fn(HiddenColumn $hide): bool => !isset($facts[$hide->key()]));

        if ($missing !== null) {
            throw HidingRefused::missing($missing);
        }

        $done = $connection->executeWithInput($client, self::statements($type, $hides, $facts, Str::random(32)), sudo: true, timeout: self::SECONDS);

        if (!$done->successful()) {
            preg_match_all('/^' . self::MARK . ' (.+)$/m', $done->output, $marks);

            throw new HidingRefused(($marks[1] === [] ? null : end($marks[1])) ?: null, self::said($done->output));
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
