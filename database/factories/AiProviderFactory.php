<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AiProviderType;
use App\Models\AiProvider;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AiProvider>
 */
class AiProviderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'type' => AiProviderType::Anthropic->value,
            'api_key' => 'sk-ant-' . Str::random(40),
            'models' => ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5'],
            'checked_at' => now(),
        ];
    }

    public function ollama(): static
    {
        return $this->state([
            'type' => AiProviderType::Ollama->value,
            'api_key' => null,
            'base_url' => 'http://10.0.0.12:11434',
            'models' => ['qwen3.5:4b', 'gemma4:12b'],
        ]);
    }

    public function compatible(string $url = 'http://10.0.0.12:8000/v1'): static
    {
        return $this->state([
            'type' => AiProviderType::OpenAiCompatible->value,
            'api_key' => null,
            'base_url' => $url,
            'models' => ['qwen3.5-32b'],
        ]);
    }

    public function openai(): static
    {
        return $this->state([
            'type' => AiProviderType::OpenAi->value,
            'api_key' => 'sk-proj-' . Str::random(40),
            'models' => ['gpt-6.2-sol', 'gpt-6-luna'],
        ]);
    }

    public function refused(): static
    {
        return $this->state(['refused_at' => now()]);
    }
}
