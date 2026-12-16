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
use App\Services\Database\QueryStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class QueryAiController extends Controller
{
    use AnswersAi;

    public function store(Request $request, Server $server, ManagedDatabase $database, QueryStats $stats): JsonResponse
    {
        $this->authorize('view', $database);

        abort_unless($database->server_id === $server->id && $database->importsData(), 404);

        $query = $request->validate(['query' => ['required', 'string', 'max:64']])['query'];
        $reading = $stats->cached($database);

        if ($reading !== null && !in_array($query, array_column($reading['queries'], 'id'), true)) {
            return response()->json(['status' => 'failed', 'error' => "That query isn't in the list any more. Reload the page."], 422);
        }

        return $this->askAi($request, $database->team()->firstOrFail(), AiTask::ExplainQuery, $database, ['query' => $query]);
    }
}
