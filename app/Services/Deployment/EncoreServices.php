<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Models\Application;
use App\Services\Git\Repository;
use App\Services\Moves\Servers\MoveSnapshot;
use App\Stacks\GoFrameworks;
use App\Stacks\GoTooling;
use Illuminate\Support\Collection;

final class EncoreServices
{
    public const UNREACHABLE = 'http://127.0.0.1:9';

    public static function name(Application $application): ?string
    {
        $name = GoTooling::fromArray(((array) $application->stack)['language_tooling'] ?? null)?->encore['service'] ?? null;

        return $name ?? (basename(trim((string) $application->directory, '/')) ?: null);
    }

    public function target(Application $caller, string $service): ?Application
    {
        return self::name($caller) === $service ? $caller : $this->candidates($caller, $service)->first();
    }

    /**
     * @return list<Application>
     */
    public function tied(Application $caller, string $service): array
    {
        $candidates = $this->candidates($caller, $service);
        $first = $candidates->first();

        if ($first === null || self::name($caller) === $service) {
            return [];
        }

        $tied = $candidates->filter(fn(Application $candidate): bool => $this->rank($caller, $candidate) === $this->rank($caller, $first))->values()->all();

        return count($tied) > 1 ? $tied : [];
    }

    /**
     * @return Collection<int, Application>
     */
    public function callers(Application $target): Collection
    {
        $name = self::name($target);
        $repository = self::repository($target);
        $frontend = EncoreFrontends::tooling($target);

        if ($frontend !== null) {
            return $this->encoreApps($target)
                ->filter(function (Application $caller) use ($frontend, $repository): bool {
                    $encore = GoTooling::fromArray(((array) $caller->stack)['language_tooling'] ?? null)?->encore;

                    return $caller->current_release !== null && self::repository($caller) === $repository && $encore !== null
                        && (in_array($frontend['name'], $encore['frontends'], true) || ($encore['gateway'] !== null && in_array(self::name($caller), $frontend['gateways'], true)));
                })
                ->values();
        }

        return $this->encoreApps($target)
            ->filter(function (Application $caller) use ($name, $repository): bool {
                $encore = GoTooling::fromArray(((array) $caller->stack)['language_tooling'] ?? null)?->encore;

                return $caller->current_release !== null && self::repository($caller) === $repository && $encore !== null
                    && (in_array($name, $encore['calls'], true) || in_array($name, $encore['gateways'], true) || $encore['gateway'] !== null);
            })
            ->values();
    }

    /**
     * @return Collection<int, Application>
     */
    public function siblings(Application $application): Collection
    {
        $repository = self::repository($application);

        return $this->encoreApps($application)->filter(fn(Application $other): bool => self::repository($other) === $repository)->values();
    }

    public function url(Application $caller, Application $target): ?string
    {
        $serving = $this->serving($target);

        if ($serving->server_id === $caller->server_id) {
            return 'http://127.0.0.1:' . (int) $serving->base_port;
        }

        $domain = $serving->openableDomain();

        return $domain === null ? null : "https://{$domain}";
    }

    private function serving(Application $target): Application
    {
        $move = $target->activeMove;

        return $move !== null && $move->deploying() ? MoveSnapshot::side($move, MoveSnapshot::FROM) ?? $target : $target;
    }

    /**
     * @return Collection<int, Application>
     */
    private function candidates(Application $caller, string $service): Collection
    {
        $repository = self::repository($caller);

        return $this->encoreApps($caller)
            ->filter(fn(Application $candidate): bool => self::name($candidate) === $service && self::repository($candidate) === $repository)
            ->sortBy(fn(Application $candidate): array => [...$this->rank($caller, $candidate), (string) $candidate->slug])
            ->values();
    }

    /**
     * @return array{int, int}
     */
    private function rank(Application $caller, Application $candidate): array
    {
        return [$candidate->repository_branch === $caller->repository_branch ? 0 : 1, $candidate->server_id === $caller->server_id ? 0 : 1];
    }

    /**
     * @return Collection<int, Application>
     */
    private function encoreApps(Application $other): Collection
    {
        return Application::query()
            ->where('team_id', $other->team_id)
            ->where('framework', GoFrameworks::ENCORE)
            ->whereKeyNot($other->getKey())
            ->with(['server', 'activeMove'])
            ->orderBy('slug')
            ->get();
    }

    /**
     * @return array{repository: string, branch: string}
     */
    public static function scope(Application $application): array
    {
        return ['repository' => self::repository($application), 'branch' => (string) $application->repository_branch];
    }

    public static function sameRepository(Application $one, Application $other): bool
    {
        return $one->team_id === $other->team_id && self::repository($one) === self::repository($other);
    }

    private static function repository(Application $application): string
    {
        return strtolower(Repository::display((string) $application->repository_url));
    }
}
