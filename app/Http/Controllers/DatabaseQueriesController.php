<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\ApplyEngineSettings;
use App\Jobs\ReadQueryStats;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\EngineSettings;
use App\Services\Database\QueryPresenter;
use App\Services\Database\QueryStats;
use App\Services\Panel\AiPresenter;
use App\Services\Server\ServerMemory;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

final class DatabaseQueriesController extends Controller
{
    public function index(Request $request, Server $server, ManagedDatabase $database, QueryStats $stats, QueryPresenter $queries): Response
    {
        $this->authorize('view', $database);
        $this->assertQueries($server, $database);

        $reading = $stats->cached($database);

        if ($reading === null) {
            ReadQueryStats::dispatch($database);
        }

        return Inertia::render('databases/Queries', [
            'server' => ['id' => $server->id, 'name' => $server->name],
            'database' => ['id' => $database->getKey(), 'name' => $database->name, 'type' => $database->type->value, 'is_external' => $database->is_external, 'href' => route('servers.databases.show', [$server, $database])],
            'queries' => $queries->page($request, $server, $database, $reading),
            'can' => ['start_again' => $request->user()->can('configure', $database)],
            'ai' => AiPresenter::button($database->team, route('servers.databases.queries.ai.store', [$server, $database]), $request->user()),
        ]);
    }

    public function turnOn(Request $request, Server $server, ManagedDatabase $database, DatabaseHealth $health, QueryStats $stats, QueryPresenter $queries): RedirectResponse
    {
        $this->authorize('view', $database);
        $this->authorize('update', $server);
        $this->assertQueries($server, $database);
        abort_unless($queries->turnsOn($server, $database), 404);

        $engine = DatabaseEngine::of($server, $database->type);

        if ($engine->changing()) {
            return back()->with('error', "{$engine->name()} is still taking the last change. Try again in a moment.");
        }

        $suggested = EngineSettings::suggested($database->type, ServerMemory::mb($server));
        $engine->ask($health->engine($database) ?? $engine->settings() ?? $suggested, $engine->suggested);
        ApplyEngineSettings::dispatch($engine);
        $stats->forget($database);

        activity()->performedOn($server)->causedBy($request->user())->withProperties(['engine' => $engine->name()])->log('query_stats_turned_on');

        return back()->with('success', "{$engine->name()} restarts, then starts keeping track of its queries.");
    }

    public function startAgain(Request $request, Server $server, ManagedDatabase $database, QueryStats $stats, SSHConnectionManager $connections): RedirectResponse
    {
        $this->authorize('configure', $database);
        $this->assertQueries($server, $database);

        try {
            $connection = $connections->brief($server, QueryStats::READ_SECONDS);

            try {
                $stats->restart($connection, $database);
            } finally {
                $connection->disconnect();
            }
        } catch (RuntimeException) {
            return back()->with('error', "Coresmith couldn't reach {$server->name}, so the numbers are as they were. Try again.");
        }

        activity()->performedOn($database)->causedBy($request->user())->log('query_stats_started_again');

        return back()->with('success', 'Started again. New numbers come in as apps use the database.');
    }

    private function assertQueries(Server $server, ManagedDatabase $database): void
    {
        abort_unless($database->server_id === $server->id && $database->importsData(), 404);
    }
}
