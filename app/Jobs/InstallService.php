<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ServiceStatus;
use App\Events\FleetChanged;
use App\Exceptions\ServiceSetupFailed;
use App\Models\Service;
use App\Services\Services\ServiceManager;
use App\Services\Services\ServiceStates;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

final class InstallService implements ShouldQueue
{
    use Queueable;

    public const SETTLE_SECONDS = 2;

    public const LOCK_WAIT_SECONDS = 30;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 1260;

    public function __construct(public readonly Service $service)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, ServiceManager $services, ServiceStates $states): void
    {
        $service = $this->service;
        $server = $service->server;

        if ($server === null || $service->trashed()) {
            return;
        }

        $service->changeLock()->block(self::LOCK_WAIT_SECONDS, function () use ($connections, $services, $states, $service, $server): void {
            try {
                $connection = $connections->for($server);

                $services->install($connection, $service, function (string $step) use ($service): void {
                    $service->forceFill(['step' => $step])->save();
                    FleetChanged::forService($service);
                });

                $service->forceFill(['status' => ServiceStatus::Ready, 'step' => null, 'error' => null])->save();

                if ($service->wanted) {
                    Sleep::for(self::SETTLE_SECONDS)->seconds();
                    $states->check($connection, collect([$service]));
                }
            } finally {
                $connections->disconnect($server);
            }
        });

        activity()->performedOn($service)->log('service_ready');
        FleetChanged::forService($service);
    }

    public function failed(?Throwable $exception): void
    {
        $this->service->forceFill([
            'status' => ServiceStatus::Failed,
            'step' => null,
            'error' => $exception instanceof ServiceSetupFailed ? Str::limit($exception->getMessage(), 490) : null,
        ])->save();

        activity()->performedOn($this->service)->log('service_setup_failed');
        FleetChanged::forService($this->service);
    }
}
