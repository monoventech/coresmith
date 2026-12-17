<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\EngineBusy;
use App\Exceptions\ReplicaRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Models\DatabaseReplica;
use App\Services\Database\Replica\DatabaseReplicas;
use App\Services\Database\Replica\ReplicaSwitch;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class SwitchToReplica implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 1;

    public int $timeout = 600;

    public function __construct(public readonly DatabaseReplica $replica, public readonly bool $without)
    {
        $this->onQueue('provisioning');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [KeepReplica::turn($this->replica, $this->timeout)->releaseAfter(3)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(20);
    }

    public function handle(ReplicaSwitch $switch, DatabaseReplicas $replicas): void
    {
        $replica = $this->replica->fresh(['server', 'replicaServer']);

        if ($replica?->state !== DatabaseReplica::SWITCHING) {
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
            $replicas->notSwitched($replica, "Coresmith couldn't switch. " . SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)));
        } finally {
            $replicas->letGo(...$servers);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Cache::lock(KeepReplica::turn($this->replica, $this->timeout)->getLockKey($this))->forceRelease();
        KeepReplica::dispatch($this->replica);
    }
}
