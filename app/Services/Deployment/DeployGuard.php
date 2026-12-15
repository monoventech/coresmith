<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\Edition;
use App\Enums\ServerStatus;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Services\Billing\TeamBilling;
use App\Services\Cloud\Tasks\CloudTask;

final class DeployGuard
{
    public const UNCHECKED = "Check the repository on the app page first. Coresmith hasn't read it yet, so the first deploy waits for that check.";

    public const DETACHED = "This app's server was detached, so nothing was deployed. Add the server again to bring the app back.";

    public const SETUP_CHANGED = 'Check the repository on the app page first. The setup changed since Coresmith last read it, so the next deploy waits for that check.';

    public function __construct(private readonly TeamBilling $billing) {}

    public function refusal(Application $application): ?string
    {
        $server = $application->server;

        if ($server === null) {
            return self::DETACHED;
        }

        $team = $application->team;
        $moving = $application->activeMove()->with('toServer')->first();

        if ($moving?->deploying() === true) {
            return self::moving($application, $moving);
        }

        if ($team?->moving_at !== null) {
            return 'This team is moving to self-hosted Coresmith, so Coresmith Cloud no longer deploys it.';
        }

        if ($server->status === ServerStatus::Moving) {
            return 'This server is still being moved here, so nothing was deployed. Deploy once its move finishes.';
        }

        if (Edition::current()->isCloud() && $team !== null && $this->billing->status($team)->readOnly()) {
            return 'This team is read-only, so the push was not deployed.';
        }

        $cloud = CloudTask::refusal($server, 'Deploy');

        if ($cloud !== null || !$application->needsRepositoryCheck()) {
            return $cloud;
        }

        return (((array) $application->repository_check)['state'] ?? null) === 'changed' ? self::SETUP_CHANGED : self::UNCHECKED;
    }

    public static function moving(Application $application, ApplicationMove $move): string
    {
        return "{$application->name} is moving to {$move->toServer?->name}, so nothing was deployed. Deploy once the move finishes.";
    }
}
