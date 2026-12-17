<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\Ability;
use App\Exceptions\BackupNotListed;
use App\Jobs\BackupDatabase;
use App\Models\ManagedDatabase;
use App\Services\Database\Backup;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseCopies;
use App\Services\Database\OffsiteBackups;
use App\Services\Database\RestorePlaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

final class DatabaseBackupApiController extends ApiController
{
    public function index(Request $request, ManagedDatabase $database, DatabaseBackups $backups): JsonResponse
    {
        $this->backedUp($request, $database);
        $listing = $backups->cached($database) ?? $backups->refresh($database);
        $error = $listing->serverError ?? $listing->s3Error;

        if ($listing->backups === [] && $error !== null) {
            return response()->json(['message' => $error], 503);
        }

        $found = new LengthAwarePaginator($listing->backups, count($listing->backups), $this->perPage($request));

        return response()->json([
            'data' => array_map(fn(Backup $backup): array => [
                'id' => $backup->stamp,
                'created_at' => $backup->at->toIso8601String(),
                'bytes' => $backup->size,
                'on_server' => $backup->onServer(),
                'in_s3' => $backup->inS3(),
            ], array_slice($listing->backups, ($found->currentPage() - 1) * $found->perPage(), $found->perPage())),
            'meta' => [...$this->pages($found), 'error' => $error],
        ]);
    }

    public function store(Request $request, ManagedDatabase $database, OffsiteBackups $offsite, CoresmithDatabase $own): JsonResponse
    {
        $this->backedUp($request, $database);
        abort_if($own->holds($database), 422, "{$database->name} is the database Coresmith itself uses, and Coresmith's own backups cover it.");
        $stamp = now()->format('YmdHis');
        $refused = match (true) {
            $database->status !== ManagedDatabase::READY => "{$database->name} isn't ready yet. Try again in a minute.",
            $database->restoring() => "Wait for the restore of {$database->name} to finish, then back up.",
            !Cache::add("database-backup:{$database->getKey()}:{$stamp}", true, 5) => "A backup of {$database->name} started a moment ago. Wait a second, then try again.",
            default => null,
        };

        if ($refused !== null) {
            return response()->json(['message' => $refused], 409);
        }

        BackupDatabase::dispatch($database, $stamp, offsite: $offsite->covers($database));

        return response()->json(['data' => ['id' => $stamp]], 202);
    }

    public function copy(Request $request, ManagedDatabase $database, DatabaseBackups $backups, DatabaseCopies $copies, RestorePlaces $places): JsonResponse
    {
        $this->backedUp($request, $database);
        $user = $request->user();
        abort_unless($user->hasTeamAbility($this->team($request), Ability::CreateDatabase), 403, 'Your role in this team does not allow that, so no token can.');
        abort_unless($user->can('restore', $database), 403, 'You can copy only the databases you added.');
        $stamp = (string) $request->validate(['backup' => ['required', 'string', 'digits:14'], 'server_id' => ['nullable', 'string']], ['backup.*' => "Send the backup's ID from the list of backups."])['backup'];

        try {
            $copy = $copies->make($user, $database, $backups->find($database, $stamp, "No finished backup has that ID. A new backup appears in the list when it's done, so wait for it there and try again."), $places->pick($user, $database, $request->filled('server_id') ? $request->string('server_id')->value() : null));
        } catch (BackupNotListed $e) {
            throw ValidationException::withMessages(['backup' => $e->getMessage()]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['server_id' => $e->errors()['on'] ?? [$e->getMessage()]])->status($e->status);
        }

        return response()->json(['data' => ['id' => $copy->id, 'name' => $copy->name, 'server_id' => $copy->server_id, 'status' => $copy->status]], 202);
    }

    private function backedUp(Request $request, ManagedDatabase $database): void
    {
        $this->seenDatabase($request, $database);
        abort_unless($database->takesBackups(), 422, 'Coresmith backs up PostgreSQL and MySQL databases, not Redis.');
    }
}
