<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ReplicaRefused;
use App\Models\DatabaseReplica;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\Database\Replica\ReplicaSwitch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class KeepReplica implements ShouldQueue
{
    use Queueable;

    public const SOON_SECONDS = 5;

    public const LOCK_SECONDS = 2760;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 2700;

    public function __construct(public readonly DatabaseReplica $replica)
    {
        $this->onQueue('server-tasks');
    }

    public static function turn(DatabaseReplica $replica): WithoutOverlapping
    {
        return (new WithoutOverlapping("database-replica:{$replica->getKey()}"))->shared()->expireAfter(self::LOCK_SECONDS);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [self::turn($this->replica)->dontRelease()];
    }

    public function handle(DatabaseReplicas $replicas, ReplicaSwitch $switch): void
    {
        $replica = $this->replica->fresh(['server', 'replicaServer']);

        if ($replica === null) {
            return;
        }

        $servers = [$replica->server, $replica->replicaServer];

        try {
            $replica->state === DatabaseReplica::SWITCHING ? $this->recover($replica, $switch, $replicas) : $replicas->keep($replica);
        } finally {
            $replicas->letGo(...$servers);
        }

        if ($replica->refresh()->state === DatabaseReplica::COPYING) {
            self::dispatch($replica)->delay(self::SOON_SECONDS);
        }
    }

    private function recover(DatabaseReplica $replica, ReplicaSwitch $switch, DatabaseReplicas $replicas): void
    {
        try {
            $switch->recover($replica);
            $replicas->switched($replica);
        } catch (ReplicaRefused $refused) {
            $replicas->notSwitched($replica, $refused->getMessage());
        }
    }
}
