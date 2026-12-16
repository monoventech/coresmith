<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PoolMode;
use App\Jobs\KeepPool;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\Pool\DatabasePools;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class DatabasePoolController extends Controller
{
    public function __construct(private readonly DatabasePools $pools) {}

    public function store(Request $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $this->allow($server, $database);
        $most = $this->pools->most($database);
        $asked = $request->validate([
            'mode' => ['required', Rule::enum(PoolMode::class)],
            'size' => ['required', 'integer', 'between:' . DatabasePools::FEWEST . ",{$most}"],
        ], ['size.*' => 'Pick a number from ' . DatabasePools::FEWEST . " to {$most}."]);

        if ($database->pool?->state === DatabasePool::STARTING) {
            return back()->with('error', 'Coresmith is still setting up the last change. Try again in a minute.');
        }

        $pool = DatabasePool::query()->updateOrCreate(['database_id' => $database->getKey()], [...$asked, 'state' => DatabasePool::STARTING, 'error' => null, 'ended_at' => null]);
        KeepPool::dispatch($server, $pool);

        return back()->with('success', "Setting up connection pooling for {$database->name}.");
    }

    public function destroy(Request $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $this->allow($server, $database);
        $pool = $database->pool;

        if ($pool === null || $pool->state === DatabasePool::ENDING) {
            return back();
        }

        $used = $pool->state === DatabasePool::ON;
        $this->pools->end($pool);
        KeepPool::dispatch($server);
        activity()->performedOn($database)->causedBy($request->user())->log('database_pool_off');
        $names = $used ? $this->pools->stillUsing($pool)->pluck('name')->all() : [];

        return back()->with('success', $names === [] ? 'Connection pooling is off.' : DatabaseConnections::handedTo($names, 'address'));
    }

    private function allow(Server $server, ManagedDatabase $database): void
    {
        $this->authorize('configure', $database);
        abort_unless($database->server_id === $server->id && $this->pools->belongsOn($database), 404);
    }
}
