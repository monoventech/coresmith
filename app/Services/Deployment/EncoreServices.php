<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\PowerState;
use App\Models\Application;
use App\Services\Git\Repository;
use App\Stacks\GoFrameworks;
use App\Stacks\GoTooling;
use Illuminate\Support\Collection;

final class EncoreServices
{
    public static function name(Application $application): ?string
    {
        $name = GoTooling::fromArray(((array) $application->stack)['language_tooling'] ?? null)?->encore['service'] ?? null;

        return $name ?? (basename(trim((string) $application->directory, '/')) ?: null);
    }

    public function target(Application $caller, string $service): ?Application
    {
        if (self::name($caller) === $service) {
            return $caller;
        }

        $repository = strtolower(Repository::display((string) $caller->repository_url));

        return Application::query()
            ->where('team_id', $caller->team_id)
            ->where('framework', GoFrameworks::ENCORE)
            ->whereKeyNot($caller->getKey())
            ->get()
            ->first(fn(Application $candidate): bool => self::name($candidate) === $service && strtolower(Repository::display((string) $candidate->repository_url)) === $repository);
    }

    /**
     * @return Collection<int, Application>
     */
    public function callers(Application $target): Collection
    {
        $name = self::name($target);
        $repository = strtolower(Repository::display((string) $target->repository_url));

        return Application::query()
            ->where('team_id', $target->team_id)
            ->where('framework', GoFrameworks::ENCORE)
            ->whereKeyNot($target->getKey())
            ->whereNotNull('current_release')
            ->where(fn($query) => $query->whereNull('power_state')->orWhere('power_state', '!=', PowerState::Stopped->value))
            ->with('server')
            ->orderBy('slug')
            ->get()
            ->filter(fn(Application $caller): bool => strtolower(Repository::display((string) $caller->repository_url)) === $repository && in_array($name, GoTooling::fromArray(((array) $caller->stack)['language_tooling'] ?? null)?->encore['calls'] ?? [], true))
            ->values();
    }

    public function url(Application $caller, Application $target): ?string
    {
        if ($target->server_id === $caller->server_id) {
            return 'http://127.0.0.1:' . (int) $target->base_port;
        }

        $domain = $target->openableDomain();

        return $domain === null ? null : "https://{$domain}";
    }
}
