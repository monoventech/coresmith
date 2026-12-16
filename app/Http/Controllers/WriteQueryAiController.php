<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiTask;
use App\Http\Controllers\Concerns\AnswersAi;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Ai\Tasks\WriteQueryTask;
use App\Services\Database\DatabaseData;
use App\Services\Database\DataPresenter;
use App\Services\Database\DataTable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WriteQueryAiController extends Controller
{
    use AnswersAi;

    public function store(Request $request, Server $server, ManagedDatabase $database, DataPresenter $presenter, DatabaseData $data): JsonResponse
    {
        $this->authorize('viewCredentials', $database);
        abort_unless($database->server_id === $server->id && $presenter->offers($database), 404);

        $asked = $request->validate([
            'words' => ['required', 'string', 'min:3', 'max:' . WriteQueryTask::MOST_WORDS],
            'sql' => ['nullable', 'string', 'max:' . WriteQueryTask::MOST_SQL],
        ], ['words.*' => 'Say what you want in a sentence, up to ' . WriteQueryTask::MOST_WORDS . ' characters.']);

        $tables = $data->cached($database);

        return $this->askAi($request, $database->team()->firstOrFail(), AiTask::WriteQuery, $database, array_filter([
            'words' => $asked['words'],
            'sql' => $asked['sql'] ?? null,
            'tables' => $tables === null ? null : hash('xxh32', (string) json_encode(array_map(fn(DataTable $table): array => [$table->schema, $table->name, $table->columns], $tables))),
        ]));
    }
}
