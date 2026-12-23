<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

use App\Enums\DeploymentStatus;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\User;
use App\Services\Deployment\ReleasePaths;
use App\Services\Runtime\Catalog;
use App\Services\Runtime\RuntimeLifecycle;
use App\Services\Teams\RouteKeys;
use App\Services\Teams\TeamAccess;

final readonly class ServerRuntimes
{
    private const EXACT = '/^(?:==?\s*)?v?\d+\.\d+\.\d+$/';

    private const PACKAGE_MANAGER = '/^bun@\d+\.\d+\.\d+/';

    public function __construct(private Catalog $catalog, private RuntimeLifecycle $lifecycle, private TeamAccess $access) {}

    /**
     * @return list<array{runtime: string, name: string, version: string, label: string, status: array{label: string, tone: string}, apps: list<array{name: string, href: string}>, hidden: int, kept: list<string>, remove_href: ?string, newest: ?string, moving: list<string>, staying: list<array{name: string, source: ?string}>, update_href: ?string}>
     */
    public function inventory(Server $server, User $user): array
    {
        $usage = $this->usage($server);
        $installed = (array) $server->installed_runtimes;
        $visible = $this->visible($server, $user);
        $updatable = $user->can('update', $server);
        $keys = array_keys($usage);

        foreach ($installed as $runtime => $versions) {
            foreach ((array) $versions as $version) {
                $keys[] = "{$runtime}@{$version}";
            }
        }

        $keys = array_values(array_unique($keys));
        usort($keys, function (string $a, string $b): int {
            [$runtimeA, $versionA] = explode('@', $a, 2);
            [$runtimeB, $versionB] = explode('@', $b, 2);

            return strcmp($this->catalog->label($runtimeA), $this->catalog->label($runtimeB)) ?: version_compare($versionB, $versionA);
        });

        return array_map(function (string $key) use ($server, $user, $usage, $installed, $visible, $updatable): array {
            [$runtime, $version] = explode('@', $key, 2);
            $runs = collect($usage[$key]['runs'] ?? []);
            $kept = collect($usage[$key]['kept'] ?? []);
            $seen = fn(Application $application): bool => in_array((string) $application->getKey(), $visible, true);
            $status = $this->lifecycle->status($runtime, $version);
            $onDisk = in_array($version, array_map('strval', (array) ($installed[$runtime] ?? [])), true);
            $newest = $runs->isEmpty() ? null : $this->newestPatch($runtime, $version);
            $moving = $newest !== null && $updatable ? $runs->filter(fn(Application $application): bool => $this->canMove($application, $user, $runtime, $visible)) : collect();
            $pinned = $newest === null ? collect() : $runs->filter($seen)->filter(fn(Application $application): bool => $this->stays($application, $runtime));

            return [
                'runtime' => $runtime,
                'name' => $this->catalog->label($runtime),
                'version' => $version,
                'label' => $this->catalog->label($runtime) . ' ' . $version,
                'status' => ['label' => $status->label(), 'tone' => $status->tone()],
                'apps' => $runs->filter($seen)->map(fn(Application $application): array => [
                    'name' => $application->name,
                    'href' => route('servers.applications.show', [app(RouteKeys::class)->server($application->server_id), $application]),
                ])->values()->all(),
                'hidden' => $runs->reject($seen)->count(),
                'kept' => $kept->filter($seen)->map(fn(Application $application): string => $application->name)->values()->all(),
                'remove_href' => $updatable && $onDisk && $runs->isEmpty() && $kept->isEmpty() ? route('servers.runtimes.destroy', [$server, $runtime, $version]) : null,
                'newest' => $newest,
                'moving' => $moving->map(fn(Application $application): string => $application->name)->values()->all(),
                'staying' => $pinned->map(fn(Application $application): array => ['name' => $application->name, 'source' => $this->exactPin($application, $runtime)])->values()->all(),
                'update_href' => $moving->isEmpty() ? null : route('servers.runtimes.update', [$server, $runtime, $version]),
            ];
        }, $keys);
    }

    /**
     * @return list<Application>
     */
    public function movable(Server $server, User $user, string $runtime, string $version): array
    {
        $visible = $this->visible($server, $user);

        return array_values(array_filter(
            $this->usage($server)["{$runtime}@{$version}"]['runs'] ?? [],
            fn(Application $application): bool => $this->canMove($application, $user, $runtime, $visible),
        ));
    }

    /**
     * @return array<string, array{runs: list<Application>, kept: list<Application>}>
     */
    public function usage(Server $server): array
    {
        $usage = [];
        $applications = $server->applications()->with('team')->orderBy('name')->get();
        $kept = Deployment::query()
            ->whereIn('application_id', $applications->modelKeys())
            ->where('status', DeploymentStatus::Succeeded)
            ->whereNotNull('release')
            ->latest('finished_at')
            ->latest('id')
            ->groupLimit(ReleasePaths::KEEP_RELEASES, 'application_id')
            ->get(['id', 'application_id', 'stack'])
            ->groupBy('application_id');

        foreach ($applications as $application) {
            $current = $application->runtimeVersions();

            foreach ($current as $runtime => $version) {
                $usage["{$runtime}@{$version}"]['runs'][] = $application;
            }

            foreach ($kept->get($application->getKey(), collect())->take(ReleasePaths::KEEP_RELEASES) as $release) {
                foreach ((array) (((array) $release->stack)['runtimes'] ?? []) as $runtime => $resolved) {
                    $version = is_array($resolved) ? ($resolved['version'] ?? null) : null;

                    if (!is_string($version) || ($current[$runtime] ?? null) === $version || in_array($application, $usage["{$runtime}@{$version}"]['kept'] ?? [], true)) {
                        continue;
                    }

                    $usage["{$runtime}@{$version}"]['kept'][] = $application;
                }
            }
        }

        return array_map(fn(array $use): array => ['runs' => $use['runs'] ?? [], 'kept' => $use['kept'] ?? []], $usage);
    }

    public function newestPatch(string $runtime, string $version): ?string
    {
        $line = $this->catalog->lineOf($runtime, $version);
        $latest = $line === null ? null : ($this->catalog->line($runtime, $line)['latest'] ?? null);

        return $latest !== null && version_compare($latest, $version, '>') ? $latest : null;
    }

    public function chosenExactly(Application $application, string $runtime): ?string
    {
        $pin = $application->pin($runtime);

        return $pin !== null && preg_match(self::EXACT, $pin) === 1 ? $pin : null;
    }

    public function exactPin(Application $application, string $runtime): ?string
    {
        $resolved = ((array) $application->stack)['runtimes'][$runtime] ?? null;

        if (!is_array($resolved) || !is_string($resolved['detail'] ?? null) || in_array($resolved['source'] ?? null, ['pin', 'default'], true)) {
            return null;
        }

        $detail = trim($resolved['detail']);

        return preg_match(self::EXACT, $detail) === 1 || preg_match(self::PACKAGE_MANAGER, $detail) === 1 ? (string) ($resolved['source'] ?? '') : null;
    }

    /**
     * @return list<string>
     */
    private function visible(Server $server, User $user): array
    {
        return $this->access->applicationsOn($user, $server)->pluck('id')->map(fn(mixed $id): string => (string) $id)->all();
    }

    /**
     * @param  list<string>  $visible
     */
    private function canMove(Application $application, User $user, string $runtime, array $visible): bool
    {
        return in_array((string) $application->getKey(), $visible, true) && !$this->stays($application, $runtime) && $user->can('deploy', $application);
    }

    private function stays(Application $application, string $runtime): bool
    {
        return $this->exactPin($application, $runtime) !== null || $this->chosenExactly($application, $runtime) !== null;
    }
}
