<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AiRequestStatus;
use App\Models\AiRequest;
use App\Services\Ai\AskAi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class RunAiTask implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 200;

    public function __construct(public string $aiRequestId)
    {
        $this->onQueue('ai');
    }

    public function handle(AskAi $ask): void
    {
        $request = AiRequest::query()->find($this->aiRequestId);

        if ($request !== null) {
            $ask->run($request);
        }
    }

    public function failed(?Throwable $exception): void
    {
        AiRequest::query()->whereKey($this->aiRequestId)->where('status', AiRequestStatus::Pending->value)->update(['status' => AiRequestStatus::Failed->value, 'error' => 'failed', 'updated_at' => now()]);
    }
}
