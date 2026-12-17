<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseHandOver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DatabaseHandOverController extends Controller
{
    public function __invoke(Request $request, Server $server, ManagedDatabase $database, DatabaseHandOver $handOver): RedirectResponse
    {
        $this->authorize('viewCredentials', $database);
        abort_unless($database->server_id === $server->getKey(), 404);

        $refusal = $handOver->refusal($request->user(), $database);

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        $names = $handOver->move($request->user(), $database)->pluck('name');

        return $names->isEmpty() ? back() : back()->with('success', $names->join(', ', ' and ') . ($names->count() === 1 ? ' uses ' : ' use ') . "{$database->name} now.");
    }
}
