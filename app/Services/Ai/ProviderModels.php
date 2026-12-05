<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiProviderType;
use App\Exceptions\AiProviderRefused;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class ProviderModels
{
    private const LISTS = [
        'openai' => 'https://api.openai.com/v1/models',
        'deepseek' => 'https://api.deepseek.com/models',
        'xai' => 'https://api.x.ai/v1/models',
        'groq' => 'https://api.groq.com/openai/v1/models',
    ];

    private const NOT_CHAT = ['embed', 'tts', 'whisper', 'dall-e', 'image', 'imagine', 'audio', 'realtime', 'transcribe', 'moderation', 'davinci', 'babbage', 'search', 'computer-use', 'sora', 'guard', 'video', 'ocr'];

    /**
     * @return list<string>
     */
    public static function list(AiProviderType $type, ?string $key, ?string $url): array
    {
        $models = match ($type) {
            AiProviderType::Anthropic => self::ids(self::get($type, $url, 'https://api.anthropic.com/v1/models?limit=1000', fn(PendingRequest $http) => $http->withHeaders(['x-api-key' => (string) $key, 'anthropic-version' => '2023-06-01']))->json('data')),
            AiProviderType::Gemini => self::gemini(self::get($type, $url, 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000', fn(PendingRequest $http) => $http->withHeaders(['x-goog-api-key' => (string) $key]))->json('models')),
            AiProviderType::Mistral => self::ids(collect(self::get($type, $url, 'https://api.mistral.ai/v1/models', self::bearer($key))->json('data'))->reject(fn(mixed $model): bool => is_array($model) && ($model['capabilities']['completion_chat'] ?? true) === false)->all()),
            AiProviderType::OpenRouter => self::openRouter($key),
            AiProviderType::Ollama => self::ids(self::get($type, $url, self::base($url) . '/api/tags', fn(PendingRequest $http) => $http)->json('models'), 'name'),
            AiProviderType::OpenAiCompatible => self::ids(self::get($type, $url, self::base($url) . '/models', self::bearer($key))->json('data')),
            AiProviderType::OpenAi, AiProviderType::DeepSeek, AiProviderType::Xai, AiProviderType::Groq => self::ids(self::get($type, $url, self::LISTS[$type->value], self::bearer($key))->json('data')),
        };

        $chat = array_values(array_filter($models, fn(string $model): bool => !self::notChat($model)));
        natcasesort($chat);

        if ($chat === []) {
            throw AiProviderRefused::because($type->needsAddress()
                ? 'That server has no chat models yet. Add one, then connect again.'
                : "That key works, but it can't use any chat models. Check its permissions at {$type->name()}.");
        }

        return array_values($chat);
    }

    /**
     * @return list<string>
     */
    private static function openRouter(?string $key): array
    {
        self::get(AiProviderType::OpenRouter, null, 'https://openrouter.ai/api/v1/key', self::bearer($key));

        $models = collect(self::get(AiProviderType::OpenRouter, null, 'https://openrouter.ai/api/v1/models', self::bearer($key))->json('data'))
            ->filter(fn(mixed $model): bool => is_array($model) && array_intersect((array) ($model['supported_parameters'] ?? ['structured_outputs']), ['structured_outputs', 'response_format']) !== []);

        return self::ids($models->values()->all());
    }

    /**
     * @return list<string>
     */
    private static function gemini(mixed $models): array
    {
        return collect(is_array($models) ? $models : [])
            ->filter(fn(mixed $model): bool => is_array($model) && in_array('generateContent', (array) ($model['supportedGenerationMethods'] ?? []), true))
            ->map(fn(array $model): string => (string) preg_replace('#^models/#', '', (string) ($model['name'] ?? '')))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private static function ids(mixed $models, string $field = 'id'): array
    {
        return collect(is_array($models) ? $models : [])
            ->map(fn(mixed $model): string => is_array($model) && is_string($model[$field] ?? null) ? $model[$field] : '')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private static function notChat(string $model): bool
    {
        return collect(self::NOT_CHAT)->contains(fn(string $word): bool => str_contains(strtolower($model), $word));
    }

    private static function bearer(?string $key): callable
    {
        return fn(PendingRequest $http): PendingRequest => blank($key) ? $http : $http->withToken((string) $key);
    }

    private static function base(?string $url): string
    {
        return rtrim(trim((string) $url), '/');
    }

    private static function get(AiProviderType $type, ?string $url, string $endpoint, callable $authorize): Response
    {
        $where = $type->needsAddress() ? AddressRules::display((string) $url) : null;

        try {
            $response = $authorize(Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->acceptJson()->withOptions($where === null ? [] : AddressRules::pin((string) $url)))->get($endpoint);
        } catch (ConnectionException) {
            throw self::unreachable($type, $where);
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw AiProviderRefused::key($where === null
                ? "{$type->name()} refused this key. Copy it again from your {$type->name()} account."
                : "The server at {$where} refused this key. Check the key it expects.");
        }

        if ($response->status() === 429) {
            throw AiProviderRefused::because("{$type->name()} is busy right now. Try again in a minute.");
        }

        if ($type === AiProviderType::OpenAiCompatible && ($response->clientError() || ($response->successful() && !is_array($response->json('data'))))) {
            throw AiProviderRefused::because("{$where} answered, but not the way an OpenAI-compatible server does. Check that the address ends in /v1.");
        }

        if (!$response->successful() || !is_array($response->json())) {
            throw self::unreachable($type, $where);
        }

        return $response;
    }

    private static function unreachable(AiProviderType $type, ?string $where): AiProviderRefused
    {
        return AiProviderRefused::because($where === null
            ? "Coresmith couldn't reach {$type->name()}. Check that this machine can reach the internet, then try again."
            : "Coresmith couldn't reach {$where}. Check the address, and that the server accepts connections from this machine.");
    }
}
