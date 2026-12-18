<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\HidingRefused;
use App\Exceptions\HistoryRefused;
use App\Exceptions\RestoreWouldFillDisk;
use App\Exceptions\SSHCommandFailedException;
use App\Exceptions\TestCopyStuck;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistoryCopy;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseManager;
use App\Services\Database\History\HistoryBucket;
use App\Services\Database\History\HistoryEngines;
use App\Services\Database\RestoreProgress;
use App\Services\Database\TestCopies\TestCopies;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnectionManager;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class GoBackInTime implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public bool $failOnTimeout = true;

    public int $maxExceptions = 1;

    public int $timeout = 2700;

    public function __construct(
        public readonly ManagedDatabase $database,
        public readonly string $copy,
        public readonly string $stamp,
        public readonly string $by,
    ) {
        $this->onQueue('provisioning');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("database-back:{$this->database->server_id}"))->releaseAfter(15)->expireAfter(2760)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(SSHConnectionManager $connections, DatabaseManager $databases, HistoryEngines $engines, HistoryBucket $bucket, TestCopies $copies): void
    {
        $on = $this->database->server;

        if (DatabaseEngine::changingOn($on, $this->database->type) !== null) {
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
            $this->progress()->finish(false, $this->database->creation_error ?? "Coresmith couldn't create {$this->database->name} on {$on->name}. Check the server is online, then delete this one and try again.");

            return;
        }

        $progress = $this->progress();
        $name = (string) $this->database->name;
        $working = DatabaseManager::BACKUP_ROOT . "/{$name}/.back-{$this->stamp}.sql.gz";

        try {
            $destination = $on->team?->backupDestination ?? throw new HistoryRefused('The team no longer sends backups to S3.');
            $copy = DatabaseHistoryCopy::query()->where('bucket', HistoryBucket::mark($destination))->find($this->copy) ?? throw new HistoryRefused("Coresmith no longer keeps that moment. Delete {$name}, then pick another minute.");
            $moment = $progress->at()->getTimestamp();
            $connection = $connections->for($on);
            $progress->step('rebuilding');
            $connection->execute('mkdir -p ' . escapeshellarg(dirname($working)), sudo: true)->throw();
            $room = trim($connection->execute($databases->room('/var/lib'), sudo: true)->output);

            if ($room !== '' && (int) $room < $copy->roomToRebuild()) {
                throw new HistoryRefused("There isn't room on {$on->name} to rebuild that moment. Coresmith needs " . Formats::bytes($copy->roomToRebuild()) . " free for a while, for a copy of every {$copy->history->engine()} database there. Free some space, then delete this one and try again.");
            }

            $engines->for($this->database->type)->rebuild($connection, Str::lower((string) $this->database->getKey()), $bucket->copyPieces($destination, $copy), $bucket->logUpTo($destination, $copy, $moment), $moment, (int) $copy->major, $this->of(), $working);
            $databases->assertRoomFor($connections->for($on), $this->database, $working);
            $progress->step('restoring');
            $copies->load($connections->for($on), $this->database, $working, $progress);
            $progress->finish(true, null);
        } catch (RestoreWouldFillDisk | HistoryRefused $refused) {
            $progress->finish(false, $refused->getMessage());
        } catch (HidingRefused $refused) {
            $progress->finish(false, $copies->reason($refused, $this->database));
        } catch (TestCopyStuck $stuck) {
            $progress->finish(false, $stuck->getMessage());
        } catch (ConnectionException) {
            $progress->finish(false, "Coresmith couldn't reach the bucket. Check it's online, then delete {$name} and try again.");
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
        $this->progress()->finish(false, app(TestCopies::class)->abandoned($this->database) ?? "Making {$this->database->name} stopped before it finished, so delete it and try again. {$this->of()} wasn't touched.");
    }

    private function of(): string
    {
        return (string) (((array) $this->database->restore)['copy_of'] ?? '');
    }

    private function progress(): RestoreProgress
    {
        return new RestoreProgress($this->database, $this->stamp, $this->by);
    }
}
