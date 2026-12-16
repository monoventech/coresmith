<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Exceptions\RedisRefused;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\SavedQuery;
use App\Models\Server;
use App\Services\Panel\Formats;

final class DataPresenter
{
    public const UNREACHABLE = 'unreachable';

    public const BLOCKED = 'blocked';

    public const GONE = 'gone';

    public function __construct(private readonly CoresmithDatabase $own) {}

    public function offers(ManagedDatabase $database): bool
    {
        return $database->importsData() && !$this->own->holds($database);
    }

    /**
     * @return array{kind: string, text: string, words: string|null}|null
     */
    public function blocked(Server $server, ManagedDatabase $database): ?array
    {
        $engine = $database->type === DatabaseType::Redis ? 'Redis' : DatabaseEngine::nameOn($server, $database->type);
        $text = match (true) {
            $database->restoring() => "Coresmith is putting data into {$database->name}. Come back when it's done.",
            $database->standing(DatabaseEngine::stoppedOn([$server->getKey()])) === ManagedDatabase::DOWN => "{$engine} on {$server->name} isn't running, so there's nothing to read.",
            $database->db_password === null && !$database->onSharedRedis() => "Coresmith doesn't have the password of {$database->name}. Rotate it on the database's page, then come back.",
            default => null,
        };

        return $text === null ? null : $this->trouble(self::BLOCKED, $text);
    }

    /**
     * @return array{kind: string, text: string, words: string|null}
     */
    public function unreachable(Server $server, bool $unsure = false): array
    {
        return $this->trouble(self::UNREACHABLE, $unsure
            ? "Coresmith lost touch with {$server->name}, so it doesn't know whether that was saved. Read the rows again before you try once more."
            : "Coresmith couldn't reach {$server->name}. Check it's online, then try again.");
    }

    /**
     * @return array{kind: string, text: string, words: string|null}
     */
    public function refusedByRedis(Server $server, RedisRefused $refused, bool $changing): array
    {
        $said = $refused->getMessage();

        return match (true) {
            $refused->late => $this->trouble(SqlAnswer::LATE, "Redis on {$server->name} took too long to answer, so Coresmith stopped waiting." . ($changing ? ' It may still have gone through, so read the keys again before you try once more.' : '')),
            str_contains($said, 'Could not connect') => $this->trouble(self::BLOCKED, "Redis on {$server->name} isn't answering. Check that it's running, then try again."),
            str_contains($said, 'NOAUTH'), str_contains($said, 'WRONGPASS'), str_contains($said, 'invalid password') => $this->trouble(SqlAnswer::SIGN_IN, "Redis on {$server->name} didn't accept the password Coresmith has. Rotate it on the database's page, then come back."),
            default => $this->trouble(SqlAnswer::REFUSED, 'Redis refused it.', $said === '' ? null : $said),
        };
    }

    /**
     * @return array{kind: string, text: string, words: string|null}
     */
    public function gone(string $table): array
    {
        return $this->trouble(self::GONE, "There's no table called {$table} any more.");
    }

    /**
     * @return array{kind: string, text: string, words: string|null}|null
     */
    public function troubleWith(SqlAnswer $answer, Server $server, ManagedDatabase $database): ?array
    {
        $seconds = SqlRunner::SECONDS;
        $engine = DatabaseEngine::nameOn($server, $database->type);

        return $answer->trouble === null ? null : $this->trouble($answer->trouble, match ($answer->trouble) {
            SqlAnswer::LATE => "It took longer than {$seconds} seconds, so Coresmith stopped it.",
            SqlAnswer::CHANGES => 'That changes data, and this page only reads until you allow changes.',
            SqlAnswer::COMMAND => "Commands that start with a backslash don't work here, only SQL does.",
            SqlAnswer::TOO_BIG => 'The result is too big to read here. Add a LIMIT, then run it again.',
            SqlAnswer::TOO_OLD => "PostgreSQL on {$server->name} is missing a security update this page needs. Install the server's package updates, then try again.",
            SqlAnswer::TOO_MUCH => "That's more than Coresmith can hand over at once. Filter the rows first, or download a backup from the database's page.",
            SqlAnswer::MOVED => "This row isn't as it was when you opened it, so nothing changed.",
            SqlAnswer::STOPPED => 'The database kept the row as it was. A trigger on the table may have stopped the change.',
            SqlAnswer::SIGN_IN => "{$engine} on {$server->name} didn't let Coresmith in as {$database->db_user}.",
            default => "{$engine} refused it.",
        }, in_array($answer->trouble, [SqlAnswer::SIGN_IN, SqlAnswer::REFUSED], true) ? $answer->error : null);
    }

    /**
     * @param  list<DataTable>  $tables
     * @return array{tables: list<array<string, mixed>>, more: bool}
     */
    public function tables(array $tables): array
    {
        return [
            'tables' => array_map(fn(DataTable $table): array => [...$table->toArray(), 'size' => $table->bytes === null ? null : Formats::bytes($table->bytes)], $tables),
            'more' => count($tables) >= DatabaseData::MOST_TABLES,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rows(DataTable $table, RowsAsked $asked, SqlAnswer $answer): array
    {
        $result = $answer->results[0] ?? new SqlResult([]);
        $before = ($asked->page - 1) * DatabaseData::PER_PAGE;
        $count = $answer->results[1]->rows[0][0] ?? null;
        $seen = $before + count($result->rows);
        $rows = $result->rows;
        $cut = [];

        foreach ($rows as $at => $row) {
            foreach ($row as $column => $cell) {
                if ($cell !== null && mb_strlen($cell) > DatabaseData::CHARACTERS) {
                    $rows[$at][$column] = mb_substr($cell, 0, DatabaseData::CHARACTERS);
                    $cut[] = [$at, $column];
                }
            }
        }

        return [
            'rows' => $rows,
            'cut' => $cut,
            'from' => $result->rows === [] ? 0 : $before + 1,
            'to' => $seen,
            'more' => $result->more || $answer->cut,
            'total' => match (true) {
                $count !== null => ['count' => (int) $count, 'exact' => true],
                !$result->more && !$answer->cut => ['count' => $seen, 'exact' => true],
                !$asked->filtered() && $table->rows !== null && $table->rows > $seen => ['count' => $table->rows, 'exact' => false],
                default => null,
            },
        ];
    }

    /**
     * @return list<array{id: string, name: string, sql: string|null}>
     */
    public function saved(ManagedDatabase $database): array
    {
        return $database->savedQueries()->get()
            ->sortBy(fn(SavedQuery $query): string => mb_strtolower($query->name), SORT_NATURAL)
            ->map(fn(SavedQuery $query): array => ['id' => $query->id, 'name' => $query->name, 'sql' => $query->sql])
            ->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function results(SqlAnswer $answer): array
    {
        return [
            'results' => array_map(fn(SqlResult $result): array => [
                'columns' => $result->columns,
                'rows' => $result->rows,
                'more' => $result->more,
                'done' => $this->done($result),
                'took' => $result->ms === null ? null : $this->took($result->ms),
            ], $answer->results),
            'notices' => $answer->notices,
            'cut' => $answer->cut,
            'open' => $answer->leftOpen(),
        ];
    }

    /**
     * @return list<string>
     */
    public function changed(SqlAnswer $answer): array
    {
        return array_values(array_filter(array_map(fn(SqlResult $result): ?string => in_array($result->verb, ['SELECT', 'SHOW', 'EXPLAIN', 'WITH', 'SET', 'BEGIN', 'START', 'START TRANSACTION', 'COMMIT', 'ROLLBACK', null], true) ? null : lcfirst($this->done($result)), $answer->results)));
    }

    private function done(SqlResult $result): string
    {
        $rows = $result->affected === null ? null : number_format($result->affected) . ($result->affected === 1 ? ' row' : ' rows');

        return match (true) {
            $rows !== null && in_array($result->verb, ['INSERT', 'REPLACE', 'COPY', 'LOAD'], true) => "{$rows} added",
            $rows !== null && in_array($result->verb, ['UPDATE', 'MERGE'], true) => "{$rows} changed",
            $rows !== null && $result->verb === 'DELETE' => "{$rows} deleted",
            $result->columns !== null => count($result->rows) . ($result->more ? '+' : '') . (count($result->rows) === 1 ? ' row' : ' rows'),
            default => ucfirst(strtolower((string) $result->verb)) . ' done',
        };
    }

    private function took(float $ms): string
    {
        return match (true) {
            $ms < 1 => 'under 1 ms',
            $ms < 1000 => round($ms) . ' ms',
            default => number_format($ms / 1000, 1) . ' s',
        };
    }

    /**
     * @return array{kind: string, text: string, words: string|null}
     */
    private function trouble(string $kind, string $text, ?string $words = null): array
    {
        return ['kind' => $kind, 'text' => $text, 'words' => $words];
    }
}
