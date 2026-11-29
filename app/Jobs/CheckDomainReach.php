<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Application;
use App\Services\Address\DomainReachRecorder;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CheckDomainReach implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly Application $application)
    {
        $this->onQueue('server-tasks');
    }

    public function uniqueId(): string
    {
        return (string) $this->application->getKey();
    }

    public function handle(DomainReachRecorder $recorder): void
    {
        $application = $this->application->fresh();

        if ($application === null) {
            return;
        }

        $readings = $recorder->record($application);

        if ($application->server !== null && in_array(true, array_column($readings, 'ready'), true)) {
            CheckCertificates::dispatch($application->server);
        }
    }
}
