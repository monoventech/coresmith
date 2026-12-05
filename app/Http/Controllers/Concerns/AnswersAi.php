<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Enums\AiTask;
use App\Models\AiRequest;
use App\Models\Team;
use App\Services\Ai\AiRequests;
use App\Services\Panel\AiPresenter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait AnswersAi
{
    /**
     * @param  array<string, mixed>  $input
     */
    private function askAi(Request $request, Team $team, AiTask $task, Model $subject, array $input = []): JsonResponse
    {
        $asked = app(AiRequests::class)->ask($team, $request->user(), $task, $subject, $input, $request->boolean('again'));

        return response()->json($asked instanceof AiRequest ? AiPresenter::request($asked, $request->user()) : AiPresenter::off($asked, $request->user(), $team));
    }
}
