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
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class StartReplica implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $maxExceptions = 1;

    public int $timeout = 2700;

    public function __construct(public readonly DatabaseReplica $replica, public readonly bool $aside = false)
    {
        $this->onQueue('provisioning');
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

        if ($replica?->state !== DatabaseReplica::STARTING) {
            return;
        }

        try {
            $replicas->start($replica, $this->aside);
            KeepReplica::dispatch($replica)->delay(KeepReplica::SOON_SECONDS);
        } catch (EngineBusy) {
            $this->refuse("A backup or a restore is running on {$replica->server?->name}. Try again once it's done.");
        } catch (ReplicaRefused $refused) {
            $this->refuse($refused->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->refuse("Coresmith couldn't make the replica. " . SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)));
        } finally {
            $replicas->letGo($replica->server, $replica->replicaServer);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->refuse('Making the replica stopped before it finished. Try again.');
    }

    private function refuse(string $why): void
    {
        DatabaseReplica::query()->whereKey($this->replica->getKey())->where('state', DatabaseReplica::STARTING)->update(['state' => DatabaseReplica::FAILED, 'error' => Str::limit($why, 497)]);
    }
}
