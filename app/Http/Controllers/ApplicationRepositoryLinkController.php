<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Events\FleetChanged;
use App\Jobs\LinkRepository;
use App\Models\Application;
use App\Models\Server;
use App\Models\SourceProvider;
use Illuminate\Http\RedirectResponse;

final class ApplicationRepositoryLinkController extends Controller
{
    public function store(Server $server, Application $application): RedirectResponse
    {
        $this->authorize('update', $application);
        abort_unless($application->server_id === $server->id, 404);

        $connection = $application->sourceProvider;

        abort_unless($connection instanceof SourceProvider && in_array($connection->type, LinkRepository::TYPES, true) && $application->repository_link_error !== null, 404);

        $cleared = Application::query()->whereKey($application->getKey())->whereNotNull('repository_link_error')->update(['repository_link_error' => null]);

        if ($cleared === 1) {
            LinkRepository::dispatch($application->refresh());
            FleetChanged::forApplication($application);
        }

        return back()->with('success', 'Trying again.');
    }
}
