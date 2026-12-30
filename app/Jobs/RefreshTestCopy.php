<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\AppWouldNotStop;
use App\Exceptions\HidingRefused;
use App\Exceptions\RestoreWouldFillDisk;
use App\Exceptions\SSHCommandFailedException;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Notifications\Mail\Rows\RestoreSteps;
use App\Services\Database\AppPause;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseCopies;
use App\Services\Database\DatabaseManager;
use App\Services\Database\OffsiteBackups;
use App\Services\Database\RestoreProgress;
use App\Services\Database\TestCopies\HiddenColumn;
use App\Services\Database\TestCopies\TestCopies;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class RefreshTestCopy implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public bool $failOnTimeout = true;

    public int $tries = 1;

    public int $timeout = 2700;

    /**
     * @param  list<string>  $stop
     * @param  list<array{schema: string|null, table: string, column: string, as: string}>|null  $hides
     */
    public function __construct(public readonly ManagedDatabase $copy, public readonly string $from, public readonly string $stamp, public readonly array $stop, public readonly string $by, public readonly ?array $hides = null)
    {
        $this->onQueue('provisioning');
    }

    public function handle(SSHConnectionManager $connections, DatabaseManager $databases, DatabaseBackups $backups, OffsiteBackups $offsite, TestCopies $copies): void
    {
        $progress = $this->progress();
        $source = $this->copy->testCopySource();
        $name = (string) $this->copy->name;

        if ($source === null) {
            $progress->finish(false, ((array) $this->copy->branch)['of_name'] . " is gone, so {$name} can't be refreshed.");

            return;
        }

        $server = $this->copy->server;
        $elsewhere = !$server?->is($source->server);
        $working = DatabaseManager::BACKUP_ROOT . "/{$name}/.restore-{$this->stamp}.sql.gz";
        $pause = AppPause::of($this->copy->server_id, $this->stop, [(string) $this->copy->getKey()]);

        try {
            if ($this->from === TestCopies::NOW) {
                $progress->step('backing_up');
                $path = app()->call([new BackupDatabase($source, $this->stamp), 'handle']);
                is_string($path) || throw new RuntimeException("Coresmith couldn't back up {$source->name} first, so {$name} wasn't touched. " . ($source->fresh()?->last_backup_error ?? ''));
                $elsewhere && app()->call([new SendBackupOffsite($source, $path), 'handle']);
            }

            $backup = $backups->find($source, $this->stamp);
            $elsewhere && !$backup->inS3() && throw new RuntimeException("The new backup of {$source->name} didn't reach your bucket, so {$server?->name} can't get it. {$name} wasn't touched. " . ($source->fresh()?->last_offsite_error ?? ''));
            $connection = $connections->for($server);
            $progress->step('copying');
            DatabaseCopies::bring($connection, $offsite, $source, $this->stamp, $elsewhere || !$backup->onServer() ? $backup->key : null, $backup->size, $working);
            $databases->assertRoomFor($connection, $this->copy, $working);
            $pause->isEmpty() || $progress->step('stopping');
            $pause->stop();
            $progress->step('restoring');
            $copies->load($connection, $this->copy, $working, $progress, $this->hides === null ? null : array_map(HiddenColumn::from(...), $this->hides));
            $error = null;
        } catch (AppWouldNotStop $e) {
            $progress->end('stopping', RestoreSteps::FAILED);
            $error = $e->getMessage();
        } catch (HidingRefused $refused) {
            $error = $copies->reason($refused, $this->copy);
        } catch (RestoreWouldFillDisk $full) {
            $error = $full->getMessage();
        } catch (Throwable $e) {
            $error = $e instanceof RuntimeException && !$e instanceof SSHCommandFailedException ? trim($e->getMessage()) : "Coresmith couldn't refresh {$name} from {$source->name}. " . SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e));
        } finally {
            rescue(fn() => $connections->for($server)->execute('rm -f ' . escapeshellarg($working), sudo: true), report: false);
        }

        if ($pause->holdsAny()) {
            $progress->step('starting');

            if (!$pause->start()) {
                $progress->end('starting', RestoreSteps::FAILED);
                $error = trim("{$error} " . RestoreDatabase::APP_STAYED_DOWN);
            }
        }

        $pause->release();

        if ($error === null) {
            activity()->performedOn($this->copy)->causedBy(User::query()->find($this->by))->withProperties(['of' => $source->name, 'hides' => count($copies->hides($this->copy))])->log('database_test_refreshed');
        }

        $progress->finish($error === null, $error);
        $connections->disconnect($server);
    }

    public function failed(?Throwable $exception): void
    {
        $stuck = app(TestCopies::class)->abandoned($this->copy);

        $this->progress()->finish(false, $stuck === null
            ? "Refreshing {$this->copy->name} stopped before it finished. Apps that Coresmith stopped for it may still be down, so start them from their pages, then refresh it again."
            : "{$stuck} Apps that Coresmith stopped for it may still be down, so start them from their pages.");
    }

    private function progress(): RestoreProgress
    {
        return new RestoreProgress($this->copy, $this->stamp, $this->by);
    }
}
