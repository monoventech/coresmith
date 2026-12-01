<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Events\FleetChanged;
use App\Models\Server;
use App\Models\ServerTunnel;
use App\Services\Tunnel\TunnelSync;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class RouteTunnelHosts implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 1;

    public int $timeout = 120;

    public function __construct(public readonly Server $server)
    {
        $this->onQueue('server-tasks');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [SyncServerTunnel::overlap($this->server)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function handle(TunnelSync $sync): void
    {
        $tunnel = ServerTunnel::query()->where('server_id', $this->server->getKey())->first();

        if ($tunnel === null || $tunnel->state !== ServerTunnel::OPEN) {
            return;
        }

        try {
            $routed = $sync->routeChanges($tunnel);
        } catch (Throwable $failed) {
            report($failed);
            $routed = false;
        }

        if (!$routed) {
            SyncServerTunnel::dispatch($this->server);

            return;
        }

        FleetChanged::forServer($this->server);
    }

    public static function whenCarrying(?Server $server): void
    {
        if ($server !== null && ServerTunnel::query()->where('server_id', $server->getKey())->where('state', ServerTunnel::OPEN)->exists()) {
            self::dispatch($server);
        }
    }
}
