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
use App\Models\ApplicationMove;
use App\Models\DatabaseEngine;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\DatabaseUsage;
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

    public function __construct(private PoolServer $server, private DatabaseConnections $connections, private ServerLinks $links, private CoresmithDatabase $own, private DatabaseUsage $usage) {}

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

        if ($pool?->running()) {
            $back = $pool->state === DatabasePool::ENDING;
            $pool->update([...$asked, 'state' => DatabasePool::ON, 'updated_at' => now(), ...($back ? ['switched_at' => now()] : [])]);
            $back && $this->handOver($database);

            return $pool;
        }

        return DatabasePool::query()->updateOrCreate(['database_id' => $database->getKey()], [...$asked, 'state' => DatabasePool::STARTING, 'switched_at' => null, 'updated_at' => now()]);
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

    /**
     * @param  array<string, mixed>  $before
     */
    public function refuse(Server $server, ?DatabasePool $pool, string $why, array $before = []): void
    {
        $error = Str::limit($why, 497);

        if ($pool === null) {
            DatabasePool::onServer($server)->whereNotNull('down_since')->update(['error' => $error]);

            return;
        }

        DatabasePool::query()->whereKey($pool->getKey())->where('state', DatabasePool::STARTING)->update(['state' => DatabasePool::FAILED, 'changing' => false, 'error' => $error]);
        DatabasePool::query()->whereKey($pool->getKey())->where('state', DatabasePool::ON)->where('changing', true)->update(['changing' => false, 'error' => $error, ...$before]);
    }

    /**
     * @param  array<string, mixed>  $before
     */
    public function giveUp(SSHConnection $connection, DatabasePool $pool, string $why, array $before = []): void
    {
        $server = $connection->server();
        $this->refuse($server, $pool, $why, $before);

        if ($pool->fresh()?->state === DatabasePool::FAILED) {
            rescue(fn() => $this->settle($connection, $server, upkeep: false), report: false);
        }
    }

    /**
     * @return Collection<int, Application>
     */
    public function end(DatabasePool $pool): Collection
    {
        $pool->forceFill(['state' => DatabasePool::ENDING, 'changing' => false, 'error' => null, 'switched_at' => now()])->save();

        return $this->handOver($pool->database);
    }

    public function settle(SSHConnection $connection, Server $server, bool $upkeep = true): void
    {
        $this->on($server)
            ->filter(fn(DatabasePool $pool): bool => $pool->state === DatabasePool::ENDING && $this->toRestart($pool)->isEmpty() && $this->toEdit($pool)->isEmpty())
            ->each(fn(DatabasePool $pool) => DatabasePool::query()->whereKey($pool->getKey())->where('state', DatabasePool::ENDING)->delete());

        $pools = $this->on($server);
        $pools->isEmpty() ? $this->server->remove($connection) : $this->server->keep($connection, $pools->all(), $upkeep);

        if ($upkeep) {
            DatabasePool::query()->whereKey($pools->modelKeys())->whereIn('state', DatabasePool::RUNNING)->where('changing', false)->whereNotNull('error')->update(['error' => null]);
        }
    }

    /**
     * @return Collection<int, Application>
     */
    public function toRestart(DatabasePool $pool): Collection
    {
        if ($pool->switched_at === null) {
            return new Collection;
        }

        $database = $pool->database;
        $moving = $pool->state === DatabasePool::ENDING ? $database->applications()->whereHas('moves', fn(Builder $moves) => $moves->whereIn('state', ApplicationMove::ACTIVE))->pluck('applications.id')->all() : [];
        $older = $database->applications()->where(fn(Builder $apps) => $apps->onSettingsFromBefore($pool->switched_at))->pluck('applications.id')->all();

        return $database->applications()
            ->where(fn(Builder $apps) => $apps->whereNotNull('current_release')->orWhereHas('deployments', fn(Builder $deployments) => $deployments->whereIn('status', [DeploymentStatus::Pending, DeploymentStatus::Running])))
            ->orderBy('name')->get()
            ->filter(fn(Application $application): bool => in_array($application->getKey(), $moving, true) || ($this->connections->behind($application, $database) ?? in_array($application->getKey(), $older, true)))
            ->values();
    }

    /**
     * @return Collection<int, Application>
     */
    public function toEdit(DatabasePool $pool): Collection
    {
        $database = $pool->database;

        return $pool->state !== DatabasePool::ENDING ? new Collection : Application::query()
            ->where('server_id', $database->server_id)->whereNotNull('current_release')
            ->whereDoesntHave('databases', fn(Builder $databases) => $databases->where('databases.id', $database->getKey()))
            ->orderBy('name')->get()
            ->filter(fn(Application $application): bool => preg_match('/\b' . DatabasePool::PORT . '\b/', (string) $application->env_variables) === 1 && $this->usage->mentions($application, $database))
            ->values();
    }

    /**
     * @return Collection<int, DatabasePool>
     */
    private function on(Server $server): Collection
    {
        return DatabasePool::onServer($server)->where('state', '!=', DatabasePool::FAILED)->get();
    }

    /**
     * @return Collection<int, Application>
     */
    private function handOver(ManagedDatabase $database): Collection
    {
        $database->unsetRelation('pool');
        $database->applications()->with('server')->get()->each(fn(Application $application) => $this->links->open($application, $database));

        return $this->connections->restart($database);
    }
}
