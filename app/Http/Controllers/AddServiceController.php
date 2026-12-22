<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\Service;
use App\Services\Panel\FleetSnapshot;
use App\Services\Panel\ServerChoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class AddServiceController extends Controller
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $team = $this->currentTeam();

        if ($team === null) {
            return to_route('dashboard');
        }

        $this->authorize('create', [Service::class, $team]);

        $choice = ServerChoice::forServices();
        $servers = $choice->ready($request->user(), $team);

        if ($servers->isEmpty() && $servers->currentPage() > 1) {
            return redirect()->to($servers->url($servers->lastPage()));
        }

        if ($servers->total() === 1) {
            return to_route('servers.services.create', $servers->first());
        }

        return Inertia::render('services/ChooseServer', $choice->props($request->user(), $team, $servers, fn(Server $server): string => route('servers.services.create', $server), FleetSnapshot::forRequest($request, $team, $request->user())));
    }
}
