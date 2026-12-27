<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Listeners;

use App\Events\DeploymentSucceeded;
use App\Jobs\RefreshEncoreCallers;
use App\Stacks\GoFrameworks;

final class RefreshEncoreCallersAfterDeploy
{
    public function handle(DeploymentSucceeded $event): void
    {
        $application = $event->deployment->application;

        if ($application?->framework === GoFrameworks::ENCORE) {
            RefreshEncoreCallers::dispatch($application);
        }
    }
}
