<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Listeners;

use App\Events\DeploymentSucceeded;
use App\Jobs\KeepPool;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use Illuminate\Database\Eloquent\Builder;

final class SettlePoolsAfterDeploy
{
    public function handle(DeploymentSucceeded $event): void
    {
        $application = $event->deployment->application;

        if ($application === null) {
            return;
        }

        ManagedDatabase::query()->with('server')
            ->where(fn(Builder $databases) => $databases->where('server_id', $application->server_id)->orWhereHas('applications', fn(Builder $apps) => $apps->whereKey($application->getKey())))
            ->whereHas('pool', fn(Builder $pool) => $pool->where('state', DatabasePool::ENDING))
            ->get()->pluck('server')->filter()->unique('id')
            ->each(fn($server) => KeepPool::dispatch($server));
    }
}
