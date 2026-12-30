<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DeploymentStatus;
use App\Enums\PowerState;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Services\Database\AppPause;
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class WakeApplication implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 2;

    public int $timeout = 60;

    public function __construct(private readonly Application $application)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, ProcessManager $processes): void
    {
        if ($this->application->power_state !== PowerState::Sleeping || $this->busy()) {
            return;
        }

        $connection = $connections->for($this->application->server);

        try {
            $processes->wake($connection, $this->application);
        } finally {
            $connections->disconnect($this->application->server);
        }
    }

    private function busy(): bool
    {
        return AppPause::holds($this->application)
            || $this->application->deployments()->whereIn('status', [DeploymentStatus::Pending->value, DeploymentStatus::Running->value])->exists()
            || $this->application->moves()->whereIn('state', ApplicationMove::ACTIVE)->exists();
    }
}
