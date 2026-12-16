<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Panel\Formats;
use App\Services\Server\ServerMemory;

final class EnginePresenter
{
    public function __construct(private readonly DatabaseHealth $health) {}

    /**
     * @return array{name: string, since: string|null, error: string|null, can_start: bool}|null
     */
    public function stopped(User $user, Server $server, ManagedDatabase $database): ?array
    {
        $engine = $database->importsData() ? DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', $database->type)->where('trouble', DatabaseEngine::DOWN)->first() : null;

        return $engine === null ? null : [
            'name' => $engine->name(),
            'since' => Formats::when($engine->trouble_since),
            'error' => $engine->start_error,
            'can_start' => $database->tunable() && $user->can('update', $server),
        ];
    }

    /**
     * @return array{name: string, memory_mb: int, max_connections: int, suggested_mb: int, smallest_mb: int, largest_mb: int, step_mb: int, fewest: int, most: int, restarts: bool, changing: bool, error: string|null, can_change: bool}|null
     */
    public function for(User $user, Server $server, ManagedDatabase $database): ?array
    {
        if (!$database->tunable()) {
            return null;
        }

        $engine = DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', $database->type)->first();
        $changing = $engine?->changing() === true;
        $shown = $changing ? $engine->wantedSettings() : $this->health->engine($database) ?? $engine?->settings();

        if ($shown === null) {
            return null;
        }

        $memory = ServerMemory::mb($server);
        $name = DatabaseEngine::nameOn($server, $database->type);

        return [
            'name' => $name,
            'memory_mb' => $shown->memoryMb,
            'max_connections' => $shown->connections,
            'suggested_mb' => EngineSettings::suggested($database->type, $memory)->memoryMb,
            'smallest_mb' => EngineSettings::SMALLEST_MB,
            'largest_mb' => EngineSettings::largest($memory),
            'step_mb' => $database->type === DatabaseType::Mysql ? EngineSettings::MYSQL_STEP_MB : 1,
            'fewest' => EngineSettings::FEWEST,
            'most' => EngineSettings::most($memory),
            'restarts' => $name !== 'MySQL',
            'changing' => $changing,
            'error' => $engine?->error,
            'can_change' => $user->can('update', $server),
        ];
    }
}
