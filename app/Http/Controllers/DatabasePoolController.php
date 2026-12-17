<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PoolMode;
use App\Jobs\KeepPool;
use App\Models\Application;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\Pool\DatabasePools;
use App\Services\Database\Pool\PoolServer;
use App\Services\Panel\Formats;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use RuntimeException;

final class DatabasePoolController extends Controller
{
    private const SIGN_IN_SECONDS = 10;

    private const BUSY = 'Coresmith is still setting up the last change. Try again in a minute.';

    public function __construct(private readonly DatabasePools $pools) {}

    public function store(Request $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $this->allow($server, $database);
        $most = $this->pools->most($database);
        $asked = $request->validate([
            'mode' => ['required', Rule::enum(PoolMode::class)],
            'size' => ['required', 'integer', 'between:' . DatabasePools::FEWEST . ",{$most}"],
        ], ['size.*' => 'Pick a number from ' . DatabasePools::FEWEST . " to {$most}."]);

        if ($database->pool?->busy()) {
            return back()->with('error', self::BUSY);
        }

        $before = $database->pool?->only(['state', 'mode', 'size']) ?? [];
        KeepPool::dispatch($server, $this->pools->ask($database, PoolMode::from((string) $asked['mode']), (int) $asked['size']), Arr::only($before, ['mode', 'size']), $request->user());

        return back()->with('success', match ($before['state'] ?? null) {
            DatabasePool::ON => "Saving connection pooling for {$database->name}.",
            DatabasePool::ENDING => "Connection pooling is back on for {$database->name}.",
            default => "Setting up connection pooling for {$database->name}.",
        });
    }

    public function destroy(Request $request, Server $server, ManagedDatabase $database, TeamAccess $access): RedirectResponse
    {
        $this->allow($server, $database);
        $pool = $database->pool;

        if ($pool === null || $pool->state === DatabasePool::ENDING) {
            return back();
        }

        if ($pool->busy()) {
            return back()->with('error', self::BUSY);
        }

        $used = $pool->state === DatabasePool::ON;
        $restarting = $this->pools->end($pool);
        KeepPool::dispatch($server);
        activity()->performedOn($database)->causedBy($request->user())->log('database_pool_off');
        $names = $used ? $restarting->filter(fn(Application $application): bool => $access->canSeeApplication($request->user(), $application))->pluck('name')->values()->all() : [];

        return back()->with('success', $names === [] ? 'Connection pooling is off.' : 'Connection pooling is off. Restarting ' . Formats::some($names) . ' to connect straight to PostgreSQL.');
    }

    public function numbers(Server $server, ManagedDatabase $database, PoolServer $pool, SSHConnectionManager $connections): JsonResponse
    {
        $this->authorize('view', $database);
        abort_unless($database->server_id === $server->id && $database->pool?->state === DatabasePool::ON, 404);
        $connection = $connections->brief($server, self::SIGN_IN_SECONDS);

        try {
            return response()->json(['numbers' => $pool->numbers($connection)[$database->name] ?? ['clients' => 0, 'waiting' => 0, 'busy' => 0, 'open' => 0]]);
        } catch (RuntimeException) {
            return response()->json(['numbers' => null]);
        } finally {
            $connection->disconnect();
        }
    }

    private function allow(Server $server, ManagedDatabase $database): void
    {
        $this->authorize('configure', $database);
        abort_unless($database->server_id === $server->id && $this->pools->belongsOn($database), 404);
    }
}
