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
use App\Services\Teams\TeamAccess;

final readonly class PoolPresenter
{
    public function __construct(private DatabasePools $pools, private TeamAccess $access) {}

    /**
     * @return array{state: string, changing: bool, stopped: bool, error: string|null, mode: string, size: int, usual: int, fewest: int, most: int, port: int, to_deploy: list<string>, more_to_deploy: int, can_change: bool}|null
     */
    public function for(User $user, ManagedDatabase $database): ?array
    {
        $mayChange = $user->can('configure', $database);
        $pool = $database->pool;

        if (!$this->pools->belongsOn($database) || ($pool === null && !$mayChange)) {
            return null;
        }

        $most = $this->pools->most($database);
        $waiting = $pool?->running() ? $this->pools->toDeploy($pool) : collect();
        $seen = $waiting->filter(fn(Application $application): bool => $this->access->canSeeApplication($user, $application));

        return [
            'state' => $pool->state ?? 'off',
            'changing' => (bool) $pool?->changing,
            'stopped' => $pool?->down_since !== null,
            'error' => $pool?->error,
            'mode' => ($pool->mode ?? $this->pools->suits($database))->value,
            'size' => $pool->size ?? min(DatabasePools::USUAL, $most),
            'usual' => min(DatabasePools::USUAL, $most),
            'fewest' => DatabasePools::FEWEST,
            'most' => $most,
            'port' => DatabasePool::PORT,
            'to_deploy' => $seen->pluck('name')->values()->all(),
            'more_to_deploy' => $waiting->count() - $seen->count(),
            'can_change' => $mayChange,
        ];
    }
}
