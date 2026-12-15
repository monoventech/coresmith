<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\RedisRole;
use App\Jobs\ApplyRedisSettings;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Services\Database\RedisMemory;
use App\Services\Database\RedisUsage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class RedisSettingsController extends Controller
{
    public function update(Request $request, Server $server, ManagedDatabase $database, RedisUsage $usage): RedirectResponse
    {
        $this->authorize('configure', $database);
        abort_unless($database->server_id === $server->id && $database->ownsRedis(), 404);

        $largest = RedisMemory::largestFor($server);
        $limit = 'Enter a memory limit between ' . RedisMemory::SMALLEST_MB . " and {$largest} MB.";

        $validated = $request->validate([
            'memory_mb' => ['required', 'integer', 'min:' . RedisMemory::SMALLEST_MB, "max:{$largest}"],
            'role' => ['required', 'string', Rule::enum(RedisRole::class)],
        ], [
            'memory_mb.required' => $limit,
            'memory_mb.integer' => $limit,
            'memory_mb.min' => $limit,
            'memory_mb.max' => $limit,
            'role.required' => 'Choose what Redis holds.',
            'role.string' => 'Choose what Redis holds.',
            'role.enum' => 'Choose what Redis holds.',
        ]);

        $role = RedisRole::from($validated['role']);
        $memory = (int) $validated['memory_mb'];

        $previous = ['max_memory_mb' => $database->max_memory_mb, 'redis_role' => $database->redis_role?->value, 'redis_written_at' => $database->redis_written_at?->toIso8601String()];

        $database->forceFill(['max_memory_mb' => $memory, 'redis_role' => $role, 'redis_written_at' => null, 'redis_error' => null])->save();
        $usage->forget($database);

        ApplyRedisSettings::dispatch($database, $previous);

        activity()->performedOn($database)->causedBy($request->user())->withProperties(['memory_mb' => $memory, 'role' => $role->value])->log('redis_settings_changed');

        return back()->with('success', 'Saved. Redis takes the new settings in a moment, without a restart.');
    }
}
