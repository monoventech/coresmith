<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Pool;

use App\Events\FleetChanged;
use App\Jobs\KeepPool;
use App\Models\DatabasePool;
use App\Models\Server;
use App\Notifications\PoolTroubleNotification;
use App\Notifications\Preferences;
use App\Notifications\TeamNotifier;
use App\Services\SSH\SSHConnection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

final readonly class PoolWatch
{
    public const REPAIR_EVERY = 300;

    public const UPKEEP_EVERY = 86400;

    public function __construct(private PoolServer $server, private TeamNotifier $notifier) {}

    public function check(SSHConnection $connection): void
    {
        $server = $connection->server();
        $all = DatabasePool::onServer($server)->where('state', '!=', DatabasePool::FAILED)->get();
        $pools = $all->filter(fn(DatabasePool $pool): bool => $pool->running());

        if ($pools->isEmpty() || $all->contains(fn(DatabasePool $pool): bool => $pool->busy())) {
            return;
        }

        match ($this->server->runs($connection)) {
            true => $this->runs($server, $pools),
            false => $this->stopped($server, $pools),
            null => null,
        };
    }

    /**
     * @param  Collection<int, DatabasePool>  $pools
     */
    private function stopped(Server $server, Collection $pools): void
    {
        if (Cache::add("pool-repair:{$server->getKey()}", true, self::REPAIR_EVERY)) {
            KeepPool::dispatch($server);
        }

        $since = $pools->whereNotNull('down_since')->min('down_since');

        if ($since === null) {
            DatabasePool::query()->whereKey($pools->modelKeys())->update(['down_since' => now()]);
        } elseif (!$pools->contains(fn(DatabasePool $pool): bool => $pool->told)) {
            DatabasePool::query()->whereKey($pools->modelKeys())->update(['told' => true]);
            activity()->performedOn($server)->log('pool_not_running');
            $this->tell($server, new PoolTroubleNotification($server, false, $since, $pools->pluck('error')->filter()->first()));
        }
    }

    /**
     * @param  Collection<int, DatabasePool>  $pools
     */
    private function runs(Server $server, Collection $pools): void
    {
        $since = $pools->whereNotNull('down_since')->min('down_since');

        if ($since !== null) {
            DatabasePool::query()->whereKey($pools->modelKeys())->update(['down_since' => null, 'told' => false, 'error' => null]);

            if ($pools->contains(fn(DatabasePool $pool): bool => $pool->told)) {
                activity()->performedOn($server)->log('pool_running_again');
                $this->tell($server, new PoolTroubleNotification($server, true, $since));
            }
        } elseif (Cache::add("pool-upkeep:{$server->getKey()}", true, self::UPKEEP_EVERY)) {
            KeepPool::dispatch($server);
        }
    }

    private function tell(Server $server, PoolTroubleNotification $notification): void
    {
        FleetChanged::forServer($server);
        rescue(fn() => $this->notifier->send($server->team, Preferences::SERVER_ALERTS, $notification, about: $server));
    }
}
