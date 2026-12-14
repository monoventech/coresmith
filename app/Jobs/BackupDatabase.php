<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DatabaseType;
use App\Exceptions\BackupServerBusy;
use App\Exceptions\BackupWouldFillDisk;
use App\Exceptions\HostKeyChangedException;
use App\Exceptions\SSHCommandFailedException;
use App\Exceptions\SSHCommandTimedOut;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseManager;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

final class BackupDatabase implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 2;

    public int $timeout = 1260;

    public const BUSY_DELAY_SECONDS = 600;

    public function __construct(
        public readonly ManagedDatabase $database,
        public readonly string $timestamp,
        public readonly bool $offsite = false,
    ) {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, DatabaseManager $databases, DatabaseBackups $backups): ?string
    {
        if ($this->database->fresh()?->restoring() !== false) {
            return null;
        }

        $server = $this->database->server;
        $connection = $connections->for($server);

        try {
            $path = $databases->backup($connection, $this->database, $this->timestamp);

            if (!$this->offsite) {
                rescue(fn() => $databases->prune($connection, $this->database, $path), report: false);
            }
        } catch (BackupWouldFillDisk $full) {
            $this->database->forceFill(['last_backup_error' => $full->getMessage()])->save();

            return null;
        } catch (BackupServerBusy $busy) {
            if ($this->attempts() < $this->tries) {
                $this->release(self::BUSY_DELAY_SECONDS);
            } else {
                $this->database->forceFill(['last_backup_error' => $busy->getMessage()])->save();
            }

            return null;
        } finally {
            $connections->disconnect($server);
            $backups->forget($this->database);
        }

        $this->database->forceFill(['last_backup_at' => now(), 'last_backup_error' => null])->save();

        if ($this->offsite && in_array($this->database->type, [DatabaseType::Mysql, DatabaseType::Postgresql], true)) {
            SendBackupOffsite::dispatch($this->database, $path)->onQueue($this->queue ?? 'server-tasks');
        }

        return $path;
    }

    public function failed(Throwable $exception): void
    {
        $name = $this->database->name;
        $output = $exception instanceof SSHCommandFailedException ? trim($exception->output()) : '';
        $error = match (true) {
            $exception instanceof SSHCommandTimedOut => "The last backup of {$name} didn't finish within " . SSHCommandTimedOut::duration($exception->seconds) . ', so Coresmith stopped it. The older backups are still there.',
            $exception instanceof HostKeyChangedException => "The last backup of {$name} didn't run. " . $exception->getMessage(),
            $output !== '' => "The last backup of {$name} failed: {$output}",
            default => "The last backup of {$name} failed. Check that {$this->database->server?->name} is online, then back up again.",
        };

        $this->database->forceFill(['last_backup_error' => Str::limit($error, 497)])->save();
    }
}
