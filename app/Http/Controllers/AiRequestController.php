<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiTask;
use App\Models\AiRequest;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Panel\AiPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AiRequestController extends Controller
{
    public function show(Request $request, AiRequest $aiRequest): JsonResponse
    {
        $this->visible($request, $aiRequest);

        return response()->json(AiPresenter::request($aiRequest, $request->user()));
    }

    public function rating(Request $request, AiRequest $aiRequest): JsonResponse
    {
        $this->visible($request, $aiRequest);

        $validated = $request->validate(['rating' => ['required', 'in:up,down']]);

        if ($aiRequest->rating === null) {
            $aiRequest->forceFill(['rating' => $validated['rating']])->save();
        }

        return response()->json(['rating' => $aiRequest->rating]);
    }

    private function visible(Request $request, AiRequest $aiRequest): void
    {
        $user = $request->user();
        $subject = $aiRequest->subject;

        abort_unless($aiRequest->team_id === $this->currentTeam()?->id, 404);

        $allowed = match (true) {
            $aiRequest->task === AiTask::SuggestSetup => $aiRequest->user_id === $user->getKey(),
            $subject instanceof Deployment => $subject->application !== null && $user->can('viewLogs', $subject->application),
            $subject instanceof Application => $user->can($aiRequest->task === AiTask::ExplainErrors ? 'viewLogs' : 'update', $subject),
            $subject instanceof Server => $user->can('view', $subject),
            $subject instanceof ManagedDatabase => $user->can($aiRequest->task === AiTask::WriteQuery ? 'viewCredentials' : 'view', $subject),
            default => false,
        };

        abort_unless($allowed, 404);
    }
}
