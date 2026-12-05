<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\AiProviderType;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\AiSetting;
use App\Models\Team;
use App\Models\User;
use App\Services\Ai\ModelLabels;
use App\Services\Ai\ModelSource;

final class AiSettingsPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function page(Team $team, User $viewer): array
    {
        $setting = AiSetting::query()->where('team_id', $team->getKey())->first();
        $providers = AiProvider::query()->where('team_id', $team->getKey())->oldest()->orderBy('id')->get();

        return [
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
            'usage' => $this->usage($team),
        ];
    }

    /**
     * @return list<array{model: string, label: string, answers: int, input: int, output: int}>
     */
    private function usage(Team $team): array
    {
        $models = [];

        foreach (AiRequest::query()->where('team_id', $team->getKey())->where('created_at', '>=', now()->startOfMonth())->select(['id', 'attempts'])->lazyById(500) as $request) {
            foreach ((array) $request->attempts as $attempt) {
                $model = (string) ($attempt['model'] ?? '');

                if ($model === '') {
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
