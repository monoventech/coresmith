<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Database\CoresmithDatabase;
use App\Services\Links\LinkAddresses;
use App\Services\Server\OsDetector;

final readonly class ReplicaPlaces
{
    public function __construct(private CoresmithDatabase $own) {}

    public function refusal(Server $server, DatabaseType $type): ?string
    {
        $engine = DatabaseEngine::nameOn($server, $type);

        return match (true) {
            $server->runs_coresmith && $this->own->sharesEngineOnThisMachine($type) => "Coresmith keeps its own data in {$engine} on {$server->name}, and it can't follow a switch to another server.",
            ManagedDatabase::query()->where('server_id', $server->getKey())->where('type', $type)->where('is_external', true)->exists() => "{$engine} on {$server->name} isn't Coresmith's, so Coresmith doesn't change how it runs.",
            default => null,
        };
    }

    /**
     * @return list<array{id: string, name: string, reason: string|null}>
     */
    public function for(User $user, Server $server, DatabaseType $type): array
    {
        return Server::query()->where('team_id', $server->team_id)->whereKeyNot($server->getKey())->orderBy('name')->get()
            ->filter(fn(Server $other): bool => $user->can('view', $other))
            ->map(fn(Server $other): array => ['id' => (string) $other->getKey(), 'name' => (string) $other->name, 'reason' => $this->reason($user, $server, $other, $type)])
            ->sortBy(fn(array $place): int => $place['reason'] === null ? 0 : 1)
            ->values()
            ->all();
    }

    public function reason(User $user, Server $server, Server $other, DatabaseType $type): ?string
    {
        $engine = DatabaseEngine::nameOn($server, $type);
        $held = DatabaseReplica::query()->touching($other)->where('type', $type)->with('server')->first();

        return match (true) {
            $other->status !== ServerStatus::Active => "It isn't ready yet.",
            $other->unreachable_since !== null => "It isn't answering over SSH.",
            $other->pending_host_key_fingerprint !== null => 'It presented a new host key. Check it on its page first.',
            !$user->can('update', $other) => "You can't change it.",
            $held !== null => $held->replica_server_id === $other->getKey() ? "It holds the replica of {$held->server?->name}." : 'It has a replica of its own.',
            ManagedDatabase::query()->where('server_id', $other->getKey())->where('type', $type)->exists() => "It has {$engine} databases of its own.",
            $this->system($server) !== $this->system($other) => "It runs {$this->system($other)}, and {$server->name} runs {$this->system($server)}. Both need the same.",
            $other->runs_coresmith && $this->own->sharesEngineOnThisMachine($type) => "Coresmith keeps its own data in {$engine} there.",
            LinkAddresses::apart($server, $other) => "One of the two has only IPv4 and the other only IPv6, so they can't reach each other.",
            default => CloudTask::refusal($other, 'Keep a replica here'),
        };
    }

    private function system(Server $server): string
    {
        $name = OsDetector::TESTED[$server->os_name][0] ?? ucfirst((string) $server->os_name);
        $version = (string) $server->os_version;

        return trim($name . ' ' . (in_array($server->os_name, ['ubuntu', 'debian'], true) ? $version : strtok($version, '.')));
    }
}
