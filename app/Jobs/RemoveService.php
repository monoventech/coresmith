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
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

final class RemoveService implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly Service $service, public readonly ServiceStatus $before)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, ServiceManager $services): void
    {
        $service = $this->service;
        $server = $service->server;

        if ($server === null || $service->trashed()) {
            return;
        }

        $service->changeLock()->block(InstallService::LOCK_WAIT_SECONDS, function () use ($connections, $services, $service, $server): void {
            try {
                $services->remove($connections->for($server), $service, $this->before === ServiceStatus::Ready);
            } finally {
                $connections->disconnect($server);
            }
        });

        $service->forceFill(['variables' => null])->save();
        $service->delete();

        activity()->performedOn($service)->log('service_deleted');
        FleetChanged::forService($service);
    }

    public function failed(?Throwable $exception): void
    {
        $this->service->forceFill([
            'status' => $this->before,
            'error' => $exception instanceof ServiceSetupFailed
                ? Str::limit($exception->getMessage(), 490)
                : "Coresmith couldn't delete it from {$this->serverName()}, so it's still there. Check the server is online, then delete it again.",
        ])->save();

        FleetChanged::forService($this->service);
    }

    private function serverName(): string
    {
        return $this->service->server?->name ?? 'its server';
    }
}
