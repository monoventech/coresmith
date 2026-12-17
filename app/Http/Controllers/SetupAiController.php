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
use App\Services\Ai\Tasks\SuggestSetupTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class SetupAiController extends Controller
{
    use AnswersAi;

    public function create(Request $request, Server $server): JsonResponse
    {
        $this->authorize('view', $server);
        $this->authorize('create', [Application::class, $server->team]);

        return $this->askAi($request, $server->team()->firstOrFail(), AiTask::SuggestSetup, $server, $this->input($request));
    }

    public function edit(Request $request, Server $server, Application $application): JsonResponse
    {
        $this->authorize('update', $application);

        abort_unless($application->server_id === $server->id, 404);

        return $this->askAi($request, $application->team()->firstOrFail(), AiTask::SuggestSetup, $application, $this->input($request));
    }

    /**
     * @return array{detection: string, fields: list<string>}
     */
    private function input(Request $request): array
    {
        $validated = $request->validate([
            'detection' => ['required', 'string', 'regex:/^[a-z0-9]{32}\z/'],
            'fields' => ['required', 'array', 'min:1', 'max:' . count(SuggestSetupTask::FIELDS)],
            'fields.*' => ['string', Rule::in(SuggestSetupTask::FIELDS)],
        ]);

        return ['detection' => $validated['detection'], 'fields' => array_values(array_unique($validated['fields']))];
    }
}
