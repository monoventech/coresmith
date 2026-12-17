<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Pool;

use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\DeploymentStatus;
use App\Enums\PoolMode;
use App\Exceptions\PoolRefused;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\EngineSettings;
use App\Services\Links\ServerLinks;
use App\Services\SSH\SSHConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final readonly class DatabasePools
{
    public const USUAL = 20;

    public const FEWEST = 5;

    private const LEFT_FREE = 20;

    public function __construct(private PoolServer $server, private DatabaseConnections $connections, private ServerLinks $links, private CoresmithDatabase $own) {}

    public function belongsOn(ManagedDatabase $database): bool
    {
        return $database->type === DatabaseType::Postgresql && $database->status === ManagedDatabase::READY && $database->db_password !== null && !$this->own->holds($database);
    }

    public function most(ManagedDatabase $database): int
    {
        $engine = DatabaseEngine::query()->where('server_id', $database->server_id)->where('type', DatabaseType::Postgresql)->first()?->settings();
        $taken = $this->on($database->server)->reject(fn(DatabasePool $pool): bool => $pool->database_id === $database->getKey())->sum('size');

        return max(self::FEWEST, ($engine->connections ?? EngineSettings::usualConnections(DatabaseType::Postgresql)) - self::LEFT_FREE - $taken);
    }

    public static function fewestConnections(Server $server, DatabaseType $type): int
    {
        $pooled = $type === DatabaseType::Postgresql ? (int) DatabasePool::onServer($server)->where('state', '!=', DatabasePool::FAILED)->get()->sum('size') : 0;

        return $pooled === 0 ? EngineSettings::FEWEST : max(EngineSettings::FEWEST, $pooled + self::LEFT_FREE);
    }

    public function suits(ManagedDatabase $database): PoolMode
    {
        $apps = $database->applications()->get();

        return $apps->isEmpty() || $apps->contains(fn(Application $application): bool => $application->type === ApplicationType::Php) ? PoolMode::Session : PoolMode::Transaction;
    }

    public function ask(ManagedDatabase $database, PoolMode $mode, int $size): DatabasePool
    {
        $pool = $database->pool;
        $asked = ['mode' => $mode, 'size' => $size, 'error' => null, 'changing' => true];

        if ($pool?->state === DatabasePool::ON) {
            return tap($pool)->update($asked);
        }

        if ($pool?->state !== DatabasePool::ENDING) {
            return DatabasePool::query()->updateOrCreate(['database_id' => $database->getKey()], [...$asked, 'state' => DatabasePool::STARTING, 'switched_at' => null]);
        }

        $pool->update([...$asked, 'state' => DatabasePool::ON, 'switched_at' => now()]);
        $this->handOver($database);

        return $pool;
    }

    public function begin(SSHConnection $connection, DatabasePool $pool): void
    {
        $database = $pool->database;
        $first = $pool->state === DatabasePool::STARTING;
        $this->settle($connection, $database->server, upkeep: false);

        if (!$this->server->letsIn($connection, $database)) {
            throw new PoolRefused("The pool on {$database->server->name} didn't let {$database->db_user} in. Rotate the password on this page, then try again.");
        }

        $pool->forceFill(['state' => DatabasePool::ON, 'changing' => false, 'error' => null, ...($first ? ['switched_at' => now()] : [])])->save();

        if ($first) {
            $this->handOver($database);
        }
    }

    public function refuse(Server $server, ?DatabasePool $pool, string $why): void
    {
        $error = Str::limit($why, 497);

        if ($pool === null) {
            DatabasePool::onServer($server)->whereNotNull('down_since')->update(['error' => $error]);

            return;
        }

        DatabasePool::query()->whereKey($pool->getKey())->where('state', DatabasePool::STARTING)->update(['state' => DatabasePool::FAILED, 'changing' => false, 'error' => $error]);
        DatabasePool::query()->whereKey($pool->getKey())->where('state', DatabasePool::ON)->where('changing', true)->update(['changing' => false, 'error' => $error]);
    }

    public function giveUp(SSHConnection $connection, DatabasePool $pool, string $why): void
    {
        $server = $connection->server();
        $this->refuse($server, $pool, $why);

        if ($pool->fresh()?->state === DatabasePool::FAILED) {
            rescue(fn() => $this->settle($connection, $server, upkeep: false), report: false);
        }
    }

    public function end(DatabasePool $pool): void
    {
        $pool->forceFill(['state' => DatabasePool::ENDING, 'changing' => false, 'error' => null, 'switched_at' => now()])->save();
        $this->handOver($pool->database);
    }

    public function settle(SSHConnection $connection, Server $server, bool $upkeep = true): void
    {
        $this->on($server)
            ->filter(fn(DatabasePool $pool): bool => $pool->state === DatabasePool::ENDING && $this->toDeploy($pool)->isEmpty())
            ->each(fn(DatabasePool $pool) => DatabasePool::query()->whereKey($pool->getKey())->where('state', DatabasePool::ENDING)->delete());

        $pools = $this->on($server);
        $pools->isEmpty() ? $this->server->remove($connection) : $this->server->keep($connection, $pools->all(), $upkeep);
    }

    /**
     * @return Collection<int, Application>
     */
    public function toDeploy(DatabasePool $pool): Collection
    {
        return $pool->database->applications()->whereNotNull('current_release')
            ->whereDoesntHave('deployments', fn(Builder $deployments) => $deployments->where('status', DeploymentStatus::Succeeded)->where('started_at', '>=', $pool->switched_at))
            ->orderBy('name')->get();
    }

    /**
     * @return Collection<int, DatabasePool>
     */
    private function on(Server $server): Collection
    {
        return DatabasePool::onServer($server)->where('state', '!=', DatabasePool::FAILED)->get();
    }

    private function handOver(ManagedDatabase $database): void
    {
        $database->unsetRelation('pool');
        $this->connections->refresh($database);

        foreach ($database->applications()->with('server')->get() as $application) {
            $this->links->open($application, $database);
        }
    }
}
