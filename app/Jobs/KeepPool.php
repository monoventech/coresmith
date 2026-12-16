<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\PoolRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Models\DatabasePool;
use App\Models\Server;
use App\Services\Database\Pool\DatabasePools;
use App\Services\SSH\SSHConnectionManager;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class KeepPool implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 1;

    public int $timeout = 900;

    public function __construct(public readonly Server $server, public readonly ?DatabasePool $starting = null)
    {
        $this->onQueue('server-tasks');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("database-pools:{$this->server->getKey()}"))->releaseAfter(10)->expireAfter($this->timeout)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function handle(SSHConnectionManager $connections, DatabasePools $pools): void
    {
        $starting = $this->starting?->fresh('database.server');

        if ($this->starting !== null && $starting?->state !== DatabasePool::STARTING) {
            return;
        }

        try {
            $connection = $connections->for($this->server);
            $starting === null ? $pools->settle($connection, $this->server) : $pools->begin($connection, $starting);
            $starting === null || activity()->performedOn($starting->database)->withProperties(['size' => $starting->size])->log('database_pool_on');
        } catch (PoolRefused $refused) {
            $this->refuse($refused->getMessage());
        } catch (RuntimeException $e) {
            report($e);
            $this->refuse("Coresmith couldn't set up the pool. " . SSHCommandFailedException::reason($e));
        } finally {
            $connections->disconnect($this->server);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->refuse('Setting up the pool stopped before it finished. Try again.');
    }

    private function refuse(string $why): void
    {
        $this->starting?->newQuery()->whereKey($this->starting->getKey())->where('state', DatabasePool::STARTING)->update(['state' => DatabasePool::FAILED, 'error' => Str::limit($why, 497)]);
    }
}
