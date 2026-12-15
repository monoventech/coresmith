<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ServiceAction;
use App\Enums\ServiceStatus;
use App\Events\FleetChanged;
use App\Models\Service;
use App\Services\Services\ServiceManager;
use App\Services\Services\ServiceStates;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Sleep;
use Throwable;

final class ChangeService implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 300;

    public const LOCK_WAIT_SECONDS = 90;

    public function __construct(public readonly Service $service, public readonly ServiceAction $action)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, ServiceManager $services, ServiceStates $states): void
    {
        $service = $this->service;
        $server = $service->server;

        if ($server === null) {
            return;
        }

        $service->changeLock()->block(self::LOCK_WAIT_SECONDS, function () use ($connections, $services, $states, $service, $server): void {
            $service->refresh();

            if ($service->trashed() || $service->status !== ServiceStatus::Ready) {
                return;
            }

            try {
                $connection = $connections->for($server);

                if ($this->action === ServiceAction::Apply) {
                    $services->write($connection, $service);
                }

                if ($service->wanted) {
                    $services->start($connection, $service);
                    Sleep::for(InstallService::SETTLE_SECONDS)->seconds();
                } else {
                    $services->stop($connection, $service);
                }

                $service->forceFill(['error' => null])->save();
                $states->check($connection, collect([$service]));
            } finally {
                $connections->disconnect($server);
            }
        });

        FleetChanged::forService($service);
    }

    public function failed(?Throwable $exception): void
    {
        $this->service->forceFill(['error' => "Coresmith couldn't {$this->action->verb()} it on {$this->serverName()}. Check the server is online, then try again."])->save();

        FleetChanged::forService($this->service);
    }

    private function serverName(): string
    {
        return $this->service->server?->name ?? 'its server';
    }
}
