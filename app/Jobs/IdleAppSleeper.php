<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Enums\PowerState;
use App\Enums\ServerStatus;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Panel\SmartToggles;
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

final class IdleAppSleeper implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct()
    {
        $this->onQueue('default');
    }

    public function handle(SSHConnectionManager $connections, ProcessManager $processes): void
    {
        Application::query()
            ->where('power_state', PowerState::Active->value)
            ->where('idle_timeout_minutes', '>', 0)
            ->whereNotNull('last_request_at')
            ->whereNotNull('current_release')
            ->whereHas('server', fn(Builder $server): Builder => $server->where('status', ServerStatus::Active->value)->whereNull('unreachable_since')->whereNull('pending_host_key_fingerprint'))
            ->whereDoesntHave('deployments', fn(Builder $deployment): Builder => $deployment->whereIn('status', [DeploymentStatus::Pending->value, DeploymentStatus::Running->value]))
            ->whereDoesntHave('moves', fn(Builder $move): Builder => $move->whereIn('state', ApplicationMove::ACTIVE))
            ->withMax('deployments', 'finished_at')
            ->get()
            ->filter(fn(Application $application): bool => SmartToggles::canSleep($application)
                && $this->lastActive($application)->addMinutes((int) $application->idle_timeout_minutes)->isPast()
                && !CloudTask::running($application->server))
            ->each(fn(Application $application) => rescue(function () use ($connections, $processes, $application): void {
                $connection = $connections->for($application->server);

                try {
                    $processes->sleep($connection, $application);
                } finally {
                    $connections->disconnect($application->server);
                }
            }));

        Application::query()
            ->where('power_state', PowerState::Sleeping->value)
            ->whereHas('server', fn(Builder $server): Builder => $server->where('status', ServerStatus::Active->value)->whereNull('unreachable_since')->whereNull('pending_host_key_fingerprint'))
            ->whereDoesntHave('deployments', fn(Builder $deployment): Builder => $deployment->whereIn('status', [DeploymentStatus::Pending->value, DeploymentStatus::Running->value]))
            ->whereDoesntHave('moves', fn(Builder $move): Builder => $move->whereIn('state', ApplicationMove::ACTIVE))
            ->get()
            ->filter(fn(Application $application): bool => (int) $application->idle_timeout_minutes === 0 || !SmartToggles::canSleep($application))
            ->reject(fn(Application $application): bool => CloudTask::running($application->server))
            ->each(fn(Application $application) => WakeApplication::dispatch($application));
    }

    private function lastActive(Application $application): CarbonImmutable
    {
        $deployed = $application->getAttribute('deployments_max_finished_at');
        $visited = CarbonImmutable::instance($application->last_request_at);

        return $deployed === null ? $visited : $visited->max(CarbonImmutable::parse($deployed));
    }
}
