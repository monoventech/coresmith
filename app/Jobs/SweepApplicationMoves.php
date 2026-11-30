<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Models\ApplicationMove;
use App\Services\Moves\Servers\AppMoves;
use App\Services\Moves\Servers\MoveSnapshot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SweepApplicationMoves implements ShouldQueue
{
    use Queueable;

    public const LOST_MINUTES = 10;

    public const RETRY_MINUTES = 60;

    public const COPY_IDLE_MINUTES = 30;

    public int $tries = 1;

    public int $timeout = 120;

    public function handle(AppMoves $moves): void
    {
        ApplicationMove::query()->where('state', ApplicationMove::DEPLOYING)->with(['deployment', 'toServer'])->each(function (ApplicationMove $move) use ($moves): void {
            $deployment = $move->deployment;

            match (true) {
                $deployment === null && $move->deployment_id === null && $move->updated_at?->lte(now()->subMinutes(self::LOST_MINUTES)) === true => self::again($move),
                $deployment === null && $move->deployment_id !== null => $moves->revert($move, ApplicationMove::FAILED, "The deploy on {$move->toServer?->name} was removed, so the move stopped."),
                $deployment?->status === DeploymentStatus::Succeeded => $moves->cutOver($move),
                $deployment?->status === DeploymentStatus::Cancelled => $moves->revert($move, ApplicationMove::CANCELLED),
                $deployment?->status === DeploymentStatus::Failed => $moves->revert($move, ApplicationMove::FAILED, $deployment->failure_reason ?? "The deploy on {$move->toServer?->name} failed."),
                default => null,
            };
        });

        ApplicationMove::query()->where('state', ApplicationMove::COPYING)->where('updated_at', '<=', now()->subMinutes(self::COPY_IDLE_MINUTES))->each(function (ApplicationMove $move): void {
            $move->touch();
            CopyMovedData::dispatch($move);
        });

        ApplicationMove::query()->where('state', ApplicationMove::CUT_OVER)->each(function (ApplicationMove $move) use ($moves): void {
            if (self::waiting($move) && $moves->settled($move)) {
                $moves->finish($move);
            }
        });

        ApplicationMove::query()->whereIn('state', [ApplicationMove::FAILED, ApplicationMove::CANCELLED])->whereNotNull('notes')->each(function (ApplicationMove $move): void {
            if ((((array) $move->notes)['clear'] ?? null) === MoveSnapshot::TO && self::waiting($move)) {
                ClearMovedApplication::dispatch($move, MoveSnapshot::TO);
            }
        });
    }

    private static function again(ApplicationMove $move): void
    {
        $move->touch();
        MoveApplication::dispatch($move);
    }

    private static function waiting(ApplicationMove $move): bool
    {
        $tried = ((array) $move->notes)['clear_tried_at'] ?? null;

        return !is_string($tried) || now()->subMinutes(self::RETRY_MINUTES)->gte($tried);
    }
}
