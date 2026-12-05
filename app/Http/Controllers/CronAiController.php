<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiTask;
use App\Http\Controllers\Concerns\AnswersAi;
use App\Models\Application;
use App\Models\Server;
use App\Services\Ai\Tasks\WriteCronTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CronAiController extends Controller
{
    use AnswersAi;

    public function store(Request $request, Server $server, Application $application): JsonResponse
    {
        $this->authorize('update', $application);

        abort_unless($application->server_id === $server->id, 404);

        $validated = $request->validate(['words' => ['required', 'string', 'max:' . WriteCronTask::MAX_WORDS]]);

        return $this->askAi($request, $application->team()->firstOrFail(), AiTask::WriteCron, $application, ['words' => trim($validated['words'])]);
    }
}
