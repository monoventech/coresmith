<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Database\EngineSettingsRequest;
use App\Jobs\ApplyEngineSettings;
use App\Jobs\StartEngine;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\EngineSettings;
use App\Services\Server\ServerMemory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class DatabaseEngineController extends Controller
{
    public function update(EngineSettingsRequest $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $engine = DatabaseEngine::of($server, $database->type);
        $settings = $request->settings();

        if ($engine->changing()) {
            return back()->withErrors(['memory_mb' => "{$engine->name()} is still taking the last change. Try again in a moment."]);
        }

        $engine->ask($settings, $settings->memoryMb === EngineSettings::suggested($database->type, ServerMemory::mb($server))->memoryMb);
        ApplyEngineSettings::dispatch($engine);

        activity()->performedOn($server)->causedBy($request->user())
            ->withProperties(['engine' => $engine->name(), 'memory_mb' => $settings->memoryMb, 'max_connections' => $settings->connections])
            ->log('engine_settings_changed');

        return back()->with('success', $engine->name() === 'MySQL' ? 'Saved. MySQL takes the new settings in a moment, without a restart.' : "Saved. {$engine->name()} restarts to take the new settings.");
    }

    public function start(Request $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $this->authorize('view', $database);
        $this->authorize('update', $server);
        abort_unless($database->server_id === $server->id && $database->tunable(), 404);

        $engine = DatabaseEngine::of($server, $database->type);
        $engine->forceFill(['start_error' => null])->save();
        StartEngine::dispatch($engine);

        activity()->performedOn($server)->causedBy($request->user())->withProperties(['engine' => $engine->name()])->log('engine_started');

        return back()->with('success', "Starting {$engine->name()}.");
    }
}
