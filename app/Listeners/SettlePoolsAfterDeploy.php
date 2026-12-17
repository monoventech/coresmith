<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Listeners;

use App\Events\DeploymentSucceeded;
use App\Jobs\KeepPool;

final class SettlePoolsAfterDeploy
{
    public function handle(DeploymentSucceeded $event): void
    {
        $event->deployment->application === null || KeepPool::after($event->deployment->application);
    }
}
