<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\HistoryRefused;
use App\Exceptions\RestoreWouldFillDisk;
use App\Exceptions\SSHCommandFailedException;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseManager;
use App\Services\Database\History\HistoryBucket;
use App\Services\Database\History\HistoryServer;
use App\Services\Database\RestoreProgress;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class GoBackInTime implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 2700;

    public function __construct(
        public readonly ManagedDatabase $database,
        public readonly ManagedDatabase $source,
        public readonly DatabaseHistoryCopy $copy,
        public readonly string $stamp,
        public readonly string $by,
    ) {
        $this->onQueue('provisioning');
    }

    public function handle(SSHConnectionManager $connections, DatabaseManager $databases, HistoryServer $server, HistoryBucket $bucket): void
    {
        $on = $this->database->server;

        try {
            app()->call([new CreateDatabase($this->database), 'handle']);
        } catch (Throwable $e) {
            (new CreateDatabase($this->database))->failed($e);
            $this->progress()->finish(false, "Coresmith couldn't create {$this->database->name} on {$on->name}. Check the server is online, then delete this one and try again.");

            return;
        }

        $progress = $this->progress();
        $name = (string) $this->database->name;
        $working = DatabaseManager::BACKUP_ROOT . "/{$name}/.back-{$this->stamp}.sql.gz";

        try {
            $destination = $this->source->team?->backupDestination ?? throw new HistoryRefused('The team no longer sends backups to S3.');
            $moment = $progress->at()->getTimestamp();
            $connection = $connections->for($on);
            $progress->step('rebuilding');
            $connection->execute('mkdir -p ' . escapeshellarg(dirname($working)), sudo: true)->throw();
            $room = trim($connection->execute($databases->room('/var/lib'), sudo: true)->output);

            if ($room !== '' && (int) $room < $this->copy->roomToRebuild()) {
                throw new HistoryRefused("There isn't room on {$on->name} to rebuild that moment. Coresmith needs " . Formats::bytes($this->copy->roomToRebuild()) . ' free for a while, for a copy of every PostgreSQL database there. Free some space, then delete this one and try again.');
            }

            $server->rebuild($connection, $bucket->copyPieces($destination, $this->copy), $bucket->logUpTo($destination, $this->copy, $moment), $moment, (int) $this->copy->major, (string) $this->source->name, $working, $room);
            $databases->assertRoomFor($connections->for($on), $this->database, $working);
            $progress->step('restoring');
            $databases->restore($connections->for($on), $this->database, $working, anotherOwner: true);
            $progress->finish(true, null);
        } catch (RestoreWouldFillDisk | HistoryRefused $refused) {
            $progress->finish(false, $refused->getMessage());
        } catch (Throwable $e) {
            $reason = SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e));
            $progress->finish(false, "Coresmith couldn't make {$name} as it was at {$progress->when()}, so delete it and try again. {$reason}");
        } finally {
            rescue(fn() => $connections->for($on)->execute('rm -f ' . escapeshellarg($working), sudo: true), report: false);
            $connections->disconnect($on);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->progress()->finish(false, "Making {$this->database->name} stopped before it finished, so delete it and try again. {$this->source->name} wasn't touched.");
    }

    private function progress(): RestoreProgress
    {
        return new RestoreProgress($this->database, $this->stamp, $this->by);
    }
}
