<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Listeners;

use App\Events\DeploymentSucceeded;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\DatabaseHealth;
use App\Services\Links\ServerLinks;

final readonly class TidyLinksAfterDeploy
{
    public function __construct(private ServerLinks $links, private DatabaseConnections $databases, private DatabaseHealth $health) {}

    public function handle(DeploymentSucceeded $event): void
    {
        $application = $event->deployment->application;

        if ($application !== null) {
            $this->databases->tidy($application);
            $this->links->tidy($application);
            $application->databases()->get()->each(fn(ManagedDatabase $database) => $this->health->forget($database));
        }
    }
}
