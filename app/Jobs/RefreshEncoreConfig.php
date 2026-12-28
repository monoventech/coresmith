<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PowerState;
use App\Models\Application;
use App\Services\Deployment\EncoreDispatcher;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class RefreshEncoreConfig implements ShouldQueue
{
    use Queueable;

    public const LOCK_SECONDS = 300;

    public int $tries = 6;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Application $application) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 1800, 3600];
    }

    public function handle(EnvironmentFile $files, ProcessManager $processes, SSHConnectionManager $connections): void
    {
        $application = $this->application;
        $lock = Cache::lock('deploy:' . $application->getKey(), self::LOCK_SECONDS);

        if (!$lock->get()) {
            $this->release(60);

            return;
        }

        try {
            $connection = $connections->for($application->server);

            if ($files->refreshEncore($connection, $application) && $application->power_state !== PowerState::Stopped && $application->power_state !== PowerState::Sleeping) {
                $processes->restart($connection, $application, 'web');
            }

            app(EncoreDispatcher::class)->sync($connection, $application);
        } finally {
            $lock->release();
            $connections->disconnect($application->server);
        }
    }
}
