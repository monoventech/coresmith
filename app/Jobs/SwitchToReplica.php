<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\EngineBusy;
use App\Exceptions\ReplicaRefused;
use App\Models\DatabaseReplica;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\Database\Replica\ReplicaSwitch;
use App\Services\Database\Replica\ReplicaTurn;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SwitchToReplica implements ShouldQueue
{
    use Queueable;

    public const TURN_SECONDS = 3;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 1;

    public int $timeout = 900;

    public function __construct(public readonly DatabaseReplica $replica, public readonly bool $without)
    {
        $this->onQueue('server-tasks');
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(ReplicaSwitch::QUEUE_MINUTES);
    }

    public function handle(ReplicaSwitch $switch, DatabaseReplicas $replicas): void
    {
        ReplicaTurn::take($this->replica, fn() => $this->switch($switch, $replicas)) || $this->release(self::TURN_SECONDS);
    }

    public function failed(?Throwable $exception): void
    {
        KeepReplica::dispatch($this->replica);
    }

    private function switch(ReplicaSwitch $switch, DatabaseReplicas $replicas): void
    {
        $replica = $this->replica->fresh(['server', 'replicaServer']);

        if ($replica === null || !$switch->waiting($replica)) {
            return;
        }

        $servers = [$replica->server, $replica->replicaServer];

        try {
            $this->without ? $switch->without($replica) : $switch->over($replica);
            $replicas->switched($replica);
        } catch (EngineBusy) {
            $replicas->notSwitched($replica, "A backup or a restore is running on {$replica->server?->name}. Try again once it's done.");
        } catch (ReplicaRefused $refused) {
            $replicas->notSwitched($replica, $refused->getMessage());
        } catch (Throwable $e) {
            report($e);
            KeepReplica::dispatch($replica)->delay(KeepReplica::SOON_SECONDS);
        } finally {
            $replicas->letGo(...$servers);
        }
    }
}
