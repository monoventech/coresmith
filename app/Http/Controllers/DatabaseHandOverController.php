<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseHandOver;
use App\Services\Panel\Formats;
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

        ['now' => $now, 'later' => $later, 'away' => $away] = $handOver->start($request->user(), $database);
        $said = array_filter([
            $now === [] ? null : 'Switching ' . Formats::some($now) . " to {$database->name}.",
            $later === [] ? null : Formats::some($later) . (count($later) === 1 ? ' gets it once it runs' : ' get it once they run') . ' again, since ' . Formats::some($away) . (count($away) === 1 ? " isn't" : " aren't") . ' answering.',
        ]);

        return $said === [] ? back() : back()->with('success', implode(' ', $said));
    }
}
