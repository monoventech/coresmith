<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DatabaseType;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\AppConnector;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\DatabaseHandOver;
use App\Services\Deployment\AppSettings;
use App\Services\Panel\Formats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

final class DatabaseAppsController extends Controller
{
    private const SEARCH_LENGTH = 100;

    private const TURN_SECONDS = 30;

    public function index(Request $request, Server $server, ManagedDatabase $database, AppConnector $connector): JsonResponse
    {
        $this->assertConnects($server, $database);

        return response()->json($connector->search($request->user(), $database, mb_substr(trim((string) $request->query('q', '')), 0, self::SEARCH_LENGTH)));
    }

    public function store(Request $request, Server $server, ManagedDatabase $database, AppConnector $connector): RedirectResponse
    {
        $this->assertConnects($server, $database);
        ['app' => $id, 'restart' => $restart] = [...$request->validate(['app' => ['required', 'string'], 'restart' => ['boolean']], ['app.*' => 'Pick an app.']), 'restart' => $request->boolean('restart')];
        $application = Application::query()->where('team_id', $server->team_id)->whereKey($id)->first();

        if ($application === null || !$connector->connectable($request->user(), $application)) {
            throw ValidationException::withMessages(['app' => 'Pick an app from the list.']);
        }

        $turn = Cache::lock("connect-app:{$application->getKey()}", self::TURN_SECONDS);

        if (!$turn->get()) {
            throw ValidationException::withMessages(['app' => "{$application->name} is being connected to a database already. Try again in a minute."]);
        }

        try {
            $refusal = $database->applications()->whereKey($application->getKey())->exists() ? "{$application->name} is connected already." : $connector->refusal($request->user(), $application, $database);
            $refusal === null || throw ValidationException::withMessages(['app' => $refusal]);

            return back()->with('success', $connector->connect($request->user(), $application, $database, $restart));
        } finally {
            $turn->release();
        }
    }

    public function destroy(Request $request, Server $server, ManagedDatabase $database, Application $application, DatabaseConnections $connections): RedirectResponse
    {
        $this->authorize('view', $database);
        $this->authorize('manageEnvironment', $application);
        abort_unless($database->server_id === $server->getKey() && $database->applications()->whereKey($application->getKey())->exists(), 404);

        $busy = match (true) {
            DatabaseHandOver::switching($application) => "{$application->name} is switching databases. Try again in a minute.",
            ApplicationMove::query()->where('application_id', $application->getKey())->whereIn('state', ApplicationMove::BEFORE_CUT_OVER)->exists() => "{$application->name} is moving to another server. Disconnect it once it's there.",
            default => null,
        };

        if ($busy !== null) {
            return back()->with('error', $busy);
        }

        $connections->disconnect($application, $database);

        return back()->with('success', "Disconnected {$application->name}. Its variables stay as they are, so it keeps using {$database->name} until you change them.");
    }

    public function restart(Request $request, Server $server, ManagedDatabase $database, AppSettings $settings): RedirectResponse
    {
        $this->authorize('view', $database);
        abort_unless($database->server_id === $server->id, 404);

        $waiting = $database->applications()->with('server')->orderBy('name')->get()
            ->filter(fn(Application $application): bool => $request->user()->can('update', $application) && $settings->waiting($application));

        return $waiting->isEmpty() ? back() : back()->with('success', 'Restarting ' . Formats::some($settings->renewEach($waiting)->pluck('name')->all()) . ' with the new settings.');
    }

    private function assertConnects(Server $server, ManagedDatabase $database): void
    {
        $this->authorize('viewCredentials', $database);
        abort_unless($database->server_id === $server->getKey() && $database->type !== DatabaseType::Sqlite, 404);
    }
}
