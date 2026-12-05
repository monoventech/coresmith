<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiTask;
use App\Http\Controllers\Concerns\AnswersAi;
use App\Jobs\ReadAppLogs;
use App\Models\Application;
use App\Models\Server;
use App\Services\Ai\Tasks\ExplainErrorsTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class ApplicationErrorsAiController extends Controller
{
    use AnswersAi;

    public function store(Request $request, Server $server, Application $application): JsonResponse
    {
        $this->authorize('viewLogs', $application);

        abort_unless($application->server_id === $server->id, 404);

        $validated = $request->validate([
            'window' => ['required', 'string', 'max:8'],
            'q' => ['nullable', 'string', 'max:200'],
            'around' => ['nullable', 'integer'],
            'sources' => ['nullable', 'array', 'max:20'],
            'sources.*' => ['string', 'max:64'],
        ]);

        $input = ['window' => $validated['window'], 'q' => (string) ($validated['q'] ?? ''), 'around' => $validated['around'] ?? null, 'sources' => array_values($validated['sources'] ?? [])];
        $query = ExplainErrorsTask::query($input);
        $cached = Cache::get(ReadAppLogs::cacheKey($application, $query));
        $moments = collect(is_array($cached) ? (array) ($cached['entries'] ?? []) : [])
            ->filter(fn(mixed $entry): bool => is_array($entry) && ($entry['level'] ?? null) === 'error' && ExplainErrorsTask::moment($entry) !== null && $query->wants((string) ($entry['source'] ?? '')))
            ->map(fn(array $entry): int => (int) ExplainErrorsTask::moment($entry));

        if ($moments->isEmpty()) {
            return response()->json(['status' => 'failed', 'error' => 'There are no errors on screen to explain.'], 422);
        }

        return $this->askAi($request, $application->team()->firstOrFail(), AiTask::ExplainErrors, $application, [...$input, 'from' => $moments->min(), 'to' => $moments->max()]);
    }
}
