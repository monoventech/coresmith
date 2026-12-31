<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Services;

use App\Enums\ServiceStatus;
use App\Models\Service;
use App\Services\Server\ProcessStates;
use App\Services\SSH\SSHConnection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class ServiceStates
{
    public function __construct(private readonly ServiceTrouble $trouble) {}

    public function read(SSHConnection $connection): void
    {
        $this->check($connection, $connection->server()->services()->where('status', ServiceStatus::Ready->value)->get());
    }

    /**
     * @param  Collection<int, Service>  $services
     */
    public function check(SSHConnection $connection, Collection $services): void
    {
        if ($services->isEmpty()) {
            return;
        }

        $units = $services->map(fn(Service $service): string => escapeshellarg($service->unit() . '.service'))->implode(' ');
        $output = $connection->execute('LC_ALL=C systemctl show --property=' . ProcessStates::PROPERTIES . ',Job ' . $units . ' 2>/dev/null || true', timeout: ProcessStates::SECONDS, record: false)->output;
        $readings = collect(ProcessStates::parse($output, Service::USER_PREFIX, missing: true))->keyBy('unit');

        foreach ($services as $service) {
            $reading = $readings->get($service->unit());

            if ($reading !== null) {
                $wasDown = $service->isDown();
                $this->record($service, $reading);
                $this->trouble->judge($service, $wasDown);
            }
        }
    }

    /**
     * @param  array{unit: string, active: string, sub: string, restarts: int, memory: int|null, since: int|null}  $reading
     */
    private function record(Service $service, array $reading): void
    {
        $now = now();

        $service->forceFill([
            'active_state' => $reading['active'],
            'sub_state' => $reading['sub'],
            'memory_bytes' => $reading['memory'],
            'restart_times' => $service->read_at === null ? [] : ProcessStates::restartTimes((array) $service->restart_times, $service->restarts, $reading['restarts'], $now->getTimestamp()),
            'restarts' => $reading['restarts'],
            'started_at' => $reading['since'] === null ? null : CarbonImmutable::createFromTimestamp($reading['since']),
            'read_at' => $now,
        ])->save();
    }
}
