<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\Cache;

final class DatabaseData
{
    public const PER_PAGE = 50;

    public const MOST_TABLES = 500;

    public const CHARACTERS = 1_000;

    public const ALL_CHARACTERS = 200_000;

    private const MOST_COLUMNS = 10_000;

    private const CACHE_SECONDS = 600;

    private const COUNTED_BYTES = 67_108_864;

    public function __construct(private readonly SqlRunner $sql, private readonly DataQueries $queries) {}

    /**
     * @return list<DataTable>|null
     */
    public function cached(ManagedDatabase $database): ?array
    {
        $kept = Cache::get($this->key($database));

        return is_array($kept) ? array_map(DataTable::from(...), array_values($kept)) : null;
    }

    public function forget(ManagedDatabase $database): void
    {
        Cache::forget($this->key($database));
    }

    /**
     * @return list<DataTable>|SqlAnswer
     */
    public function tables(SSHConnection $connection, ManagedDatabase $database): array|SqlAnswer
    {
        $answer = $this->sql->run($connection, $database, $this->queries->tables($database->type, self::MOST_TABLES, self::MOST_COLUMNS), rows: self::MOST_COLUMNS);

        if ($answer->failed()) {
            return $answer;
        }

        $tables = array_map(DataTable::from(...), $database->type === DatabaseType::Postgresql ? $this->read($answer, 0) : $this->joined($this->read($answer, 0), $this->read($answer, 1)));
        Cache::put($this->key($database), array_map(fn(DataTable $table): array => $table->toArray(), $tables), self::CACHE_SECONDS);

        return $tables;
    }

    public function rows(SSHConnection $connection, ManagedDatabase $database, DataTable $table, RowsAsked $asked): SqlAnswer
    {
        $sql = $this->queries->rows($database->type, $table, $asked, self::CHARACTERS, self::PER_PAGE);

        if ($table->bytes !== null && $table->bytes <= self::COUNTED_BYTES) {
            $sql .= "\n" . $this->queries->count($database->type, $table, $asked);
        }

        $answer = $this->sql->run($connection, $database, $sql, rows: self::PER_PAGE);

        return $answer->failed() && $answer->results !== [] ? new SqlAnswer(array_slice($answer->results, 0, 1)) : $answer;
    }

    public function starter(ManagedDatabase $database, DataTable $table, RowsAsked $asked): string
    {
        return $this->queries->starter($database->type, $table, $asked, self::PER_PAGE);
    }

    /**
     * @param  list<string>  $key
     */
    public function row(SSHConnection $connection, ManagedDatabase $database, DataTable $table, array $key): SqlAnswer
    {
        return $this->sql->run($connection, $database, $this->queries->row($database->type, $table, $key, self::ALL_CHARACTERS), rows: 1);
    }

    /**
     * @param  list<string>  $key
     * @param  array<string, string|null>  $before
     * @param  array<string, string|null>  $set
     */
    public function change(SSHConnection $connection, ManagedDatabase $database, DataTable $table, array $key, array $before, array $set): SqlAnswer
    {
        $answer = $this->sql->run($connection, $database, $this->queries->change($database->type, $table, $key, $before, $set), changes: true);

        if ($answer->failed() || $this->stopped($database, $answer)) {
            return $answer->failed() ? $answer : new SqlAnswer(trouble: SqlAnswer::STOPPED);
        }

        $now = array_map(fn(DataColumn $column, string $value): string => $set[$column->name] ?? $value, $table->key(), $key);

        return $answer->found() ? $this->row($connection, $database, $table, $now) : new SqlAnswer(trouble: SqlAnswer::MOVED);
    }

    /**
     * @param  array<string, string|null>  $set
     */
    public function add(SSHConnection $connection, ManagedDatabase $database, DataTable $table, array $set): SqlAnswer
    {
        return $this->sql->run($connection, $database, $this->queries->add($database->type, $table, $set), changes: true);
    }

    /**
     * @param  list<string>  $key
     */
    public function remove(SSHConnection $connection, ManagedDatabase $database, DataTable $table, array $key): SqlAnswer
    {
        $answer = $this->sql->run($connection, $database, $this->queries->remove($database->type, $table, $key), changes: true);

        return match (true) {
            $answer->failed() => $answer,
            $this->stopped($database, $answer) => new SqlAnswer(trouble: SqlAnswer::STOPPED),
            $answer->found() => $answer,
            default => new SqlAnswer(trouble: SqlAnswer::MOVED),
        };
    }

    private function stopped(ManagedDatabase $database, SqlAnswer $answer): bool
    {
        return $database->type === DatabaseType::Postgresql && $answer->found() && collect($answer->results)->contains(fn(SqlResult $result): bool => in_array($result->verb, ['UPDATE', 'DELETE'], true) && $result->affected === 0);
    }

    public function run(SSHConnection $connection, ManagedDatabase $database, string $sql, bool $changes): SqlAnswer
    {
        try {
            return $this->sql->run($connection, $database, $sql, $changes);
        } finally {
            if ($changes) {
                $this->forget($database);
            }
        }
    }

    private function key(ManagedDatabase $database): string
    {
        return "database:{$database->getKey()}:tables";
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function read(SqlAnswer $answer, int $result): array
    {
        $rows = array_map(fn(array $row): mixed => json_decode((string) ($row[0] ?? ''), true), $answer->results[$result]->rows ?? []);

        return array_values(array_filter($rows, is_array(...)));
    }

    /**
     * @param  list<array<array-key, mixed>>  $tables
     * @param  list<array<array-key, mixed>>  $columns
     * @return list<array<string, mixed>>
     */
    private function joined(array $tables, array $columns): array
    {
        $of = [];
        $cut = count($columns) >= self::MOST_COLUMNS ? $columns[count($columns) - 1][0] : null;

        foreach ($columns as [$table, $name, $type, $key]) {
            $of[$table][] = [$name, $type, $table === $cut ? null : $key];
        }

        return array_map(fn(array $table): array => [...$table, 'columns' => $of[$table['name']] ?? []], $tables);
    }
}
