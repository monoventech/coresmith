<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\AiProviderType;
use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Enums\AiTier;

it('maps every provider to a laravel/ai driver', function () {
    expect(collect(AiProviderType::cases())->map->driver()->all())
        ->toBe(['anthropic', 'openai', 'gemini', 'deepseek', 'mistral', 'xai', 'groq', 'openrouter', 'ollama', 'openai-compatible']);
});

it('names every provider the way people know it', function () {
    expect(collect(AiProviderType::cases())->map->label()->all())->toBe([
        'Anthropic (Claude)',
        'OpenAI (ChatGPT)',
        'Google (Gemini)',
        'DeepSeek',
        'Mistral',
        'xAI (Grok)',
        'Groq',
        'OpenRouter',
        'Ollama',
        'Other OpenAI-compatible server',
    ]);
});

it('needs a key from hosted providers and an address from servers you run', function () {
    expect(AiProviderType::Anthropic->key())->toBe('required')
        ->and(AiProviderType::Anthropic->needsAddress())->toBeFalse()
        ->and(AiProviderType::Ollama->key())->toBe('optional')
        ->and(AiProviderType::Ollama->needsAddress())->toBeTrue()
        ->and(AiProviderType::OpenAiCompatible->key())->toBe('optional')
        ->and(AiProviderType::OpenAiCompatible->needsAddress())->toBeTrue()
        ->and(AiProviderType::Ollama->keysUrl())->toBeNull()
        ->and(AiProviderType::Anthropic->keysUrl())->toStartWith('https://');
});

it('suggests Claude Opus 5.5 for the main model and Claude Haiku 5.5 for small jobs', function () {
    expect(AiProviderType::Anthropic->suggested())->toBe(['main' => 'claude-opus-5-5', 'small' => 'claude-haiku-5-5'])
        ->and(AiProviderType::Ollama->suggested())->toBe(['main' => null, 'small' => null]);
});

it('runs the cron task small and the rest standard', function () {
    expect(AiTask::WriteCron->tier())->toBe(AiTier::Small)
        ->and(AiTask::ExplainDeploy->tier())->toBe(AiTier::Standard)
        ->and(AiTask::ExplainErrors->tier())->toBe(AiTier::Standard)
        ->and(AiTask::SuggestSetup->tier())->toBe(AiTier::Standard);
});

it('caps each task\'s answer length', function () {
    expect(collect(AiTask::cases())->mapWithKeys(fn(AiTask $task) => [$task->value => $task->maxOutputTokens()])->all())
        ->toBe(['explain_deploy' => 2000, 'explain_errors' => 2500, 'suggest_setup' => 1500, 'write_cron' => 200, 'review_deploy_script' => 5000, 'explain_query' => 1500, 'write_query' => 3000]);
});

it('stores request states and off reasons by name', function () {
    expect(array_column(AiRequestStatus::cases(), 'value'))->toBe(['pending', 'done', 'failed', 'refused'])
        ->and(array_column(AiOffReason::cases(), 'value'))
        ->toBe(['not_set_up', 'turned_off', 'key_refused', 'read_only', 'not_in_plan', 'allowance_used', 'paused', 'unavailable']);
});
