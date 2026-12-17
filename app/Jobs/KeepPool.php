<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\PoolRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Models\Application;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\Pool\DatabasePools;
use App\Services\SSH\SSHConnectionManager;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class KeepPool implements ShouldQueue
{
    use Queueable;

    private const PATIENCE_SECONDS = 300;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 1;

    public int $timeout = 900;

    /**
     * @param  array<string, mixed>  $before
     */
    public function __construct(public readonly Server $server, public readonly ?DatabasePool $starting = null, public readonly array $before = [], public readonly ?User $by = null)
    {
        $this->onQueue('server-tasks');
    }

    public static function after(Application $application): void
    {
        ManagedDatabase::query()->with('server')
            ->where(fn(Builder $databases) => $databases->where('server_id', $application->server_id)->orWhereHas('applications', fn(Builder $apps) => $apps->whereKey($application->getKey())))
            ->whereHas('pool', fn(Builder $pool) => $pool->where('state', DatabasePool::ENDING))
            ->get()->pluck('server')->filter()->unique('id')
            ->each(fn(Server $server) => self::dispatch($server));
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [$this->turn()];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function runNow(): void
    {
        Cache::lock($this->turn()->getLockKey($this), $this->timeout)->block(self::PATIENCE_SECONDS, fn() => app()->call([$this, 'handle'], ['connections' => new SSHConnectionManager]));
    }

    public function handle(SSHConnectionManager $connections, DatabasePools $pools): void
    {
        $starting = $this->starting?->fresh('database.server');

        if ($this->starting !== null && $starting?->busy() !== true) {
            return;
        }

        $first = $starting?->state === DatabasePool::STARTING;

        try {
            $connection = $connections->for($this->server);
            $starting === null ? $pools->settle($connection, $this->server) : $pools->begin($connection, $starting);
            $starting === null || activity()->performedOn($starting->database)->causedBy($this->by)->withProperties(['size' => $starting->size])->log($first ? 'database_pool_on' : 'database_pool_changed');
        } catch (PoolRefused $refused) {
            $starting === null ? $pools->refuse($this->server, null, $refused->getMessage()) : $pools->giveUp($connection, $starting, $refused->getMessage(), $this->before);
        } catch (RuntimeException $e) {
            report($e);
            $pools->refuse($this->server, $this->starting, "Coresmith couldn't set up the pool. " . SSHCommandFailedException::reason($e), $this->before);
        } finally {
            $connections->disconnect($this->server);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(DatabasePools::class)->refuse($this->server, $this->starting, 'Setting up the pool stopped before it finished. Try again.', $this->before);
    }

    private function turn(): WithoutOverlapping
    {
        return (new WithoutOverlapping("database-pools:{$this->server->getKey()}"))->releaseAfter(10)->expireAfter($this->timeout);
    }
}
