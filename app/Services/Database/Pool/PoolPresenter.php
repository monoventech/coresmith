<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Pool;

use App\Models\Application;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Services\Deployment\AppSettings;
use App\Services\Teams\TeamAccess;

final readonly class PoolPresenter
{
    public function __construct(private DatabasePools $pools, private TeamAccess $access, private AppSettings $settings) {}

    /**
     * @return array{state: string, changing: bool, stopped: bool, error: string|null, mode: string, size: int, usual: int, fewest: int, most: int, port: int, to_restart: list<string>, more_to_restart: int, restarting: bool, can_restart: bool, to_edit: list<string>, can_change: bool}|null
     */
    public function for(User $user, ManagedDatabase $database): ?array
    {
        $mayChange = $user->can('configure', $database);
        $pool = $database->pool;

        if (!$this->pools->belongsOn($database) || ($pool === null && !$mayChange)) {
            return null;
        }

        $most = $this->pools->most($database);
        $waiting = $pool?->running() ? $this->pools->toRestart($pool) : collect();
        $visible = fn(Application $application): bool => $this->access->canSeeApplication($user, $application);
        $seen = $waiting->filter($visible);
        $stuck = $pool?->stuck() === true;

        return [
            'state' => $stuck ? DatabasePool::FAILED : ($pool->state ?? 'off'),
            'changing' => $pool?->changing === true && $pool->busy(),
            'stopped' => $pool?->down_since !== null,
            'error' => $stuck ? 'Setting it up stopped before it finished.' : $pool?->error,
            'mode' => ($pool->mode ?? $this->pools->suits($database))->value,
            'size' => $pool->size ?? min(DatabasePools::USUAL, $most),
            'usual' => min(DatabasePools::USUAL, $most),
            'fewest' => DatabasePools::FEWEST,
            'most' => $most,
            'port' => DatabasePool::PORT,
            'to_restart' => $seen->pluck('name')->values()->all(),
            'more_to_restart' => $waiting->count() - $seen->count(),
            'restarting' => $waiting->contains(fn(Application $application): bool => ($this->settings->state($application)['state'] ?? null) === AppSettings::RESTARTING),
            'can_restart' => $seen->contains(fn(Application $application): bool => $user->can('update', $application)),
            'to_edit' => $pool === null ? [] : $this->pools->toEdit($pool)->filter($visible)->pluck('name')->values()->all(),
            'can_change' => $mayChange,
        ];
    }
}
