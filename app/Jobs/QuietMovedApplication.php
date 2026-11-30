<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ApplicationMove;
use App\Services\Deployment\ApplicationDetacher;
use App\Services\Moves\Servers\MoveSnapshot;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class QuietMovedApplication implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly ApplicationMove $move)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, ApplicationDetacher $detacher): void
    {
        $move = $this->move->fresh();
        $copy = $move === null || $move->state !== ApplicationMove::CUT_OVER ? null : MoveSnapshot::side($move, MoveSnapshot::FROM);
        $server = $copy?->server;

        if ($move === null || $copy === null || $server === null) {
            return;
        }

        try {
            $detacher->quiet($connections->for($server), $copy);
        } catch (Throwable $e) {
            report($e);
            $move->forceFill(['notes' => [...(array) $move->notes, 'quiet' => "{$server->name} didn't answer, so the old copy's cron jobs and workers may still run there until it's removed."]])->save();
        } finally {
            $connections->disconnect($server);
        }
    }
}
