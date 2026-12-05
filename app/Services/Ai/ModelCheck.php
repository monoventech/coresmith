<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Exceptions\AiProviderRefused;
use App\Models\AiProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\FailoverableException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Throwable;

final class ModelCheck
{
    public const SECONDS = 20;

    public function problem(AiProvider $provider, string $model): ?string
    {
        $choice = new ModelChoice($provider->type->driver(), $provider->api_key, $provider->base_url, $model, ModelLabels::for($model), ref: $provider->id);

        try {
            PinnedRequests::during($choice->url, fn() => (new CheckAgent)->prompt('Answer with ok.', provider: Ai::build($choice->providerConfig())->name(), model: $model, timeout: self::SECONDS));

            return null;
        } catch (InvalidApiKeyException) {
            $reason = 'it refused the key';
        } catch (FailoverableException) {
            $reason = 'it was busy';
        } catch (AiProviderRefused | ConnectionException) {
            $reason = "Coresmith couldn't reach it";
        } catch (RequestException $exception) {
            $reason = $exception->response->status() === 404 ? "it doesn't know that model" : 'it sent back an error';
        } catch (Throwable) {
            $reason = 'it sent back an error';
        }

        return "{$provider->type->name()} didn't answer with {$model}: {$reason}. Pick another model.";
    }
}
