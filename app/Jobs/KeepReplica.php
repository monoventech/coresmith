<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ReplicaRefused;
use App\Exceptions\ReplicaUnsettled;
use App\Models\DatabaseReplica;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\Database\Replica\ReplicaReach;
use App\Services\Database\Replica\ReplicaRemoval;
use App\Services\Database\Replica\ReplicaSwitch;
use App\Services\Database\Replica\ReplicaTurn;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class KeepReplica implements ShouldQueue
{
    use Queueable;

    public const SOON_SECONDS = 5;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly DatabaseReplica $replica)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(DatabaseReplicas $replicas, ReplicaSwitch $switch, ReplicaRemoval $removal): void
    {
        ReplicaTurn::take($this->replica, fn() => $this->look($replicas, $switch, $removal));

        if ($this->replica->fresh()?->state === DatabaseReplica::COPYING) {
            self::dispatch($this->replica)->delay(self::SOON_SECONDS);
        }
    }

    private function look(DatabaseReplicas $replicas, ReplicaSwitch $switch, ReplicaRemoval $removal): void
    {
        $replica = $this->replica->fresh(['server', 'replicaServer']);

        if ($replica === null) {
            return;
        }

        $servers = [$replica->server, $replica->replicaServer];

        try {
            if ($replica->state === DatabaseReplica::LEFT || ReplicaReach::gone($replica->replicaServer)) {
                $removal->clear($replica);

                return;
            }

            match (true) {
                $replica->state === DatabaseReplica::SWITCHING => $this->recover($replica, $replicas, $switch),
                $switch->unfinished($replica) => $this->resume($replica, $replicas, $switch),
                default => $replicas->keep($replica),
            };

            $switch->renew($replica);
        } finally {
            $replicas->letGo(...$servers);
        }
    }

    private function resume(DatabaseReplica $replica, DatabaseReplicas $replicas, ReplicaSwitch $switch): void
    {
        $switch->resume($replica);
        $replicas->switched($replica);
    }

    private function recover(DatabaseReplica $replica, DatabaseReplicas $replicas, ReplicaSwitch $switch): void
    {
        if ($switch->waiting($replica)) {
            return;
        }

        try {
            $switch->recover($replica);
            $replicas->switched($replica);
        } catch (ReplicaUnsettled) {
            return;
        } catch (ReplicaRefused $refused) {
            $replicas->notSwitched($replica, $refused->getMessage());
        } catch (Throwable $e) {
            report($e);
            $switch->lost($replica) && $replicas->notSwitched($replica, "Coresmith lost touch with {$replica->server?->name} during the switch. If {$replica->engine()} is stopped there, Coresmith starts it once the server answers. You can also switch without it.");
        }
    }
}
