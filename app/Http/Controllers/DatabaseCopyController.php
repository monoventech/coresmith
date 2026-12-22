<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Ability;
use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseCopies;
use App\Services\Database\DeletedDatabases;
use App\Services\Database\RestorePlaces;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DatabaseCopyController extends Controller
{
    public function __invoke(Request $request, Server $server, ManagedDatabase $database, DatabaseBackups $backups, DatabaseCopies $copies, RestorePlaces $places, DeletedDatabases $deleted): RedirectResponse
    {
        abort_if($server->trashed() || ($database->trashed() && !$deleted->mayBringBack($request->user(), $database)), 404);
        $this->authorize('restore', $database);
        abort_unless($request->user()->hasTeamAbility($server->team, Ability::CreateDatabase), 403);
        abort_unless($database->server_id === $server->id && $database->takesBackups() && $database->type !== DatabaseType::Sqlite, 404);

        $on = $places->pick($request->user(), $database, $request->validate(['on' => ['nullable', 'string']])['on'] ?? null);
        $backup = $backups->find($database, (string) $request->validate(['stamp' => ['required', 'string', 'digits:14']])['stamp']);
        $copy = $copies->make($request->user(), $database, $backup, $on);

        return to_route('servers.databases.show', [$on, $copy])->with('success', "Creating {$copy->name}" . ($on->is($server) ? '' : " on {$on->name}") . " from the backup of {$backup->at->format('M j, H:i')}.");
    }
}
