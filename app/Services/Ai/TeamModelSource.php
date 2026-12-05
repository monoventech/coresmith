<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiOffReason;
use App\Enums\AiTask;
use App\Enums\AiTier;
use App\Enums\Edition;
use App\Models\AiProvider;
use App\Models\AiSetting;
use App\Models\Team;

final class TeamModelSource implements ModelSource
{
    public function status(Team $team): AiStatus
    {
        if (Edition::current()->isCloud()) {
            return AiStatus::off(AiOffReason::Unavailable);
        }

        $setting = AiSetting::query()->where('team_id', $team->getKey())->with(['mainProvider', 'smallProvider'])->first();

        if ($setting === null || $setting->mainProvider === null || blank($setting->main_model)) {
            return AiStatus::off(AiOffReason::NotSetUp);
        }

        if (!$setting->enabled) {
            return AiStatus::off(AiOffReason::TurnedOff);
        }

        $refused = collect([$setting->mainProvider, $this->smallProvider($setting)])->first(fn(?AiProvider $provider): bool => $provider?->isRefused() === true);

        return $refused === null ? AiStatus::on() : AiStatus::off(AiOffReason::KeyRefused, $refused->type->name());
    }

    public function choose(Team $team, AiTask $task, int $inputTokens, array $avoid = []): array
    {
        if (!$this->status($team)->isOn()) {
            return [];
        }

        $setting = AiSetting::query()->where('team_id', $team->getKey())->with(['mainProvider', 'smallProvider'])->firstOrFail();
        $small = $task->tier() === AiTier::Small ? $this->smallProvider($setting) : null;
        [$provider, $model] = $small === null ? [$setting->mainProvider, (string) $setting->main_model] : [$small, (string) $setting->small_model];

        return [new ModelChoice(
            $provider->type->driver(),
            $provider->api_key,
            $provider->base_url,
            $model,
            ModelLabels::for($provider->type, $model),
            ref: $provider->id,
        )];
    }

    public function refused(ModelChoice $choice): void
    {
        AiProvider::query()->whereKey($choice->ref)->update(['refused_at' => now()]);
    }

    private function smallProvider(AiSetting $setting): ?AiProvider
    {
        return blank($setting->small_model) ? null : $setting->smallProvider;
    }
}
