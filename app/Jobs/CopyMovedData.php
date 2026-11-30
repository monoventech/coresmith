<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ApplicationMove;
use App\Services\Moves\Servers\AppMoves;
use App\Services\Moves\Servers\MoveData;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

final class CopyMovedData implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 1260;

    public const TRIES = 3;

    public function __construct(public readonly ApplicationMove $move)
    {
        $this->onQueue('server-tasks');
    }

    public static function lock(ApplicationMove $move): string
    {
        return 'app-move-copy:' . $move->getKey();
    }

    public function handle(MoveData $data, AppMoves $moves): void
    {
        $move = $this->move->fresh();

        if ($move === null || !$move->copying()) {
            return;
        }

        $lock = Cache::lock(self::lock($move), $this->timeout + 60);

        if (!$lock->get()) {
            return;
        }

        try {
            $this->step($move, $data, $moves);
        } catch (Throwable $e) {
            report($e);
            $data->clean($move);
            $moves->revert($move, ApplicationMove::FAILED, "Coresmith couldn't copy {$move->application?->name}'s data to {$move->toServer?->name}, so it stays on {$move->fromServer?->name}. " . Str::limit(trim($e->getMessage()), 400));
        } finally {
            $lock->release();
        }
    }

    private function step(ApplicationMove $move, MoveData $data, AppMoves $moves): void
    {
        if (((array) $move->notes)['cancel'] ?? false) {
            $data->clean($move);
            $moves->revert($move, ApplicationMove::CANCELLED);

            return;
        }

        if (!(((array) $move->notes)['paused'] ?? false)) {
            $data->pause($move);
            $move->forceFill(['notes' => [...(array) $move->notes, 'paused' => true]])->save();
        }

        $notes = (array) $move->notes;
        $done = array_values((array) ($notes['done'] ?? []));
        $next = collect((array) ($notes['steps'] ?? []))->first(fn(mixed $step): bool => is_string($step) && !in_array($step, $done, true));

        if ($next === null) {
            $data->clean($move);
            $moves->copied($move);

            return;
        }

        $tries = (array) ($notes['tries'] ?? []);
        $tries[$next] = (int) ($tries[$next] ?? 0) + 1;

        if ($tries[$next] > self::TRIES) {
            $data->clean($move);
            $moves->revert($move, ApplicationMove::FAILED, "Copying {$move->application?->name}'s data to {$move->toServer?->name} stopped partway " . self::TRIES . " times, so {$move->application?->name} stays on {$move->fromServer?->name}. Check that both servers have room and answer, then move it again.");

            return;
        }

        $move->forceFill(['notes' => [...$notes, 'tries' => $tries]])->save();
        $copy = $data->run($move, $next);
        $notes = (array) $move->fresh()?->notes;
        $created = array_values((array) ($notes['created'] ?? []));

        if ($copy !== null) {
            $created[] = ['copy' => $copy, 'source' => substr($next, strlen(MoveData::DATABASE))];
        }

        $move->forceFill(['notes' => [...$notes, 'done' => [...$done, $next], 'created' => $created]])->save();
        self::dispatch($move);
    }
}
