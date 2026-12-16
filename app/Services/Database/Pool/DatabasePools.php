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

    public function suits(ManagedDatabase $database): PoolMode
    {
        $apps = $database->applications()->get();

        return $apps->isEmpty() || $apps->contains(fn(Application $application): bool => $application->type === ApplicationType::Php) ? PoolMode::Session : PoolMode::Transaction;
    }

    public function begin(SSHConnection $connection, DatabasePool $pool): void
    {
        $database = $pool->database;
        $this->settle($connection, $database->server);

        if (!$this->server->letsIn($connection, $database)) {
            throw new PoolRefused("The pool on {$database->server->name} didn't let {$database->db_user} in, so your apps still connect as before. Rotate the password on this page, then try again.");
        }

        $pool->forceFill(['state' => DatabasePool::ON, 'error' => null, 'switched_at' => now()])->save();
        $this->handOver($database);
    }

    public function end(DatabasePool $pool): void
    {
        $pool->forceFill(['state' => DatabasePool::ENDING, 'error' => null, 'switched_at' => now()])->save();
        $this->handOver($pool->database);
    }

    public function settle(SSHConnection $connection, Server $server): void
    {
        $this->on($server)
            ->filter(fn(DatabasePool $pool): bool => $pool->state === DatabasePool::ENDING && $this->toDeploy($pool)->isEmpty())
            ->each(fn(DatabasePool $pool) => $pool->delete());

        $pools = $this->on($server);
        $pools->isEmpty() ? $this->server->remove($connection) : $this->server->keep($connection, $pools->all());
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
        return DatabasePool::query()->with('database')->where('state', '!=', DatabasePool::FAILED)
            ->whereHas('database', fn(Builder $databases) => $databases->where('server_id', $server->getKey()))
            ->orderBy('id')->get();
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
