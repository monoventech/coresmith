<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Listeners;

use App\Events\DeploymentFailed;
use App\Events\DeploymentSucceeded;
use App\Models\ApplicationMove;
use App\Services\Moves\Servers\AppMoves;
use Illuminate\Contracts\Queue\ShouldQueue;

final class AdvanceApplicationMove implements ShouldQueue
{
    public string $queue = 'server-tasks';

    public int $tries = 1;

    public int $timeout = 120;

    public function handle(DeploymentSucceeded|DeploymentFailed $event): void
    {
        $move = ApplicationMove::query()->where('deployment_id', $event->deployment->getKey())->where('state', ApplicationMove::DEPLOYING)->first();

        if ($move === null) {
            return;
        }

        $moves = app(AppMoves::class);

        if ($event instanceof DeploymentSucceeded) {
            $moves->cutOver($move);

            return;
        }

        $moves->revert($move, ApplicationMove::FAILED, $event->deployment->failure_reason ?? "The deploy on {$move->toServer?->name} failed.");
    }
}
