<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\HidingRefused;
use App\Exceptions\RestoreWouldFillDisk;
use App\Exceptions\SSHCommandFailedException;
use App\Models\BackupDestination;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseManager;
use App\Services\Database\OffsiteBackups;
use App\Services\Database\RestoreProgress;
use App\Services\Database\TestCopies\TestCopies;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class FillNewDatabase implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public bool $failOnTimeout = true;

    public int $maxExceptions = 1;

    public int $timeout = 2700;

    public function __construct(
        public readonly ManagedDatabase $database,
        public readonly ManagedDatabase $source,
        public readonly string $stamp,
        public readonly ?string $key,
        public readonly int $size,
        public readonly string $by,
    ) {
        $this->onQueue('provisioning');
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(SSHConnectionManager $connections, DatabaseManager $databases, OffsiteBackups $offsite, TestCopies $copies): void
    {
        $server = $this->database->server;

        if (DatabaseEngine::changingOn($server, $this->database->type) !== null) {
            $this->release(CreateDatabase::ENGINE_WAIT_SECONDS);

            return;
        }

        $asked = (array) $this->database->restore;

        if (isset($asked['began_at'])) {
            $this->failed(null);

            return;
        }

        $this->database->forceFill(['restore' => [...$asked, 'began_at' => now()->toIso8601String()]])->save();

        try {
            app()->call([new CreateDatabase($this->database), 'handle']);
        } catch (Throwable $e) {
            (new CreateDatabase($this->database))->failed($e);
            $this->database->forceFill([
                'restore' => ['copy_of' => $this->source->name, 'state' => 'failed', 'stamp' => $this->stamp, 'step' => null, 'finished_at' => now()->toIso8601String()],
                'creation_error' => $this->database->creation_error ?? "Check {$server->name} is online, then delete this one and restore the backup again.",
            ])->save();

            return;
        }

        $progress = $this->progress();
        $name = (string) $this->database->name;
        $working = DatabaseManager::BACKUP_ROOT . "/{$name}/.restore-{$this->stamp}.sql.gz";

        try {
            $connection = $connections->for($server);
            $progress->step('copying');
            $this->copy($connection, $offsite, $working);
            $databases->assertRoomFor($connection, $this->database, $working);
            $progress->step('restoring');
            $copies->load($connections->for($server), $this->database, $working, $progress);
            $progress->finish(true, null);
        } catch (RestoreWouldFillDisk $full) {
            $progress->finish(false, $full->getMessage());
        } catch (HidingRefused $refused) {
            $progress->finish(false, $copies->reason($refused, $this->database));
        } catch (Throwable $e) {
            $reason = SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e));
            $progress->finish(false, "Coresmith couldn't fill {$name} with the backup from {$progress->when()}, so delete it and try again. {$reason}");
        } finally {
            rescue(fn() => $connections->for($server)->execute('rm -f ' . escapeshellarg($working), sudo: true), report: false);
            $connections->disconnect($server);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->progress()->finish(false, "Filling {$this->database->name} stopped before it finished, so delete it and restore the backup again. {$this->source->name} wasn't touched.");
    }

    private function copy(SSHConnection $connection, OffsiteBackups $offsite, string $working): void
    {
        $connection->execute('mkdir -p ' . escapeshellarg(dirname($working)), sudo: true)->throw();

        if ($this->key === null) {
            $source = DatabaseManager::BACKUP_ROOT . "/{$this->source->name}/{$this->source->name}-{$this->stamp}.sql.gz";
            $connection->execute('cp -p ' . escapeshellarg($source) . ' ' . escapeshellarg($working), sudo: true)->throw();

            return;
        }

        $destination = $this->source->team?->backupDestination;

        if (!$destination instanceof BackupDestination) {
            throw new RuntimeException('The team no longer sends backups to S3.');
        }

        $offsite->fetch($connection, $destination, $this->key, $working, $this->size);
    }

    private function progress(): RestoreProgress
    {
        return new RestoreProgress($this->database, $this->stamp, $this->by);
    }
}
