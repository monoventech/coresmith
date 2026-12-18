<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Enums\DatabaseType;
use App\Models\DatabaseReplica;
use App\Services\Database\MysqlDriver;
use App\Services\Database\PostgresDriver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ReplicaLinks
{
    /**
     * @return Collection<int, array{databases: string, apps: string, port: int}>
     */
    public function all(): Collection
    {
        return DatabaseReplica::query()->where('state', '!=', DatabaseReplica::STOPPING)->with('server')->get()->flatMap(function (DatabaseReplica $replica): array {
            $pair = fn(string $databases, string $apps, ?int $port = null): array => ['databases' => $databases, 'apps' => $apps, 'port' => $port ?? ($replica->type === DatabaseType::Postgresql ? PostgresDriver::PORT : MysqlDriver::PORT)];
            $both = [(string) $replica->server_id, (string) $replica->replica_server_id];

            return [
                $pair(...$both),
                $pair(...array_reverse($both)),
                ...($this->streams($replica) ? [$pair($both[0], $both[1], MysqlReplicaScripts::STREAM_PORT)] : []),
                ...array_map(fn(string $apps): array => $pair($both[1], $apps), $this->appServers($replica, $both)),
            ];
        })->values();
    }

    private function streams(DatabaseReplica $replica): bool
    {
        return $replica->type === DatabaseType::Mysql && MysqlDriver::isMariaDb($replica->server?->os_name) && !in_array($replica->state, [DatabaseReplica::FOLLOWING, DatabaseReplica::SWITCHING, DatabaseReplica::LEFT], true);
    }

    public function wants(string $databases, string $apps): bool
    {
        return $this->all()->contains(fn(array $pair): bool => $pair['databases'] === $databases && $pair['apps'] === $apps);
    }

    /**
     * @return list<int>
     */
    public function ports(string $databases, ?string $apps): array
    {
        return $this->all()->filter(fn(array $pair): bool => $pair['databases'] === $databases && ($apps === null || $pair['apps'] === $apps))->pluck('port')->unique()->values()->all();
    }

    /**
     * @param  list<string>  $except
     * @return list<string>
     */
    private function appServers(DatabaseReplica $replica, array $except): array
    {
        return DB::table('application_database')
            ->join('applications', 'applications.id', '=', 'application_database.application_id')
            ->join('databases', 'databases.id', '=', 'application_database.database_id')
            ->where('databases.server_id', $replica->server_id)
            ->where('databases.type', $replica->type->value)
            ->whereNull(['application_database.left_at', 'databases.deleted_at', 'applications.deleted_at'])
            ->whereNotIn('applications.server_id', $except)
            ->distinct()
            ->pluck('applications.server_id')
            ->map(fn(mixed $id): string => (string) $id)
            ->all();
    }
}
