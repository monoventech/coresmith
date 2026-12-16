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
use App\Services\Database\QueryPresenter;
use App\Services\Database\QueryStats;
use App\Services\Database\QueryTables;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use RuntimeException;

final class ExplainQueryTask implements AiTaskHandler
{
    private const MAX_BYTES = 8000;

    private const READ_SECONDS = 30;

    private const INDEX = '/^CREATE (?:UNIQUE )?INDEX (?:CONCURRENTLY )?(?:IF NOT EXISTS )?["`]?\w+["`]? ON (?:["`]?\w+["`]?\.)?["`]?(\w+)["`]? (?:USING \w+ ?)?\([^;]+\)(?: WHERE [^;]+)?;?$/i';

    public function __construct(private readonly QueryStats $stats, private readonly QueryTables $tables, private readonly SSHConnectionManager $connections) {}

    public function brief(AiRequest $request): Brief
    {
        $database = $request->subject;
        $reading = $database instanceof ManagedDatabase ? $this->stats->cached($database) ?? $this->stats->refresh($database) : null;
        $query = collect($reading['queries'] ?? [])->firstWhere('id', (string) (((array) $request->input)['query'] ?? ''));

        if (!$database instanceof ManagedDatabase || $query === null) {
            throw new AiBriefMissing('query_gone');
        }

        [$tables, $plan] = $this->read($database, $query['sql']);
        $scrub = new BriefScrubber($database->application);
        $calls = max(1, $query['calls']);

        $text = implode("\n", array_filter([
            'A query is taking a lot of time in a database on the user\'s own server.',
            'Engine: ' . DatabaseEngine::nameOn($database->server, $database->type),
            "It ran {$query['calls']} times, " . QueryPresenter::time($query['total'] / $calls) . ' on average, and returns or changes ' . (int) round($query['rows'] / $calls) . ' rows each time.',
            $query['examined'] === null ? null : 'It reads ' . (int) round($query['examined'] / $calls) . ' rows each time' . (($query['scans'] ?? 0) > 0 ? ', and no index was used.' : '.'),
            '',
            'The query, with its values left out:',
            $scrub->text($query['sql'], self::MAX_BYTES),
            '',
            $tables === [] ? 'Coresmith could not read the tables it uses.' : 'The tables it uses:',
            ...array_map(fn(string $table, array $facts): string => "{$table}, about {$facts['rows']} rows\n  columns: " . implode(', ', $facts['columns']) . "\n  indexes: " . (implode('; ', $facts['indexes']) ?: 'none'), array_keys($tables), $tables),
            $plan === null ? null : "\nPostgreSQL's plan for it, made without running it:\n" . $scrub->text($plan, self::MAX_BYTES),
        ], fn(?string $part): bool => $part !== null));

        return new Brief($text, context: ['tables' => array_keys($tables), 'postgres' => $database->type === DatabaseType::Postgresql]);
    }

    public function instructions(): string
    {
        return implode("\n", [
            'You explain why a database query is slow, and how to make it faster.',
            'Say why in at most two sentences, using the numbers, the tables and the plan when there is one. Then give one to four short steps, each under 300 characters, with the one that helps most first.',
            'If an index would help, write the one CREATE INDEX statement that helps most, on a table from the message, and leave out any the table already has. For PostgreSQL use CREATE INDEX CONCURRENTLY. If no index helps, leave it empty.',
            'Suggest changing the query or the app only where that helps more than an index, for example fewer columns, a limit, or one query instead of many.',
            'If the query is already as fast as it can be and only runs often, say that.',
            AnswerRules::DATA,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cause' => $schema->string()->description('Why the query is slow, in at most two sentences.')->required(),
            'steps' => $schema->array()->items($schema->string())->min(1)->max(4)->description('One to four steps that make it faster.')->required(),
            'index' => $schema->string()->description('One CREATE INDEX statement, or an empty string when no index helps.')->required(),
        ];
    }

    public function check(array $answer, Brief $brief): ?array
    {
        if (AnswerRules::echoes($answer, $this->instructions())) {
            return null;
        }

        $cause = AnswerRules::text($answer['cause'] ?? null, 600);
        $steps = AnswerRules::steps($answer['steps'] ?? null, 4);

        if ($cause === '' || $steps === []) {
            return null;
        }

        return ['cause' => $cause, 'steps' => $steps, 'index' => $this->index(AnswerRules::text($answer['index'] ?? null, 500), (array) $brief->context['tables'])];
    }

    /**
     * @param  list<string>  $tables
     */
    private function index(string $index, array $tables): ?string
    {
        $known = array_map(mb_strtolower(...), $tables);

        return preg_match(self::INDEX, $index, $match) === 1 && in_array(mb_strtolower($match[1]), $known, true) ? rtrim($index, ';') . ';' : null;
    }

    /**
     * @return array{0: array<string, array{rows: int, columns: list<string>, indexes: list<string>}>, 1: string|null}
     */
    private function read(ManagedDatabase $database, string $sql): array
    {
        try {
            $connection = $this->connections->brief($database->server, self::READ_SECONDS);

            try {
                return [$this->tables->in($connection, $database, $sql), $this->tables->plan($connection, $database, $sql)];
            } finally {
                $connection->disconnect();
            }
        } catch (RuntimeException) {
            return [[], null];
        }
    }
}
