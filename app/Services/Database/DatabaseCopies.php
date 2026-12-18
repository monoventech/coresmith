<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Jobs\FillNewDatabase;
use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class DatabaseCopies
{
    public const USER_LENGTH = 32;

    public function __construct(private DatabaseCreator $creator, private RestorePlaces $places) {}

    public static function bring(SSHConnection $connection, OffsiteBackups $offsite, ManagedDatabase $source, string $stamp, ?string $key, int $size, string $working): void
    {
        $connection->execute('mkdir -p ' . escapeshellarg(dirname($working)), sudo: true)->throw();

        if ($key === null) {
            $from = DatabaseManager::BACKUP_ROOT . "/{$source->name}/{$source->name}-{$stamp}.sql.gz";
            $connection->execute('cp -p ' . escapeshellarg($from) . ' ' . escapeshellarg($working), sudo: true)->throw();

            return;
        }

        $destination = $source->team?->backupDestination;

        if (!$destination instanceof BackupDestination) {
            throw new RuntimeException('The team no longer sends backups to S3.');
        }

        $offsite->fetch($connection, $destination, $key, $working, $size);
    }

    public function make(User $user, ManagedDatabase $database, Backup $backup, Server $on): ManagedDatabase
    {
        $server = $database->server;

        if (!$on->is($server) && !$backup->inS3()) {
            throw ValidationException::withMessages(['on' => "This backup is only on {$server->name}, so it can't go to {$on->name}."]);
        }

        $this->places->startOn($server, $on, $database->type);
        $by = (string) $user->getKey();

        $copy = $this->creator->named($on, $database->name . '_copy', $database->type, fn(string $name): ManagedDatabase => ManagedDatabase::create([
            'server_id' => $on->getKey(),
            'team_id' => $server->team_id,
            'project_id' => $database->project_id,
            'type' => $database->type,
            'name' => $name,
            'db_user' => strlen($name) <= self::USER_LENGTH ? $name : 'copy_' . Str::lower(Str::random(12)),
            'host' => $database->host,
            'port' => $database->port,
            'privilege_level' => $database->privilege_level,
            'extensions' => $database->extensions,
            'status' => ManagedDatabase::CREATING,
            'restore' => ['state' => 'running', 'stamp' => $backup->stamp, 'step' => 'queued', 'copy_of' => $database->name, 'of' => (string) $database->getKey(), 'safety' => null, 'error' => null, 'by' => $by, 'started_at' => now()->toIso8601String(), 'finished_at' => null],
        ]));

        $this->creator->keepInSight($copy, $user);
        activity()->performedOn($copy)->causedBy($user)->withProperties(['of' => $database->name, 'from' => $backup->stamp])->log('database_copied');

        FillNewDatabase::dispatch($copy, $database, $backup->stamp, $backup->onServer() && $on->is($server) ? null : $backup->key, $backup->size, $by);

        return $copy;
    }
}
