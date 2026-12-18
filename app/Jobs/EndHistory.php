<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\OffsiteCleanupFailed;
use App\Exceptions\OffsiteListFailed;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Services\Database\History\DatabaseHistories;
use App\Services\Database\History\HistoryEngines;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\SSH\SSHConnectionManager;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class EndHistory implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 3;

    public int $timeout = 900;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public function __construct(public readonly DatabaseHistory $history)
    {
        $this->onQueue('server-tasks');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [KeepHistory::turn($this->history)->releaseAfter(10)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(SSHConnectionManager $connections, HistoryEngines $engines, DatabaseHistories $histories): void
    {
        $on = $this->history->server;

        if ($on !== null && !$on->trashed()) {
            if (DatabaseEngine::of($on, $this->history->type)->upgrading()) {
                $this->release(30);

                return;
            }

            $engines->for($this->history->type)->turnOff($connections->for($on));
            $connections->disconnect($on);
            app(DatabaseReplicas::class)->historyChanged($on, $this->history->type, false);
        }

        if (!$histories->end($this->history)) {
            $this->release(5);

            return;
        }

        $on !== null && activity()->performedOn($on)->withProperties(['engine' => $this->history->engine()])->log('history_turned_off');
    }

    public function failed(?Throwable $exception): void
    {
        $this->history->forceFill(['state' => DatabaseHistory::FAILED, 'error' => $exception instanceof OffsiteCleanupFailed || $exception instanceof OffsiteListFailed
            ? "Coresmith stopped keeping changes, but couldn't delete the copies from your bucket. Check the bucket's keys and permissions in Settings, Team, then turn this off again."
            : "Coresmith couldn't turn this off everywhere. Check the server is online, then turn it off again."])->save();
    }
}
