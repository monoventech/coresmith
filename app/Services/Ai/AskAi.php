<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiProviderType;
use App\Enums\AiRequestStatus;
use App\Events\AiRequestFinished;
use App\Exceptions\AiBriefMissing;
use App\Exceptions\AiProviderRefused;
use App\Models\AiRequest;
use App\Services\Ai\Tasks\AiTaskHandler;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;

final class AskAi
{
    public const CALL_SECONDS = 60;

    public const TOTAL_SECONDS = 180;

    public const INLINE_SECONDS = 15;

    private const ERRORS = ['key_refused', 'busy', 'unreachable', 'refused'];

    public function __construct(private readonly ModelSource $source) {}

    public function run(AiRequest $request, bool $inline = false): AiRequest
    {
        if ($request->status !== AiRequestStatus::Pending) {
            return $request;
        }

        $handler = $request->task->handler();

        try {
            $brief = $handler->brief($request);
        } catch (AiBriefMissing $missing) {
            return $this->finish($request, AiRequestStatus::Failed, error: $missing->reason);
        }

        $team = $request->team()->firstOrFail();
        $choices = $this->source->choose($team, $request->task, $brief->inputTokens, array_values(array_map('strval', (array) (((array) $request->input)['avoid'] ?? []))));

        if ($choices === []) {
            return $this->finish($request, AiRequestStatus::Failed, error: $this->source->status($team)->off?->value ?? 'unavailable');
        }

        $deadline = microtime(true) + ($inline ? self::INLINE_SECONDS : self::TOTAL_SECONDS);
        $attempts = [];

        foreach ($choices as $choice) {
            $left = (int) floor($deadline - microtime(true));

            if ($left < 3) {
                break;
            }

            $started = microtime(true);
            [$outcome, $answer, $response] = $this->attempt($choice, $handler, $request, $brief, min($inline ? self::INLINE_SECONDS : self::CALL_SECONDS, $left));
            $attempts[] = self::record($choice, $outcome, $response, (int) round((microtime(true) - $started) * 1000));

            if ($answer !== null) {
                return $this->finish($request, AiRequestStatus::Done, $answer, $choice->label, $attempts);
            }
        }

        $outcomes = array_column($attempts, 'outcome');
        $refused = $outcomes !== [] && array_unique($outcomes) === ['refused'];

        return $this->finish($request, $refused ? AiRequestStatus::Refused : AiRequestStatus::Failed, attempts: $attempts, error: collect(self::ERRORS)->first(fn(string $error): bool => in_array($error, $outcomes, true)) ?? 'failed');
    }

    public static function refusal(AgentResponse $response): bool
    {
        $last = $response->steps->last();

        return $last instanceof Step && $last->finishReason === FinishReason::ContentFilter;
    }

    /**
     * @return array{string, ?array<string, mixed>, ?AgentResponse}
     */
    private function attempt(ModelChoice $choice, AiTaskHandler $handler, AiRequest $request, Brief $brief, int $timeout): array
    {
        try {
            $provider = Ai::build($choice->providerConfig());
            $response = PinnedRequests::during($choice->url, fn(): AgentResponse => (new AiAgent($handler, $request->task))->prompt($brief->text, provider: $provider->name(), model: $choice->model, timeout: $timeout));
        } catch (InvalidApiKeyException) {
            $this->source->refused($choice);

            return ['key_refused', null, null];
        } catch (FailoverableException) {
            return ['busy', null, null];
        } catch (AiProviderRefused) {
            return ['unreachable', null, null];
        } catch (Throwable $exception) {
            report($exception);

            return ['error', null, null];
        }

        if (self::refusal($response)) {
            return ['refused', null, $response];
        }

        $answer = $response instanceof StructuredAgentResponse ? $handler->check($response->structured, $brief) : null;

        return [$answer === null ? 'unchecked' : 'answered', $answer, $response];
    }

    /**
     * @return array<string, mixed>
     */
    private static function record(ModelChoice $choice, string $outcome, ?AgentResponse $response, int $ms): array
    {
        $usage = $response?->usage;

        return [
            'driver' => $choice->driver,
            'provider' => AiProviderType::tryFrom($choice->driver === 'openai-compatible' ? 'openai_compatible' : $choice->driver)?->name(),
            'model' => $choice->model,
            'ref' => $choice->ref,
            'outcome' => $outcome,
            'input' => $usage?->inputTokens ?? 0,
            'output' => $usage?->outputTokens ?? 0,
            'cache_read' => $usage?->cacheReadInputTokens ?? 0,
            'reasoning' => $usage?->reasoningTokens ?? 0,
            'ms' => $ms,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $answer
     * @param  list<array<string, mixed>>  $attempts
     */
    private function finish(AiRequest $request, AiRequestStatus $status, ?array $answer = null, ?string $label = null, array $attempts = [], ?string $error = null): AiRequest
    {
        $request->forceFill(['status' => $status, 'answer' => $answer, 'model_label' => $label, 'attempts' => $attempts, 'error' => $status === AiRequestStatus::Done ? null : $error])->save();

        AiRequestFinished::dispatch($request);

        return $request;
    }
}
