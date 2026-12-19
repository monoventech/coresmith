<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Database\Pool\DatabasePools;
use App\Services\Panel\Formats;
use App\Services\Server\ServerMemory;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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
     * @return array{type: string, name: string, current: string, newer: list<int>, note: string|null, labels: array<int, string>, state: string|null, back: bool, step: string|null, to: int|null, from: int|null, error: string|null, when: string|null, kept: int|null, kept_until: string|null, apps: list<array{id: string, name: string, uses: bool, running: bool}>, can_change: bool}|null
     */
    public function version(User $user, Server $server, ManagedDatabase $database): ?array
    {
        $engine = $database->versioned() ? DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', $database->type)->first() : null;

        if ($engine?->version === null) {
            return null;
        }

        $upgrade = (array) $engine->upgrade;
        $state = $engine->upgrading() && !$engine->changing() ? EngineUpgrade::FAILED : ($upgrade['state'] ?? null);
        $at = fn(string $key): ?CarbonImmutable => is_string($upgrade[$key] ?? null) ? CarbonImmutable::parse($upgrade[$key]) : null;
        $mayChange = $user->can('update', $server);
        $newer = EngineUpgraders::newer($engine->type, $server, $engine->version);
        $upgrader = app(EngineUpgraders::class)->for($engine->type);
        $majors = array_filter([...$newer, $upgrade['from'] ?? null, $upgrade['to'] ?? null, $upgrade['kept'] ?? null], is_int(...));

        return [
            'type' => $engine->type->value,
            'name' => $engine->name(),
            'current' => $engine->version,
            'newer' => $newer,
            'note' => $newer === [] && $engine->type === DatabaseType::Mysql ? MysqlVersions::note($server, $engine->version) : null,
            'labels' => array_combine($majors, array_map($upgrader->label(...), $majors)),
            'state' => $state,
            'back' => (bool) ($upgrade['back'] ?? false),
            'step' => $upgrade['step'] ?? null,
            'from' => $upgrade['from'] ?? null,
            'to' => $upgrade['to'] ?? null,
            'error' => $upgrade['error'] ?? null,
            'when' => Formats::when($at('finished_at')),
            'kept' => $upgrade['kept'] ?? null,
            'kept_until' => $at('kept_until')?->format('M j'),
            'apps' => $mayChange ? $this->apps($user, $server, $engine->type) : [],
            'can_change' => $mayChange,
        ];
    }

    /**
     * @return list<array{id: string, name: string, uses: bool, running: bool}>
     */
    private function apps(User $user, Server $server, DatabaseType $type): array
    {
        $users = DB::table('application_database')->whereIn('database_id', ManagedDatabase::query()->where('server_id', $server->getKey())->where('type', $type)->select('id'))->pluck('application_id')->all();

        return Application::query()->near((string) $server->getKey())->with('server')->orderBy('name')->get()->filter(fn(Application $application): bool => app(TeamAccess::class)->canSeeApplication($user, $application))->map(fn(Application $application): array => [
            'id' => (string) $application->getKey(),
            'name' => $application->name . ($application->server_id === $server->getKey() ? '' : " on {$application->server?->name}"),
            'uses' => in_array($application->getKey(), $users, true),
            'running' => $application->power_state === PowerState::Active && $application->current_release !== null,
        ])->values()->all();
    }

    /**
     * @return array{name: string, memory_mb: int, max_connections: int, suggested_mb: int, smallest_mb: int, largest_mb: int, step_mb: int, fewest: int, pooling: bool, most: int, restarts: bool, changing: bool, upgrading: bool, error: string|null, can_change: bool}|null
     */
    public function for(User $user, Server $server, ManagedDatabase $database): ?array
    {
        if (!$database->tunable()) {
            return null;
        }

        $engine = DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', $database->type)->first();
        $changing = $engine?->changing() === true && !$engine->upgrading();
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
            'fewest' => $fewest = DatabasePools::fewestConnections($server, $database->type),
            'pooling' => $fewest > EngineSettings::FEWEST,
            'most' => EngineSettings::most($memory),
            'restarts' => $name !== 'MySQL',
            'changing' => $changing,
            'upgrading' => $engine?->upgrading() === true && $engine->changing(),
            'error' => $engine?->error,
            'can_change' => $user->can('update', $server),
        ];
    }
}
