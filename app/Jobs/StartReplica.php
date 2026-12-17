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
use App\Services\Database\Replica\ReplicaTurn;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class StartReplica implements ShouldQueue
{
    use Queueable;

    public const TURN_SECONDS = 10;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 1;

    public int $timeout = 2700;

    public function __construct(public readonly DatabaseReplica $replica, public readonly bool $aside = false, public readonly ?string $from = null)
    {
        $this->onQueue('provisioning');
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHour();
    }

    public function handle(DatabaseReplicas $replicas): void
    {
        ReplicaTurn::take($this->replica, fn() => $this->start($replicas)) || $this->release(self::TURN_SECONDS);
    }

    public function failed(?Throwable $exception): void
    {
        app(DatabaseReplicas::class)->refused($this->replica, 'Making the replica stopped before it finished. Try again.', $this->from);
    }

    private function start(DatabaseReplicas $replicas): void
    {
        $replica = $this->replica->fresh(['server', 'replicaServer']);

        if ($replica?->state !== DatabaseReplica::STARTING) {
            return;
        }

        $servers = [$replica->server, $replica->replicaServer];

        try {
            $replicas->start($replica, $this->aside);
            KeepReplica::dispatch($replica)->delay(KeepReplica::SOON_SECONDS);
        } catch (EngineBusy) {
            $replicas->refused($replica, "A backup or a restore is running on {$replica->server?->name}. Try again once it's done.", $this->from);
        } catch (ReplicaRefused $refused) {
            $replicas->refused($replica, $refused->getMessage(), $this->from);
        } catch (Throwable $e) {
            report($e);
            $replicas->refused($replica, "Coresmith couldn't make the replica. " . SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)), $this->from);
        } finally {
            $replicas->letGo(...$servers);
        }
    }
}
