<?php

declare(strict_types=1);

use App\Enums\AiProviderType;
use App\Exceptions\AiProviderRefused;
use App\Services\Ai\ProviderModels;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function providerModelsRefusal(AiProviderType $type, ?string $key, ?string $url = null): AiProviderRefused
{
    try {
        ProviderModels::list($type, $key, $url);
    } catch (AiProviderRefused $refused) {
        return $refused;
    }

    throw new RuntimeException('Expected the provider to be refused.');
}

it('lists Anthropic models with the key', function () {
    Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => [['id' => 'claude-opus-5-5', 'type' => 'model'], ['id' => 'claude-haiku-5-5', 'type' => 'model']], 'has_more' => false])]);

    expect(ProviderModels::list(AiProviderType::Anthropic, 'sk-ant-key', null))->toBe(['claude-haiku-5-5', 'claude-opus-5-5']);
    Http::assertSent(fn(Request $request): bool => $request->hasHeader('x-api-key', 'sk-ant-key') && $request->hasHeader('anthropic-version'));
});

it('turns a 401 into the refused-key reason', function () {
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['type' => 'authentication_error']], 401)]);

    $refused = providerModelsRefusal(AiProviderType::Anthropic, 'sk-ant-wrong');

    expect($refused->reason())->toBe('Anthropic refused this key. Copy it again from your Anthropic account.')
        ->and($refused->isKeyRefused())->toBeTrue()
        ->and($refused->getMessage())->not->toContain('sk-ant-wrong');
});

it('says when a key works but sees no chat models', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'text-embedding-3-large'], ['id' => 'whisper-1'], ['id' => 'tts-1']]])]);

    expect(providerModelsRefusal(AiProviderType::OpenAi, 'sk-proj-key')->reason())
        ->toBe("That key works, but it can't use any chat models. Check its permissions at OpenAI.");
});

it('keeps only the chat models from an OpenAI-style list', function () {
    Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-6.2-sol'], ['id' => 'gpt-6-luna'], ['id' => 'text-embedding-3-large'], ['id' => 'gpt-image-2'], ['id' => 'gpt-realtime']]])]);

    expect(ProviderModels::list(AiProviderType::OpenAi, 'sk-proj-key', null))->toBe(['gpt-6-luna', 'gpt-6.2-sol']);
});

it('lists Gemini models that generate content, without the models prefix', function () {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [
        ['name' => 'models/gemini-4-hydrogen', 'supportedGenerationMethods' => ['generateContent', 'countTokens']],
        ['name' => 'models/text-embedding-005', 'supportedGenerationMethods' => ['embedContent']],
    ]])]);

    expect(ProviderModels::list(AiProviderType::Gemini, 'gemini-key', null))->toBe(['gemini-4-hydrogen']);
    Http::assertSent(fn(Request $request): bool => $request->hasHeader('x-goog-api-key', 'gemini-key') && !str_contains($request->url(), 'gemini-key'));
});

it('checks an OpenRouter key before listing its models', function () {
    Http::fake([
        'openrouter.ai/api/v1/key' => Http::response(['data' => ['label' => 'coresmith']]),
        'openrouter.ai/api/v1/models' => Http::response(['data' => [
            ['id' => 'anthropic/claude-sonnet-5.5', 'supported_parameters' => ['structured_outputs', 'max_tokens']],
            ['id' => 'someone/old-model', 'supported_parameters' => ['max_tokens']],
        ]]),
    ]);

    expect(ProviderModels::list(AiProviderType::OpenRouter, 'sk-or-key', null))->toBe(['anthropic/claude-sonnet-5.5']);
    Http::assertSent(fn(Request $request): bool => $request->url() === 'https://openrouter.ai/api/v1/key' && $request->hasHeader('Authorization', 'Bearer sk-or-key'));
});

it('lists an Ollama server without a key', function () {
    Http::fake(['10.0.0.12:11434/api/tags' => Http::response(['models' => [['name' => 'qwen3.5:4b'], ['name' => 'nomic-embed-text:latest'], ['name' => 'gemma4:12b']]])]);

    expect(ProviderModels::list(AiProviderType::Ollama, null, 'http://10.0.0.12:11434'))->toBe(['gemma4:12b', 'qwen3.5:4b']);
    Http::assertSent(fn(Request $request): bool => !$request->hasHeader('Authorization'));
});

it('lists an OpenAI-compatible server at its address', function () {
    Http::fake(['10.0.0.12:8000/v1/models' => Http::response(['data' => [['id' => 'qwen3.5-32b']]])]);

    expect(ProviderModels::list(AiProviderType::OpenAiCompatible, 'local-key', 'http://10.0.0.12:8000/v1/'))->toBe(['qwen3.5-32b']);
    Http::assertSent(fn(Request $request): bool => $request->hasHeader('Authorization', 'Bearer local-key'));
});

it('says when a server answers but is not OpenAI-compatible', function () {
    Http::fake(['10.0.0.12:8000/*' => Http::response('Not found', 404)]);

    expect(providerModelsRefusal(AiProviderType::OpenAiCompatible, null, 'http://10.0.0.12:8000')->reason())
        ->toBe('http://10.0.0.12:8000 answered, but not the way an OpenAI-compatible server does. Check that the address ends in /v1.');
});

it('does not follow a redirect', function () {
    Http::fake(['10.0.0.12:11434/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest'])]);

    $refused = providerModelsRefusal(AiProviderType::Ollama, null, 'http://10.0.0.12:11434');

    expect($refused->reason())->toBe("Coresmith couldn't reach http://10.0.0.12:11434. Check the address, and that the server accepts connections from this machine.")
        ->and($refused->isKeyRefused())->toBeFalse();
    Http::assertSentCount(1);
});

it('says a provider is busy when it limits the check', function () {
    Http::fake(['api.mistral.ai/*' => Http::response(['message' => 'Too many requests'], 429)]);

    expect(providerModelsRefusal(AiProviderType::Mistral, 'mistral-key')->reason())->toBe('Mistral is busy right now. Try again in a minute.');
});

it('says when a hosted provider cannot be reached', function () {
    Http::fake(['api.deepseek.com/*' => fn() => throw new ConnectionException('Could not resolve host')]);

    expect(providerModelsRefusal(AiProviderType::DeepSeek, 'sk-deepseek')->reason())
        ->toBe("Coresmith couldn't reach DeepSeek. Check that this machine can reach the internet, then try again.");
});
