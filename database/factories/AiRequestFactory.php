<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Models\AiRequest;
use App\Models\Deployment;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AiRequest>
 */
class AiRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'task' => AiTask::ExplainDeploy->value,
            'subject_type' => (new Deployment)->getMorphClass(),
            'subject_id' => Deployment::factory(),
            'input' => [],
            'input_hash' => hash('sha256', Str::random(16)),
            'status' => AiRequestStatus::Pending->value,
        ];
    }

    public function done(array $answer = ['cause' => 'The build could not find Chart.vue.', 'steps' => ['Rename the file to match the import.'], 'evidence' => [], 'confidence' => 'medium', 'setting' => 'none']): static
    {
        return $this->state([
            'status' => AiRequestStatus::Done->value,
            'answer' => $answer,
            'model_label' => 'Claude Haiku 5.5',
        ]);
    }
}
