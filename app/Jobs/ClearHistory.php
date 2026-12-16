<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\OffsiteCleanupFailed;
use App\Exceptions\OffsiteListFailed;
use App\Models\DatabaseHistory;
use App\Services\Database\History\DatabaseHistories;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ClearHistory implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly DatabaseHistory $history)
    {
        $this->onQueue('backups');
    }

    public function handle(DatabaseHistories $histories): void
    {
        try {
            $this->history->server?->trashed() === true ? $histories->end($this->history) : $histories->clear($this->history);
        } catch (OffsiteCleanupFailed | OffsiteListFailed $e) {
            $this->history->server?->team?->backupDestination?->forceFill(['cleanup_error' => mb_substr($e->getMessage(), 0, 500)])->save();
        }
    }
}
