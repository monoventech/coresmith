<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\BackupDestination;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\Backup;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DeletedDatabases;
use App\Services\Database\OffsiteBackups;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class DatabaseBackupDownloadController extends Controller
{
    public const LARGEST_BYTES = 500 * 1024 ** 2;

    public const BLOCK_BYTES = 8 * 1024 ** 2;

    public const SECONDS = 1200;

    public function __invoke(Request $request, Server $server, ManagedDatabase $database, string $stamp, DatabaseBackups $backups, OffsiteBackups $offsite, SSHConnectionManager $connections): Response
    {
        $this->authorize('viewCredentials', $database);
        abort_unless(!$server->trashed() && $database->server_id === $server->id && $database->takesBackups(), 404);
        abort_if($database->trashed() && !app(DeletedDatabases::class)->mayBringBack($request->user(), $database), 404);

        $backup = $backups->find($database, $stamp);

        $destination = $database->team?->backupDestination;
        $file = "{$database->name}-{$backup->stamp}.{$database->backupExtension()}";

        if ($backup->inS3() && $destination instanceof BackupDestination) {
            $this->record($request, $database, $backup);

            return redirect()->away($offsite->presignedDownload($destination, (string) $backup->key, $file));
        }

        return $this->fromServer($request, $server, $database, $backup, $file, $connections);
    }

    private function fromServer(Request $request, Server $server, ManagedDatabase $database, Backup $backup, string $file, SSHConnectionManager $connections): StreamedResponse|RedirectResponse
    {
        if ($backup->size > self::LARGEST_BYTES) {
            return back()->with('error', "This backup is {$this->size($backup->size)}, and Coresmith passes on up to {$this->size(self::LARGEST_BYTES)}. Copy {$backup->path} from {$server->name} over SSH, or send backups to S3 and download it from there.");
        }

        $turn = Cache::lock('backup-download:' . $database->team_id, self::SECONDS);

        if (!$turn->get()) {
            return back()->with('error', 'Someone on your team is already downloading a backup. Try again when it has finished.');
        }

        try {
            $connection = $connections->for($server)->connect();
        } catch (Throwable) {
            $turn->release();

            return back()->with('error', "Coresmith couldn't reach {$server->name}. Check it's online, then try again.");
        }

        $this->record($request, $database, $backup);

        return response()->streamDownload(function () use ($connection, $connections, $server, $backup, $turn): void {
            try {
                set_time_limit(self::SECONDS);
                $this->send($connection, $backup);
            } finally {
                $connections->disconnect($server);
                $turn->release();
            }
        }, $file, ['Content-Type' => 'application/gzip', 'Content-Length' => (string) $backup->size, 'X-Accel-Buffering' => 'no']);
    }

    private function send(SSHConnection $connection, Backup $backup): void
    {
        $blocks = (int) ceil($backup->size / self::BLOCK_BYTES);

        for ($block = 0; $block < $blocks && connection_aborted() === 0; $block++) {
            echo $connection->execute('dd if=' . escapeshellarg((string) $backup->path) . ' bs=' . self::BLOCK_BYTES . " skip={$block} count=1 2>/dev/null", sudo: true)->throw()->output;

            if (ob_get_level() > 0) {
                ob_flush();
            }

            flush();
        }
    }

    private function record(Request $request, ManagedDatabase $database, Backup $backup): void
    {
        activity()->performedOn($database->subject())->causedBy($request->user())->withProperties(['from' => $backup->stamp, 'database' => $database->name])->log('database_backup_downloaded');
    }

    private function size(int $bytes): string
    {
        return Formats::bytes($bytes);
    }
}
