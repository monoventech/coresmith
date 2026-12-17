<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Ability;
use App\Enums\DatabaseType;
use App\Jobs\FillNewDatabase;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseCreator;
use App\Services\Database\RestorePlaces;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DatabaseCopyController extends Controller
{
    public const USER_LENGTH = 32;

    public function __invoke(Request $request, Server $server, ManagedDatabase $database, DatabaseBackups $backups, DatabaseCreator $creator, RestorePlaces $places): RedirectResponse
    {
        $this->authorize('restore', $database);
        abort_unless($request->user()->hasTeamAbility($server->team, Ability::CreateDatabase), 403);
        abort_unless($database->server_id === $server->id && $database->takesBackups() && $database->type !== DatabaseType::Sqlite, 404);

        $on = $places->pick($request->user(), $database, $request->validate(['on' => ['nullable', 'string']])['on'] ?? null);
        $backup = $backups->find($database, (string) $request->validate(['stamp' => ['required', 'string', 'digits:14']])['stamp']);

        if (!$on->is($server) && !$backup->inS3()) {
            throw ValidationException::withMessages(['on' => "This backup is only on {$server->name}, so it can't go to {$on->name}."]);
        }

        $places->startOn($server, $on, $database->type);
        $name = $creator->freeName($on, $database->name . '_copy', $database->type);
        $by = (string) $request->user()->getKey();

        $copy = ManagedDatabase::create([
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
        ]);

        activity()->performedOn($copy)->causedBy($request->user())->withProperties(['of' => $database->name, 'from' => $backup->stamp])->log('database_copied');

        FillNewDatabase::dispatch($copy, $database, $backup->stamp, $backup->onServer() && $on->is($server) ? null : $backup->key, $backup->size, $by);

        return to_route('servers.databases.show', [$on, $copy])->with('success', "Creating {$name}" . ($on->is($server) ? '' : " on {$on->name}") . " from the backup of {$backup->at->format('M j, H:i')}.");
    }
}
