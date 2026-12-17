<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Cloud\Tasks\CloudTask;
use Illuminate\Validation\ValidationException;

final readonly class RestorePlaces
{
    /**
     * @return list<array{id: string, name: string, reason: string|null}>
     */
    public function for(User $user, ManagedDatabase $database, bool $exact = false): array
    {
        $home = $database->server;

        return $home === null ? [] : Server::query()->where('team_id', $database->team_id)->orderBy('name')->get()
            ->filter(fn(Server $server): bool => $server->is($home) || $user->can('view', $server))
            ->map(fn(Server $server): array => ['id' => (string) $server->getKey(), 'name' => (string) $server->name, 'reason' => $this->reason($home, $server, $database->type, $exact)])
            ->sortBy(fn(array $place): int => match (true) {
                $place['id'] === $home->getKey() => 0,
                $place['reason'] === null => 1,
                default => 2,
            })
            ->values()
            ->all();
    }

    public function reason(Server $home, Server $server, DatabaseType $type, bool $exact = false): ?string
    {
        return match (true) {
            $server->status !== ServerStatus::Active => "isn't ready yet",
            $server->unreachable_since !== null => "isn't answering",
            $server->pending_host_key_fingerprint !== null => 'has a new host key to check on its page',
            CloudTask::refusal($server, '') !== null => 'is being changed at its provider',
            $server->is($home) => null,
            $type === DatabaseType::Postgresql => $this->postgres($home, $server, $exact),
            default => $this->mysql($home, $server, $exact),
        };
    }

    public function pick(User $user, ManagedDatabase $database, ?string $id, bool $exact = false): Server
    {
        $home = $database->server;
        $server = $id === null ? $home : Server::query()->where('team_id', $database->team_id)->find($id);

        if ($server === null || !($server->is($home) || $user->can('view', $server))) {
            throw ValidationException::withMessages(['on' => 'Pick a server from the list.']);
        }

        $reason = $this->reason($home, $server, $database->type, $exact);
        $reason === null || throw ValidationException::withMessages(['on' => "{$server->name} {$reason}."]);

        return $server;
    }

    public function startOn(Server $home, Server $server, DatabaseType $type): void
    {
        $wanted = $type === DatabaseType::Postgresql && !$server->is($home) ? $this->major($home) : null;

        if ($wanted !== null) {
            DatabaseEngine::startOn($server, collect(PostgresVersions::toStartOn($server))->filter(fn(int $offered): bool => $offered >= $wanted)->min());
        }
    }

    private function postgres(Server $home, Server $server, bool $exact): ?string
    {
        $held = DatabaseReplica::heldBy($server, DatabaseType::Postgresql);
        [$wanted, $there, $offered] = [$this->major($home), $this->major($server), PostgresVersions::toStartOn($server)];

        return match (true) {
            $held !== null => "holds the replica of {$held->server?->name}",
            $wanted === null => null,
            $offered !== [] => ($exact ? in_array($wanted, $offered, true) : max($offered) >= $wanted) ? null : "can't have PostgreSQL {$wanted}, which this needs",
            $there === null => null,
            $exact && $there !== $wanted => "has PostgreSQL {$there}, and this needs {$wanted}",
            $there < $wanted => "has PostgreSQL {$there}, and this needs {$wanted} or newer",
            default => null,
        };
    }

    private function mysql(Server $home, Server $server, bool $exact): ?string
    {
        [$wanted, $there] = [DatabaseEngine::nameOn($home, DatabaseType::Mysql), DatabaseEngine::nameOn($server, DatabaseType::Mysql)];
        $version = fn(Server $on): ?string => preg_match('/^\d+\.\d+/', (string) $this->version($on, DatabaseType::Mysql), $read) === 1 ? $read[0] : null;

        return match (true) {
            $wanted !== $there => "has {$there}, and this needs {$wanted}",
            $exact && $version($home) !== null && $version($server) !== null && $version($home) !== $version($server) => "has {$there} {$version($server)}, and this needs {$version($home)}",
            $exact && $version($server) === null && [$home->os_name, $home->os_version] !== [$server->os_name, $server->os_version] => "runs another system than {$home->name}, so its {$there} may be another version",
            default => null,
        };
    }

    private function major(Server $server): ?int
    {
        return PostgresVersions::major($this->version($server, DatabaseType::Postgresql));
    }

    private function version(Server $server, DatabaseType $type): ?string
    {
        return DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', $type)->value('version');
    }
}
