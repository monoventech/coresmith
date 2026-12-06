<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiOffReason;
use App\Enums\AiTask;
use App\Enums\PlanFeature;
use App\Models\Team;
use App\Services\Billing\TeamBilling;

final readonly class E2eCloudModelSource implements ModelSource
{
    public function __construct(private TeamBilling $billing) {}

    public function status(Team $team): AiStatus
    {
        $status = $this->billing->status($team);

        return AiStatus::off(!$status->readOnly() && !$status->allows(PlanFeature::AiHelp) ? AiOffReason::NotInPlan : AiOffReason::Unavailable);
    }

    public function choose(Team $team, AiTask $task, int $inputTokens, array $avoid = []): array
    {
        return [];
    }

    public function refused(ModelChoice $choice): void {}
}
