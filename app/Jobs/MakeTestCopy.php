<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\RestoreProgress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class MakeTestCopy implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public bool $failOnTimeout = true;

    public int $tries = 1;

    public int $timeout = 2700;

    public function __construct(public readonly ManagedDatabase $copy, public readonly ManagedDatabase $source, public readonly string $stamp, public readonly string $by)
    {
        $this->onQueue('provisioning');
    }

    public function handle(DatabaseBackups $backups): void
    {
        $progress = new RestoreProgress($this->copy, $this->stamp, $this->by);
        $progress->step('backing_up');
        $path = app()->call([new BackupDatabase($this->source, $this->stamp), 'handle']);

        if (!is_string($path)) {
            $progress->finish(false, "Coresmith couldn't back up {$this->source->name} first, so {$this->copy->name} is empty. " . ($this->source->fresh()?->last_backup_error ?? "Check {$this->source->server?->name} is online, then delete {$this->copy->name} and try again."));

            return;
        }

        $elsewhere = !$this->copy->server?->is($this->source->server);

        if ($elsewhere) {
            app()->call([new SendBackupOffsite($this->source, $path), 'handle']);
        }

        $backup = rescue(fn() => $backups->find($this->source, $this->stamp), null, false);

        if ($backup === null || ($elsewhere && !$backup->inS3())) {
            $progress->finish(false, "Coresmith couldn't send the new backup of {$this->source->name} to your bucket, so {$this->copy->server?->name} can't get it. " . ($this->source->fresh()?->last_offsite_error ?? "Check the bucket in Settings, Team, then delete {$this->copy->name} and try again."));

            return;
        }

        app()->call([new FillNewDatabase($this->copy, $this->source, $this->stamp, $elsewhere ? $backup->key : null, $backup->size, $this->by), 'handle']);
    }

    public function failed(?Throwable $exception): void
    {
        (new RestoreProgress($this->copy, $this->stamp, $this->by))->finish(false, "Making {$this->copy->name} stopped before it finished, so delete it and try again. {$this->source->name} wasn't touched.");
    }
}
