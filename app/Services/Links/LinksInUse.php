<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Links;

use App\Models\Application;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Services\Deployment\AppSettings;
use App\Services\Deployment\EnvironmentFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final readonly class LinksInUse
{
    public function __construct(private AppSettings $settings, private EnvironmentFile $environment) {}

    /**
     * @return list<int>
     */
    public function ports(string $databases, ?string $apps = null): array
    {
        $address = $this->address($databases);
        $open = $address === null ? [] : $this->open($databases);

        return $open === [] ? [] : $this->apps($databases, $apps)
            ->flatMap(fn(Application $application): array => [...$this->at($address, $open, $this->settings->running($application)), ...$this->at($address, $open, (string) $application->env_variables)])
            ->unique()
            ->values()
            ->all();
    }

    public function removal(Server $databases): ?string
    {
        $address = $databases->unreachable_since === null ? $this->address((string) $databases->getKey()) : null;
        $open = $address === null ? [] : $this->open((string) $databases->getKey());

        foreach ($open === [] ? [] : $this->apps((string) $databases->getKey()) as $application) {
            if ($this->at($address, $open, (string) $application->env_variables) !== []) {
                return "{$application->name}'s variables still point at a database on {$databases->name}. Change them first.";
            }

            if ($this->at($address, $open, $this->settings->running($application)) !== []) {
                return "{$application->name} still runs with a database on {$databases->name}. Restart it with its new variables first.";
            }
        }

        return null;
    }

    private function address(string $databases): ?string
    {
        return Server::query()->whereKey($databases)->value('link_address');
    }

    /**
     * @return list<int>
     */
    private function open(string $databases): array
    {
        $ports = ManagedDatabase::query()->where('server_id', $databases)->distinct()->pluck('port');
        $pooled = ManagedDatabase::query()->where('server_id', $databases)->whereHas('pool', fn(Builder $pool) => $pool->whereIn('state', [DatabasePool::ON, DatabasePool::ENDING]))->exists();

        return $ports->push(...($pooled ? [DatabasePool::PORT] : []))->map(fn(mixed $port): int => (int) $port)->unique()->values()->all();
    }

    /**
     * @return Collection<int, Application>
     */
    private function apps(string $databases, ?string $apps = null): Collection
    {
        return Application::query()
            ->whereIn('server_id', ServerLink::query()->where('database_server_id', $databases)->when($apps !== null, fn(Builder $links) => $links->where('app_server_id', $apps))->select('app_server_id'))
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  list<int>  $open
     * @return list<int>
     */
    private function at(string $address, array $open, string $variables): array
    {
        if (!str_contains($variables, $address)) {
            return [];
        }

        $values = $this->environment->parse($variables);
        $ports = collect($values)->flatMap(function (string $value, string $name) use ($address, $open, $values): array {
            if ($value === $address) {
                $port = $values[Str::replaceLast('HOST', 'PORT', $name)] ?? null;

                return is_numeric($port) ? [(int) $port] : $open;
            }

            return preg_match_all('/(?<![\d.])' . preg_quote($address, '/') . ':(\d+)/', $value, $found) > 0 ? array_map(intval(...), $found[1]) : [];
        });

        return $ports->intersect($open)->unique()->values()->all();
    }
}
