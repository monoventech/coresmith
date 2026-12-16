<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai\Tasks;

use App\Exceptions\AiBriefMissing;
use App\Models\AiRequest;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Services\Ai\Brief;
use App\Services\Ai\BriefScrubber;
use App\Services\Database\DatabaseData;
use App\Services\Database\DataColumn;
use App\Services\Database\DataTable;
use App\Services\Database\SqlAnswer;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use RuntimeException;

final class WriteQueryTask implements AiTaskHandler
{
    public const MOST_WORDS = 500;

    public const MOST_SQL = 4000;

    private const TABLE_BYTES = 24_000;

    private const READ_SECONDS = 30;

    private const ASIDES = '~--[^\n]*|/\*.*?\*/|\$(\w*)\$.*?\$\1\$|\'(?:[^\'\\\\]|\\\\.|\'\')*\'~s';

    private const READS = '/^\(*\s*(?:select|with|values|show|explain|describe|table)\b/i';

    private const CHANGES = '/^(?:insert|update|delete|replace|merge|truncate|create|alter|drop|refresh|comment)\b|\b(?:insert\s+into|update\s+(?:only\s+)?[\w$."`]+\s+(?:as\s+)?(?:[\w$]+\s+)?set|delete\s+from)\b/i';

    private const TABLES = '/\b(?:from|join|update|into)\s+(?:only\s+)?(?:(["`]?)([\w$]++)\1\s*\.\s*)?(["`]?)([\w$]++)\3(?!\s*\()/i';

    private const CTES = '/(?:\bwith\s+(?:recursive\s+)?|,\s*)["`]?([\w$]++)["`]?(?:\s*\([^()]*\))?\s+as\s+(?:(?:not\s+)?materialized\s+)?\(/i';

    private const NOT_TABLES = '/\b(?:extract|substring|trim|overlay)\s*\([^()]*\bfrom\b|\bdistinct\s+from\b|\bfor\s+(?:no\s+key\s+)?update\b|\bdo\s+update\b|\bon\s+update\b/i';

    public function __construct(private readonly DatabaseData $data, private readonly SSHConnectionManager $connections) {}

    public function brief(AiRequest $request): Brief
    {
        $database = $request->subject;

        if (!$database instanceof ManagedDatabase) {
            throw new AiBriefMissing('subject_gone');
        }

        $tables = $this->tables($database);

        if ($tables === []) {
            throw new AiBriefMissing('no_tables');
        }

        $input = (array) $request->input;
        $scrub = new BriefScrubber($database->application);
        $words = $scrub->text(trim((string) ($input['words'] ?? '')), self::MOST_WORDS * 4);
        $sql = trim((string) ($input['sql'] ?? ''));
        $version = DatabaseEngine::of($database->server, $database->type)->version;

        $text = implode("\n", array_filter([
            'Engine: ' . DatabaseEngine::nameOn($database->server, $database->type) . ($version === null ? '' : " {$version}"),
            "What they want: {$words}",
            $sql === '' ? null : "The SQL in their editor now, to change if they ask for that:\n" . $scrub->text($sql, self::MOST_SQL),
            '',
            'The tables of this database:',
            ...$this->listed($tables, "{$words} {$sql}"),
        ], fn(?string $part): bool => $part !== null));

        return new Brief($text, context: ['tables' => array_map(fn(DataTable $table): string => mb_strtolower($table->name), $tables)]);
    }

    public function instructions(): string
    {
        return implode("\n", [
            'You write one SQL statement for the database in the message, for the engine and version it names.',
            'Use only the tables and columns in the message, spelled exactly as they are there. Quote a name only when the engine needs it.',
            'Write a SELECT unless they clearly ask to add, change or delete something. A change names the rows it is for in a WHERE.',
            'When a SELECT could return many rows, end it with LIMIT 100, unless they ask for a total, a number of rows or all of them.',
            'Lay the statement out over several lines, without comments.',
            'Then say what it does in one or two short sentences for someone who does not read SQL, with anything you assumed, such as what a column means.',
            'If the tables cannot answer what they want, leave the SQL empty and say what is missing.',
            AnswerRules::DATA,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'sql' => $schema->string()->description('One SQL statement, or an empty string when the tables cannot answer it.')->required(),
            'says' => $schema->string()->description('What it does, in one or two short sentences.')->required(),
        ];
    }

    public function check(array $answer, Brief $brief): ?array
    {
        if (AnswerRules::echoes($answer, $this->instructions())) {
            return null;
        }

        $says = AnswerRules::text($answer['says'] ?? null, 400);
        $sql = is_string($answer['sql'] ?? null) ? trim((string) preg_replace('/^\s*```\w*\n?|\n?```\s*$/', '', $answer['sql'])) : '';
        $sql = rtrim($sql, "; \n\r\t");

        if ($says === '') {
            return null;
        }

        if ($sql === '') {
            return ['sql' => null, 'says' => $says, 'changes' => false];
        }

        $plain = trim((string) preg_replace(self::ASIDES, "''", $sql));
        $changes = preg_match(self::CHANGES, $plain) === 1;

        if (strlen($sql) > self::MOST_SQL || str_contains((string) preg_replace('/"[^"]*"|`[^`]*`/', '', $plain), ';') || (!$changes && preg_match(self::READS, $plain) !== 1) || $this->unknown($plain, (array) $brief->context['tables']) !== []) {
            return null;
        }

        return ['sql' => "{$sql};", 'says' => $says, 'changes' => $changes];
    }

    /**
     * @param  list<string>  $known
     * @return list<string>
     */
    private function unknown(string $plain, array $known): array
    {
        $plain = (string) preg_replace(self::NOT_TABLES, ' ', $plain);
        preg_match_all(self::CTES, $plain, $own);
        preg_match_all(self::TABLES, $plain, $named, PREG_SET_ORDER);
        $known = array_flip([...$known, ...array_map(mb_strtolower(...), $own[1]), 'lateral', 'select', 'unnest', 'dual']);

        return array_values(array_filter(
            array_map(fn(array $name): string => mb_strtolower($name[4]), array_filter($named, fn(array $name): bool => !in_array(mb_strtolower($name[2]), ['information_schema', 'pg_catalog', 'performance_schema'], true))),
            fn(string $name): bool => !isset($known[$name]) && !str_starts_with($name, 'pg_') && preg_match('/^create\s/i', $plain) !== 1,
        ));
    }

    /**
     * @param  list<DataTable>  $tables
     * @return list<string>
     */
    private function listed(array $tables, string $wanted): array
    {
        preg_match_all('/[\p{L}\d]{3,}/u', mb_strtolower(str_replace('_', ' ', $wanted)), $found);
        $words = array_unique(array_map(fn(string $word): string => rtrim($word, 's'), $found[0]));
        $weight = fn(DataTable $table): int => collect($words)->sum(fn(string $word): int => (str_contains(mb_strtolower($table->name), $word) ? 5 : 0) + collect($table->columns)->filter(fn(DataColumn $column): bool => str_contains(mb_strtolower($column->name), $word))->count());
        $sorted = collect($tables)->sortByDesc($weight)->values();
        $lines = [];
        $rest = [];
        $bytes = 0;

        foreach ($sorted as $table) {
            $name = ($table->schema === null ? '' : "{$table->schema}.") . $table->name;
            $line = $name . ($table->view ? ' (a view)' : ($table->rows === null ? '' : ", about {$table->rows} rows")) . ': ' . implode(', ', array_map(fn(DataColumn $column): string => "{$column->name} {$column->type}" . ($column->key === null ? '' : ' key'), $table->columns));
            $bytes += strlen($line);
            $bytes <= self::TABLE_BYTES ? $lines[] = $line : $rest[] = $name;
        }

        return $rest === [] ? $lines : [...$lines, 'Other tables, without their columns: ' . mb_strcut(implode(', ', $rest), 0, self::MOST_SQL)];
    }

    /**
     * @return list<DataTable>
     */
    private function tables(ManagedDatabase $database): array
    {
        $kept = $this->data->cached($database);

        if ($kept !== null || $database->server === null) {
            return $kept ?? [];
        }

        $connection = $this->connections->brief($database->server, self::READ_SECONDS);

        try {
            $read = $this->data->tables($connection, $database);

            return $read instanceof SqlAnswer ? [] : $read;
        } catch (RuntimeException) {
            return [];
        } finally {
            $connection->disconnect();
        }
    }
}
