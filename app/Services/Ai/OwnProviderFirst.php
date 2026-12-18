<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiOffReason;
use App\Enums\AiTask;
use App\Enums\PlanFeature;
use App\Models\AiProvider;
use App\Models\AiSetting;
use App\Models\Team;
use App\Services\Billing\TeamBilling;

final readonly class OwnProviderFirst implements ModelSource
{
    public function __construct(private ModelSource $coresmith, private TeamModelSource $own, private TeamBilling $billing) {}

    public static function chosen(Team $team): bool
    {
        return AiSetting::query()
            ->where('team_id', $team->getKey())
            ->where('enabled', true)
            ->whereNotNull('main_model')
            ->where('main_model', '<>', '')
            ->whereHas('mainProvider')
            ->exists();
    }

    public function status(Team $team): AiStatus
    {
        if (!self::chosen($team)) {
            return $this->coresmith->status($team);
        }

        $billing = $this->billing->status($team);

        return match (true) {
            $billing->readOnly() => AiStatus::off(AiOffReason::ReadOnly),
            !$billing->allows(PlanFeature::AiHelp) => AiStatus::off(AiOffReason::NotInPlan),
            default => $this->own->status($team),
        };
    }

    public function choose(Team $team, AiTask $task, int $inputTokens, array $avoid = []): array
    {
        if (!self::chosen($team)) {
            return $this->coresmith->choose($team, $task, $inputTokens, $avoid);
        }

        return $this->status($team)->isOn() ? $this->own->choose($team, $task, $inputTokens, $avoid) : [];
    }

    public function refused(ModelChoice $choice): void
    {
        if ($choice->ref !== null && AiProvider::query()->whereKey($choice->ref)->exists()) {
            $this->own->refused($choice);

            return;
        }

        $this->coresmith->refused($choice);
    }
}
