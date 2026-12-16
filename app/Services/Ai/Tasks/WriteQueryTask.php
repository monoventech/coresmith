<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai\Tasks;

use App\Enums\DatabaseType;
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
use App\Services\Database\SqlShape;
use App\Services\Deployment\LogSanitizer;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use RuntimeException;

final class WriteQueryTask implements AiTaskHandler
{
    public const MOST_WORDS = 500;

    public const MOST_SQL = 4000;

    private const MOST_ANSWER = 8000;

    private const TABLE_BYTES = 24_000;

    private const ONE_TABLE_BYTES = 6_000;

    private const READ_SECONDS = 30;

    public function __construct(private readonly DatabaseData $data, private readonly SSHConnectionManager $connections) {}

    public function brief(AiRequest $request): Brief
    {
        $database = $request->subject;

        if (!$database instanceof ManagedDatabase) {
            throw new AiBriefMissing('subject_gone');
        }

        $tables = $this->tables($database) ?? throw new AiBriefMissing('tables_unread');

        if ($tables === []) {
            throw new AiBriefMissing('no_tables');
        }

        $input = (array) $request->input;
        $scrub = new BriefScrubber($database->application);
        $words = $scrub->text(trim((string) ($input['words'] ?? '')), self::MOST_WORDS * 4);
        $sql = SqlShape::withTexts(trim((string) ($input['sql'] ?? '')), $database->type, fn(string $text): string => app(LogSanitizer::class)->sanitize($text, $database->application) === $text ? $text : "'hidden-value'");
        $version = DatabaseEngine::of($database->server, $database->type)->version;

        $text = implode("\n", array_filter([
            'Engine: ' . DatabaseEngine::nameOn($database->server, $database->type) . ($version === null ? '' : " {$version}"),
            "What they want: {$words}",
            $sql === '' ? null : "The SQL in their editor now, to change if they ask for that:\n{$sql}",
            '',
            'The tables of this database:',
            ...$this->listed($tables, "{$words} {$sql}"),
        ], fn(?string $part): bool => $part !== null));

        return new Brief($text, context: ['type' => $database->type->value, 'tables' => array_map(fn(DataTable $table): string => mb_strtolower($table->name), $tables)]);
    }

    public function instructions(): string
    {
        return implode("\n", [
            'You write one SQL statement for the database in the message, for the engine and version it names.',
            'Use only the tables and columns in the message, spelled exactly as they are there. Quote a name only when the engine needs it.',
            'Write a SELECT unless they clearly ask to add, change or delete something. A change names the rows it is for in a WHERE.',
            'When a SELECT could return many rows, end it with LIMIT 100, unless they ask for a total, a number of rows or all of them.',
            "A value that reads 'hidden-value-1', with any number, stands for one they'd rather not show you. Keep it exactly like that wherever it still belongs.",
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

        $shape = SqlShape::of($sql, DatabaseType::from((string) ($brief->context['type'] ?? DatabaseType::Postgresql->value)));

        if (mb_strlen($sql) > self::MOST_ANSWER || !$shape->isOneStatement() || array_diff($shape->tables(), (array) $brief->context['tables']) !== []) {
            return null;
        }

        return ['sql' => "{$sql};", 'says' => $says, 'changes' => $shape->changes()];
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
            $line = $name . ($table->view ? ' (a view)' : ($table->rows === null ? '' : ", about {$table->rows} rows")) . ': ' . $this->columns($table);

            if ($bytes + strlen($line) > self::TABLE_BYTES) {
                $rest[] = $name;

                continue;
            }

            $bytes += strlen($line);
            $lines[] = $line;
        }

        return $rest === [] ? $lines : [...$lines, 'Other tables, without their columns: ' . mb_strcut(implode(', ', $rest), 0, self::MOST_SQL)];
    }

    private function columns(DataTable $table): string
    {
        $shown = [];
        $bytes = 0;

        foreach ($table->columns as $column) {
            $one = "{$column->name} {$column->type}" . ($column->key === null ? '' : ' key');
            $bytes += strlen($one) + 2;

            if ($bytes > self::ONE_TABLE_BYTES) {
                return implode(', ', $shown) . ' and ' . (count($table->columns) - count($shown)) . ' more columns';
            }

            $shown[] = $one;
        }

        return implode(', ', $shown);
    }

    /**
     * @return list<DataTable>|null
     */
    private function tables(ManagedDatabase $database): ?array
    {
        $kept = $this->data->cached($database);

        if ($kept !== null || $database->server === null) {
            return $kept;
        }

        $connection = $this->connections->brief($database->server, self::READ_SECONDS);

        try {
            $read = $this->data->tables($connection, $database);

            return $read instanceof SqlAnswer ? null : $read;
        } catch (RuntimeException) {
            return null;
        } finally {
            $connection->disconnect();
        }
    }
}
