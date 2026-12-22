<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Git;

use App\Models\SourceProvider;
use Illuminate\Support\Facades\Cache;

final class OAuthRepositoryCatalog
{
    public const MAX_PAGES = 5;

    public const PAGE = 100;

    private const MINUTES = 5;

    private const BRANCH_MINUTES = 2;

    private const REFETCH_SECONDS = 60;

    public function __construct(private readonly GitProviderFactory $clients) {}

    public static function key(SourceProvider $provider): string
    {
        return 'oauth:repositories:' . config('app.env') . ':' . $provider->getKey();
    }

    public static function branchesKey(SourceProvider $provider, string $repositoryId): string
    {
        return self::key($provider) . ':branches:' . $repositoryId;
    }

    public static function notVisible(SourceProvider $provider): string
    {
        return "{$provider->type->label()} doesn't show that repository to the account Coresmith is connected as. Pick another, or check that {$provider->name} can see it.";
    }

    public static function unavailable(SourceProvider $provider): string
    {
        return "That {$provider->type->label()} connection isn't available. Pick another one, or connect {$provider->type->label()} again in Git settings.";
    }

    public static function unreachable(SourceProvider $provider): string
    {
        return "Coresmith couldn't reach {$provider->type->label()} to check that repository. Try again in a minute.";
    }

    /**
     * @return array{total: int, truncated: bool, repositories: list<array{id: string, full_name: string, ssh_url: string, default_branch: string, private: bool}>}
     */
    public function for(SourceProvider $provider): array
    {
        $cached = Cache::get(self::key($provider));

        return is_array($cached) && is_array($cached['repositories'] ?? null) ? $cached : $this->fetch($provider);
    }

    /**
     * @return array{id: string, full_name: string, ssh_url: string, default_branch: string, private: bool}|null
     */
    public function find(SourceProvider $provider, string $repositoryId): ?array
    {
        if (preg_match('/^(?:' . Repository::ID_PATTERN . ')\z/', $repositoryId) !== 1) {
            return null;
        }

        $known = $this->entry($this->for($provider), $repositoryId);

        if ($known !== null || !Cache::add(self::key($provider) . ':refetched', true, self::REFETCH_SECONDS)) {
            return $known;
        }

        return $this->entry($this->fetch($provider), $repositoryId);
    }

    /**
     * @param  array{id: string, full_name: string, default_branch: string}  $repository
     * @return list<string>
     */
    public function branches(SourceProvider $provider, array $repository): array
    {
        return Cache::remember(
            self::branchesKey($provider, $repository['id']),
            self::BRANCH_MINUTES * 60,
            fn(): array => array_values(array_unique([$repository['default_branch'], ...$this->clients->for($provider)->branches($repository['full_name'])])),
        );
    }

    public function forget(SourceProvider $provider): void
    {
        Cache::forget(self::key($provider));
    }

    /**
     * @return array{total: int, truncated: bool, repositories: list<array{id: string, full_name: string, ssh_url: string, default_branch: string, private: bool}>}
     */
    private function fetch(SourceProvider $provider): array
    {
        $repositories = $this->clients->for($provider)->listRepositories(self::MAX_PAGES)
            ->filter(fn(Repository $repository): bool => $repository->id !== '')
            ->map(fn(Repository $repository): array => $repository->toArray())
            ->values()
            ->all();
        $catalog = [
            'total' => count($repositories),
            'truncated' => count($repositories) >= self::MAX_PAGES * self::PAGE,
            'repositories' => $repositories,
        ];

        Cache::put(self::key($provider), $catalog, self::MINUTES * 60);

        return $catalog;
    }

    /**
     * @param  array{total: int, truncated: bool, repositories: list<array{id: string, full_name: string, ssh_url: string, default_branch: string, private: bool}>}  $catalog
     * @return array{id: string, full_name: string, ssh_url: string, default_branch: string, private: bool}|null
     */
    private function entry(array $catalog, string $repositoryId): ?array
    {
        foreach ($catalog['repositories'] as $repository) {
            if ($repository['id'] === $repositoryId) {
                return $repository;
            }
        }

        return null;
    }
}
