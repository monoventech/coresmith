<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ReplicaRefused;
use App\Models\DatabaseReplica;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\Database\Replica\ReplicaRemoval;
use App\Services\Database\Replica\ReplicaTurn;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class EndReplica implements ShouldQueue
{
    use Queueable;

    public const TURN_SECONDS = 10;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 3;

    public int $timeout = 1200;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly DatabaseReplica $replica, public readonly string $before = DatabaseReplica::FAILED)
    {
        $this->onQueue('server-tasks');
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHour();
    }

    public function handle(ReplicaRemoval $removal, DatabaseReplicas $replicas): void
    {
        ReplicaTurn::take($this->replica, fn() => $this->end($removal, $replicas)) || $this->release(self::TURN_SECONDS);
    }

    public function failed(?Throwable $exception): void
    {
        DatabaseReplica::query()->whereKey($this->replica->getKey())->where('state', DatabaseReplica::STOPPING)->update(['state' => $this->before, 'error' => "Coresmith couldn't remove the replica. Check that the server with the live databases is online, then remove it again."]);
    }

    private function end(ReplicaRemoval $removal, DatabaseReplicas $replicas): void
    {
        $replica = $this->replica->fresh(['server', 'replicaServer']);

        if ($replica?->state !== DatabaseReplica::STOPPING) {
            return;
        }

        $server = $replica->server;
        $details = ['engine' => $replica->engine(), 'on' => $replica->replicaServer?->name];

        try {
            $removal->end($replica);
            $server === null || activity()->performedOn($server)->withProperties($details)->log('replica_removed');
        } catch (ReplicaRefused $refused) {
            $replicas->notRemoved($replica, $this->before, $refused->getMessage());
        } finally {
            $replicas->letGo($replica->server, $replica->replicaServer);
        }
    }
}
