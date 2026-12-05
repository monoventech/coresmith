<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Enums\AiTier;
use App\Jobs\RunAiTask;
use App\Models\AiRequest;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

final class AiRequests
{
    public const PENDING_MINUTES = 5;

    public function __construct(private readonly ModelSource $source, private readonly AskAi $ask) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function ask(Team $team, User $user, AiTask $task, Model $subject, array $input = [], bool $again = false): AiRequest|AiStatus
    {
        $status = $this->source->status($team);

        if (!$status->isOn()) {
            return $status;
        }

        $hash = hash('sha256', implode("\0", [$task->value, $subject->getMorphClass(), (string) $subject->getKey(), (string) json_encode($input)]));

        return Cache::lock("ai-request:{$hash}", 10)->block(5, function () use ($team, $user, $task, $subject, $input, $again, $hash): AiRequest {
            $latest = AiRequest::query()->forSubject($subject, $task)->where('team_id', $team->getKey())->where('input_hash', $hash)->latest()->latest('id')->first();

            if (!$again && $latest !== null && ($latest->status === AiRequestStatus::Done || ($latest->status === AiRequestStatus::Pending && $latest->created_at?->gt(now()->subMinutes(self::PENDING_MINUTES))))) {
                return $latest;
            }

            $avoid = $again ? collect((array) ($latest?->attempts ?? []))->where('outcome', 'answered')->pluck('ref')->filter()->values()->all() : [];

            $request = AiRequest::query()->create([
                'team_id' => $team->getKey(),
                'user_id' => $user->getKey(),
                'task' => $task,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => $subject->getKey(),
                'input' => [...$input, ...($avoid === [] ? [] : ['avoid' => $avoid])],
                'input_hash' => $hash,
                'status' => AiRequestStatus::Pending,
            ]);

            if ($task->tier() === AiTier::Small) {
                return $this->ask->run($request, inline: true);
            }

            RunAiTask::dispatch($request->id);

            return $request;
        });
    }
}
