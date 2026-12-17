<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Deployment\AppSettings;
use App\Services\Panel\Formats;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DatabaseAppsController extends Controller
{
    public function __invoke(Request $request, Server $server, ManagedDatabase $database, AppSettings $settings): RedirectResponse
    {
        $this->authorize('view', $database);
        abort_unless($database->server_id === $server->id, 404);

        $waiting = $database->applications()->with('server')->orderBy('name')->get()
            ->filter(fn(Application $application): bool => $request->user()->can('update', $application) && $settings->waiting($application));

        if ($waiting->isEmpty()) {
            return back();
        }

        return back()->with('success', 'Restarting ' . Formats::some($settings->renewEach($waiting, fallBack: true)) . ' with the new settings.');
    }
}
