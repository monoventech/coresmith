<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\AiOffReason;
use App\Enums\AiProviderType;
use App\Enums\Edition;
use App\Enums\PlanFeature;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\AiSetting;
use App\Models\Team;
use App\Models\User;
use App\Services\Ai\AiStatus;
use App\Services\Ai\ModelLabels;
use App\Services\Ai\ModelSource;
use App\Services\Ai\OwnProviderFirst;
use App\Services\Billing\TeamBilling;

final class AiSettingsPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function page(Team $team, User $viewer): array
    {
        $setting = AiSetting::query()->where('team_id', $team->getKey())->first();
        $providers = AiProvider::query()->where('team_id', $team->getKey())->oldest()->orderBy('id')->get();
        $cloud = Edition::current()->isCloud();

        return [
            'cloud' => $cloud,
            'source' => $cloud ? $this->source($team, $viewer, $setting) : null,
            'can_manage' => $viewer->can('manageAi', $team),
            'enabled' => (bool) $setting?->enabled,
            'status' => app(ModelSource::class)->status($team)->toArray(),
            'types' => array_map(fn(AiProviderType $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
                'name' => $type->name(),
                'key' => $type->key(),
                'needs_address' => $type->needsAddress(),
                'keys_url' => $type->keysUrl(),
                'suggested' => $type->suggested(),
            ], AiProviderType::cases()),
            'providers' => $providers->map(fn(AiProvider $provider): array => [
                'id' => $provider->id,
                'type' => $provider->type->value,
                'label' => $provider->type->label(),
                'name' => $provider->type->name(),
                'key_hint' => $provider->key_hint,
                'base_url' => $provider->base_url,
                'models' => array_map(fn(string $model): array => ['id' => $model, 'label' => ModelLabels::for($model)], (array) $provider->models),
                'checked_on' => $provider->checked_at?->format('j M'),
                'refused' => $provider->isRefused(),
                'console_url' => $provider->type->consoleUrl(),
            ])->values()->all(),
            'main' => $setting?->main_provider_id === null ? null : ['provider_id' => $setting->main_provider_id, 'model' => $setting->main_model],
            'small' => $setting?->small_provider_id === null ? null : ['provider_id' => $setting->small_provider_id, 'model' => $setting->small_model],
            'usage' => $this->usage($team, $cloud),
        ];
    }

    /**
     * @return array{description: string, locked: bool, upgrade: array{label: string, href: string}|null}
     */
    private function source(Team $team, User $viewer, ?AiSetting $setting): array
    {
        $billing = app(TeamBilling::class)->status($team);
        $locked = $billing->readOnly() || !$billing->allows(PlanFeature::AiHelp);
        $model = $setting?->main_model === null || $setting->mainProvider === null ? null : ModelLabels::for((string) $setting->main_model);
        $small = $setting?->small_model === null || $setting->smallProvider === null || $setting->small_model === $setting->main_model ? null : ModelLabels::for((string) $setting->small_model);
        $status = app(ModelSource::class)->status($team);

        $description = match (true) {
            $billing->readOnly() => 'Pick a plan to use AI help again.',
            $locked => PlanFeature::AiHelp->note(),
            OwnProviderFirst::chosen($team) => $status->off === AiOffReason::KeyRefused
                ? "{$status->provider} refused the key. Replace it below, or turn this off to go back to Coresmith AI."
                : "Your own provider answers with {$model}" . ($small === null ? '' : ", and {$small} for small jobs") . ". Coresmith AI isn't used, so these answers don't count toward your plan.",
            default => self::coresmith($status) . ' ' . ($model === null
                ? 'To use your own key instead, connect a provider and pick a main model below.'
                : "Turn this on to use {$model} from your own provider instead."),
        };

        return [
            'description' => $description,
            'locked' => $locked,
            'upgrade' => $locked && !$billing->readOnly() ? AiPresenter::switchToPro($viewer, $team) : null,
        ];
    }

    private static function coresmith(AiStatus $status): string
    {
        return match (true) {
            $status->isOn() && $status->limit !== null => 'Coresmith AI answers your team\'s questions, with ' . number_format((int) $status->used) . ' of ' . number_format($status->limit) . ' answers used this month.',
            $status->isOn() => 'Coresmith AI answers your team\'s questions.',
            $status->off === AiOffReason::AllowanceUsed && $status->limit !== null && $status->resetsAt !== null => 'Your team has used its ' . number_format($status->limit) . " Coresmith AI answers for {$status->resetsAt->subMonth()->format('F')}. More arrive on {$status->resetsAt->format('j F')}.",
            $status->off === AiOffReason::Paused => 'Coresmith AI is paused for this team. Contact support to turn it back on.',
            default => "Coresmith AI isn't answering right now.",
        };
    }

    /**
     * @return list<array{model: string, label: string, answers: int, input: int, output: int}>
     */
    private function usage(Team $team, bool $cloud): array
    {
        $models = [];
        $own = $cloud ? AiProvider::withTrashed()->where('team_id', $team->getKey())->pluck('id')->all() : null;

        foreach (AiRequest::query()->where('team_id', $team->getKey())->where('created_at', '>=', now()->startOfMonth())->select(['id', 'attempts'])->lazyById(500) as $request) {
            foreach ((array) $request->attempts as $attempt) {
                $model = (string) ($attempt['model'] ?? '');

                if ($model === '' || ($own !== null && !in_array($attempt['ref'] ?? null, $own, true))) {
                    continue;
                }

                $models[$model] ??= ['model' => $model, 'label' => ModelLabels::for($model), 'answers' => 0, 'input' => 0, 'output' => 0];
                $models[$model]['answers'] += ($attempt['outcome'] ?? null) === 'answered' ? 1 : 0;
                $models[$model]['input'] += (int) ($attempt['input'] ?? 0);
                $models[$model]['output'] += (int) ($attempt['output'] ?? 0);
            }
        }

        usort($models, fn(array $a, array $b): int => [$b['answers'], $a['model']] <=> [$a['answers'], $b['model']]);

        return array_values($models);
    }
}
