<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\AppWouldNotStop;
use App\Exceptions\NoSqliteFiles;
use App\Exceptions\SSHCommandFailedException;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Notifications\Mail\Rows\RestoreSteps;
use App\Services\Database\AppPause;
use App\Services\Database\Backup;
use App\Services\Database\DatabaseManager;
use App\Services\Database\OffsiteBackups;
use App\Services\Database\RestoreProgress;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class RestoreDatabase implements ShouldQueue
{
    use Queueable;

    public const APP_STAYED_DOWN = "At least one app didn't start again. Start it from its page.";

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 2700;

    /** @var list<string> */
    public array $added = [];

    /**
     * @param  list<string>  $stop
     * @param  list<string>  $added
     */
    public function __construct(
        public readonly ManagedDatabase $database,
        public readonly string $stamp,
        public readonly ?string $key,
        public readonly int $size,
        public readonly array $stop,
        public readonly string $by,
        array $added = [],
    ) {
        $this->added = $added;
        $this->onQueue('provisioning');
    }

    public function handle(SSHConnectionManager $connections, DatabaseManager $databases, OffsiteBackups $offsite): void
    {
        $name = (string) $this->database->name;
        $lock = $this->database->credentialsLock();

        if (!$lock->get()) {
            $this->progress()->finish(false, "Coresmith is still working on {$name}. Try again in a minute.");

            return;
        }

        $server = $this->database->server;
        $folder = DatabaseManager::BACKUP_ROOT . '/' . $name;
        $extension = $this->database->backupExtension();
        $working = "{$folder}/.restore-{$this->stamp}.{$extension}";
        $source = $this->progress()->source();
        $pause = AppPause::of($this->database->server_id, $this->stop, [(string) $this->database->getKey()]);

        try {
            $this->progress()->step('backing_up');
            $safetyStamp = now()->format('YmdHis');
            $safetyStamp = $safetyStamp === $this->stamp ? now()->addSecond()->format('YmdHis') : $safetyStamp;

            try {
                $safety = $databases->backup($connections->for($server), $this->database, $safetyStamp);
            } catch (NoSqliteFiles) {
                $safety = null;
            } catch (Throwable $e) {
                $this->progress()->finish(false, "Coresmith couldn't back up {$name} as it is now, so nothing changed. " . SSHCommandFailedException::reason($this->runtime($e)));

                return;
            }

            $this->progress()->step('copying', ['safety' => $safety === null ? null : $safetyStamp]);

            try {
                $this->copy($connections, $offsite, "{$folder}/{$name}-{$this->stamp}.{$extension}", $working);
            } catch (Throwable $e) {
                $this->progress()->finish(false, "Coresmith couldn't get {$source} ready, so nothing changed. " . SSHCommandFailedException::reason($this->runtime($e)));

                return;
            }

            if (!$pause->isEmpty()) {
                $this->progress()->step('stopping');
            }

            try {
                $pause->stop();
            } catch (AppWouldNotStop $e) {
                $this->progress()->end('stopping', RestoreSteps::FAILED);
                $this->progress()->finish(false, $this->start($pause) ? $e->getMessage() : "{$e->getMessage()} " . self::APP_STAYED_DOWN);

                return;
            }

            $this->progress()->step('restoring');

            try {
                $databases->restore($connections->for($server), $this->database, $working);
            } catch (Throwable $e) {
                $reason = SSHCommandFailedException::reason($this->runtime($e));
                $this->withoutAdded();

                try {
                    if ($safety !== null) {
                        $databases->restore($connections->for($server), $this->database, $safety);
                    }

                    $error = $safety === null
                        ? "Coresmith couldn't restore {$source}. {$reason}"
                        : "Coresmith couldn't restore {$source}, so it put back the copy it took first. {$reason}";
                } catch (Throwable) {
                    $error = "Coresmith couldn't restore {$source}, or put back the copy it took first, so {$name} may be empty. Restore {$safety} on {$server->name} by hand. {$reason}";
                }

                $this->progress()->end('restoring', RestoreSteps::FAILED);
                $this->progress()->finish(false, $this->start($pause) ? $error : "{$error} " . self::APP_STAYED_DOWN);

                return;
            }

            $this->start($pause);
            $this->progress()->finish(true, null);

            if ($safety === null) {
                BackupDatabase::dispatch($this->database->fresh() ?? $this->database, now()->format('YmdHis'), $offsite->covers($this->database));
            }
        } finally {
            $pause->release();
            rescue(fn() => $connections->for($server)->execute('rm -f ' . escapeshellarg($working), sudo: true), report: false);
            $connections->disconnect($server);
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $name = (string) $this->database->name;
        $safety = ((array) $this->database->fresh()?->restore)['safety'] ?? null;
        $copy = is_string($safety) ? ' The copy Coresmith took first is the backup from ' . Backup::at($safety)->format('M j, H:i') . '.' : '';

        $this->progress()->finish(false, "The restore of {$name} stopped before it finished, so {$name} may be empty and apps Coresmith stopped may still be stopped.{$copy}");
    }

    private function copy(SSHConnectionManager $connections, OffsiteBackups $offsite, string $source, string $working): void
    {
        $connection = $connections->for($this->database->server);
        $destination = $this->database->team?->backupDestination;

        if ($this->key === null) {
            $connection->execute('cp -p ' . escapeshellarg($source) . ' ' . escapeshellarg($working), sudo: true)->throw();

            return;
        }

        if (!$destination instanceof BackupDestination) {
            throw new RuntimeException('The team no longer sends backups to S3.');
        }

        $offsite->fetch($connection, $destination, $this->key, $working, $this->size);
    }

    private function withoutAdded(): void
    {
        if ($this->added !== []) {
            $this->database->forceFill(['extensions' => array_values(array_diff((array) $this->database->extensions, $this->added)) ?: null])->save();
        }
    }

    private function start(AppPause $pause): bool
    {
        if (!$pause->holdsAny()) {
            return true;
        }

        $this->progress()->step('starting');
        $all = $pause->start();
        $this->progress()->end('starting', $all ? RestoreSteps::DONE : RestoreSteps::FAILED);

        return $all;
    }

    private function progress(): RestoreProgress
    {
        return new RestoreProgress($this->database, $this->stamp, $this->by);
    }

    private function runtime(Throwable $e): RuntimeException
    {
        return $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e);
    }
}
