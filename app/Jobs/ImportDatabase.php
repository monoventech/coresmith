<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DatabaseType;
use App\Exceptions\SSHCommandFailedException;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseImport;
use App\Services\Database\DatabaseManager;
use App\Services\Database\DataSource;
use App\Services\Database\PostgresDriver;
use App\Services\Database\RestoreProgress;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

final class ImportDatabase implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 2700;

    /**
     * @param  list<string>  $stop
     */
    public function __construct(
        public readonly ManagedDatabase $database,
        #[\SensitiveParameter] public readonly string $address,
        public readonly string $stamp,
        public readonly array $stop,
        public readonly string $by,
    ) {
        $this->onQueue('provisioning');
    }

    public function handle(SSHConnectionManager $connections, DatabaseImport $import): void
    {
        $database = $this->database;
        $name = (string) $database->name;
        $server = $database->server;
        $source = DataSource::read($database->type, $this->address);
        $progress = new RestoreProgress($database, $this->stamp, $this->by);
        $destination = DatabaseManager::BACKUP_ROOT . "/{$name}/{$name}-{$this->stamp}.{$database->backupExtension()}";

        $progress->step('bringing', ['import' => $source->host]);

        try {
            $data = $import->bring($connections->for($server), $database, $source, $destination);

            if ($data['tables'] === 0) {
                $connections->for($server)->execute('rm -f ' . escapeshellarg($destination), sudo: true);

                throw new RuntimeException('It has no tables.');
            }
        } catch (Throwable $e) {
            $progress->finish(false, "Coresmith couldn't copy the data from {$source->host}, so nothing changed. " . SSHCommandFailedException::reason($e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)));

            return;
        } finally {
            $connections->disconnect($server);
        }

        $added = $database->type === DatabaseType::Postgresql
            ? array_values(array_diff(array_intersect($data['wanted'], PostgresDriver::SAFE_EXTENSIONS), (array) $database->extensions))
            : [];

        if ($added !== []) {
            $database->forceFill(['extensions' => [...array_values((array) $database->extensions), ...$added]])->save();
        }

        $progress->step('bringing', ['import' => $source->host, 'left' => $data['left']]);

        RestoreDatabase::dispatch($database, $this->stamp, null, $data['size'], $this->stop, $this->by, $added);
    }

    public function failed(?Throwable $exception): void
    {
        (new RestoreProgress($this->database, $this->stamp, $this->by))->finish(false, "The import into {$this->database->name} stopped before it finished, so nothing changed. Try again.");
    }
}
