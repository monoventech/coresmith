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
use App\Services\Deployment\DeployScript;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DeployScriptAiController extends Controller
{
    use AnswersAi;

    public function store(Request $request, Server $server, Application $application): JsonResponse
    {
        $this->authorize('update', $application);

        abort_unless($application->server_id === $server->id, 404);

        $validated = $request->validate([
            'script' => ['required', 'string', 'max:' . DeployScript::LIMIT, 'not_regex:/\x00/'],
        ], [
            'script.required' => 'Write a script first, then ask AI to improve it.',
            'script.max' => 'Keep the deploy script to 10,000 characters or fewer.',
            'script.not_regex' => 'The script has a null character in it. Remove it and ask again.',
        ]);

        return $this->askAi($request, $application->team()->firstOrFail(), AiTask::ReviewDeployScript, $application, ['script' => (string) DeployScript::normalize($validated['script'])]);
    }
}
