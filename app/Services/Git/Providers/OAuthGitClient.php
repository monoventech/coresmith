<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Git\Providers;

use App\Exceptions\GitProviderException;
use App\Models\SourceProvider;
use App\Services\Git\Contracts\GitProvider;
use App\Services\Git\RefusalReason;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

abstract class OAuthGitClient implements GitProvider
{
    public const TOKEN_SKEW_SECONDS = 300;

    private const REFRESH_LOCK_SECONDS = 30;

    private const QUICK_TIMEOUT_SECONDS = 5;

    private int $timeout = 20;

    private int $attempts = 2;

    public const NO_REDIRECTS = ['allow_redirects' => false];

    public function __construct(protected readonly SourceProvider $provider) {}

    abstract protected function apiRoot(): string;

    abstract protected function tokenEndpoint(): string;

    abstract protected function credentials(): array;

    abstract protected function providerName(): string;

    abstract public function deployKeyId(string $repository, string $publicKey): ?string;

    protected static function sameKey(string $listed, string $publicKey): bool
    {
        $body = fn(string $key): string => implode(' ', array_slice(preg_split('/\s+/', trim($key)) ?: [], 0, 2));

        return $body($publicKey) !== '' && $body($listed) === $body($publicKey);
    }

    public function quickly(): static
    {
        $copy = clone $this;
        $copy->timeout = self::QUICK_TIMEOUT_SECONDS;
        $copy->attempts = 1;

        return $copy;
    }

    public function token(): string
    {
        if (!$this->expiring()) {
            return $this->currentToken();
        }

        return Cache::lock('oauth-refresh:' . $this->provider->getKey(), self::REFRESH_LOCK_SECONDS)->block(self::REFRESH_LOCK_SECONDS, function (): string {
            $this->provider->refresh();

            return $this->expiring() ? $this->refresh() : $this->currentToken();
        });
    }

    private function expiring(): bool
    {
        $expiry = $this->provider->token_expires_at;

        return $expiry !== null && !$expiry->copy()->subSeconds(self::TOKEN_SKEW_SECONDS)->isFuture();
    }

    protected function currentToken(): string
    {
        $token = (string) $this->provider->access_token;

        if ($token === '') {
            throw new GitProviderException("This {$this->providerName()} connection has no access token. Connect it again from Settings, Git.");
        }

        return $token;
    }

    protected function refresh(): string
    {
        $refresh = (string) $this->provider->refresh_token;

        if ($refresh === '') {
            throw new GitProviderException("This {$this->providerName()} connection has expired and cannot be refreshed. Connect it again from Settings, Git.");
        }

        $response = Http::asForm()->withOptions(self::NO_REDIRECTS)->timeout(20)->post($this->tokenEndpoint(), array_merge($this->credentials(), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
        ]));

        if ($response->failed()) {
            throw new GitProviderException("{$this->providerName()} refused to refresh the connection: " . RefusalReason::for($response));
        }

        $token = (string) $response->json('access_token');

        $this->provider->forceFill([
            'access_token' => $token,
            'refresh_token' => (string) ($response->json('refresh_token') ?? $refresh),
            'token_expires_at' => now()->addSeconds((int) ($response->json('expires_in') ?? 7200)),
        ])->save();

        return $token;
    }

    protected function request(): PendingRequest
    {
        return Http::withToken($this->token())
            ->acceptJson()
            ->withOptions(self::NO_REDIRECTS)
            ->timeout($this->timeout)
            ->retry($this->attempts, 200, throw: false);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function get(string $path, array $query = []): Response
    {
        $request = $this->request();

        return $this->guard($query === [] ? $request->get($this->apiRoot() . $path) : $request->get($this->apiRoot() . $path, $query));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function post(string $path, array $payload): Response
    {
        return $this->guard($this->request()->post($this->apiRoot() . $path, $payload));
    }

    protected function delete(string $path): void
    {
        $this->request()->delete($this->apiRoot() . $path);
    }

    protected function guard(Response $response): Response
    {
        if ($response->failed()) {
            throw new GitProviderException("{$this->providerName()} rejected the request: " . RefusalReason::for($response), $response->status());
        }

        return $response;
    }
}
