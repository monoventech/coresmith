<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DatabaseReplica;
use App\Services\Database\Replica\DatabaseReplicas;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class EndReplica implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 3;

    public int $timeout = 900;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly DatabaseReplica $replica)
    {
        $this->onQueue('server-tasks');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [KeepReplica::turn($this->replica, $this->timeout)->releaseAfter(10)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHour();
    }

    public function handle(DatabaseReplicas $replicas): void
    {
        $replica = $this->replica->fresh(['server', 'replicaServer']);

        if ($replica?->state !== DatabaseReplica::STOPPING) {
            return;
        }

        $server = $replica->server;
        $details = ['engine' => $replica->engine(), 'on' => $replica->replicaServer?->name];

        try {
            $replicas->end($replica);
        } finally {
            $replicas->letGo($replica->server, $replica->replicaServer);
        }

        $server === null || activity()->performedOn($server)->withProperties($details)->log('replica_removed');
    }

    public function failed(?Throwable $exception): void
    {
        DatabaseReplica::query()->whereKey($this->replica->getKey())->update(['state' => DatabaseReplica::FAILED, 'error' => "Coresmith couldn't remove the replica everywhere. Check that both servers are online, then remove it again."]);
    }
}
