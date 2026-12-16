<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\LinkServers;
use App\Models\Server;
use App\Models\ServerLink;
use Illuminate\Http\RedirectResponse;

final class ServerLinkController extends Controller
{
    public function retry(Server $server, ServerLink $serverLink): RedirectResponse
    {
        abort_unless($serverLink->database_server_id === $server->getKey(), 404);
        $this->authorize('update', $server);
        $this->authorize('update', $serverLink->appServer);

        $serverLink->forceFill(['state' => ServerLink::LINKING, 'error' => null])->save();
        LinkServers::dispatch($serverLink);

        return back()->with('success', "Linking {$serverLink->appServer->name} to {$server->name}.");
    }
}
