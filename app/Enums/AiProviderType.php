<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum AiProviderType: string
{
    case Anthropic = 'anthropic';
    case OpenAi = 'openai';
    case Gemini = 'gemini';
    case DeepSeek = 'deepseek';
    case Mistral = 'mistral';
    case Xai = 'xai';
    case Groq = 'groq';
    case OpenRouter = 'openrouter';
    case Ollama = 'ollama';
    case OpenAiCompatible = 'openai_compatible';

    public function driver(): string
    {
        return $this === self::OpenAiCompatible ? 'openai-compatible' : $this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::Anthropic => 'Anthropic (Claude)',
            self::OpenAi => 'OpenAI (ChatGPT)',
            self::Gemini => 'Google (Gemini)',
            self::DeepSeek => 'DeepSeek',
            self::Mistral => 'Mistral',
            self::Xai => 'xAI (Grok)',
            self::Groq => 'Groq',
            self::OpenRouter => 'OpenRouter',
            self::Ollama => 'Ollama',
            self::OpenAiCompatible => 'Other OpenAI-compatible server',
        };
    }

    public function name(): string
    {
        return match ($this) {
            self::Anthropic => 'Anthropic',
            self::OpenAi => 'OpenAI',
            self::Gemini => 'Google',
            self::DeepSeek => 'DeepSeek',
            self::Mistral => 'Mistral',
            self::Xai => 'xAI',
            self::Groq => 'Groq',
            self::OpenRouter => 'OpenRouter',
            self::Ollama => 'Ollama',
            self::OpenAiCompatible => 'Your model server',
        };
    }

    /**
     * @return 'required'|'optional'
     */
    public function key(): string
    {
        return $this->needsAddress() ? 'optional' : 'required';
    }

    public function needsAddress(): bool
    {
        return $this === self::Ollama || $this === self::OpenAiCompatible;
    }

    public function keysUrl(): ?string
    {
        return match ($this) {
            self::Anthropic => 'https://platform.claude.com/settings/keys',
            self::OpenAi => 'https://platform.openai.com/api-keys',
            self::Gemini => 'https://aistudio.google.com/apikey',
            self::DeepSeek => 'https://platform.deepseek.com/api_keys',
            self::Mistral => 'https://console.mistral.ai/home?profile_dialog=api-keys',
            self::Xai => 'https://console.x.ai/team/default/api-keys',
            self::Groq => 'https://console.groq.com/keys',
            self::OpenRouter => 'https://openrouter.ai/settings/keys',
            self::Ollama, self::OpenAiCompatible => null,
        };
    }

    public function consoleUrl(): ?string
    {
        $url = $this->keysUrl();

        return $url === null ? null : 'https://' . parse_url($url, PHP_URL_HOST);
    }

    /**
     * @return array{main: ?string, small: ?string}
     */
    public function suggested(): array
    {
        return match ($this) {
            self::Anthropic => ['main' => 'claude-opus-5-5', 'small' => 'claude-haiku-5-5'],
            self::OpenAi => ['main' => 'gpt-6.2-sol', 'small' => 'gpt-6-luna'],
            self::Gemini => ['main' => 'gemini-4-hydrogen', 'small' => 'gemini-3.1-flash-lite'],
            self::DeepSeek => ['main' => 'deepseek-flash', 'small' => null],
            self::Mistral => ['main' => 'mistral-large-4-0', 'small' => 'mistral-small-2603'],
            self::Xai => ['main' => 'grok-4.7', 'small' => 'grok-4.20-non-reasoning'],
            self::Groq => ['main' => 'openai/gpt-oss-120b', 'small' => 'openai/gpt-oss-20b'],
            self::OpenRouter => ['main' => 'anthropic/claude-sonnet-5.5', 'small' => 'anthropic/claude-haiku-5.5'],
            self::Ollama, self::OpenAiCompatible => ['main' => null, 'small' => null],
        };
    }
}
