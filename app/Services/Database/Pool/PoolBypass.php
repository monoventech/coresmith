<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Pool;

use App\Enums\ApplicationType;
use App\Enums\PoolMode;
use App\Models\Application;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use Illuminate\Database\Eloquent\Builder;

final class PoolBypass
{
    private const SWAP = 'for name in $(compgen -e); do case "${!name}" in %1$d) export "$name=%2$d" ;; *:%1$d*) export "$name=${!name//:%1$d/:%2$d}" ;; esac; done; ';

    public static function around(Application $application, string $commands): string
    {
        $database = self::database($application);

        return $database === null ? $commands : sprintf(self::SWAP, DatabasePool::PORT, (int) $database->port) . $commands;
    }

    public static function database(Application $application): ?ManagedDatabase
    {
        return $application->type === ApplicationType::Php ? null : $application->databases()->whereHas('pool', fn(Builder $pool) => $pool->where('mode', PoolMode::Transaction)->whereIn('state', DatabasePool::RUNNING))->first();
    }
}
