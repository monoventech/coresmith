<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DeletedDatabases;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class DeletedDatabaseController extends Controller
{
    public function destroy(Request $request, Server $server, ManagedDatabase $database, DeletedDatabases $deleted): RedirectResponse
    {
        abort_if($server->trashed() || $database->server_id !== $server->id || !$deleted->open($database), 404);
        $this->authorize('delete', $database);
        $request->validate(['confirm' => ['required', 'string', Rule::in([(string) $database->name])]], ['confirm.*' => "Type {$database->name} exactly to confirm."]);

        $refusal = $deleted->forget($database);

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        return to_route('servers.databases.index', $server)->with('success', "Deleted the backups of {$database->name}.");
    }
}
