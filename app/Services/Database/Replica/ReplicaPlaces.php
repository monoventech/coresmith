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
use Illuminate\Database\Eloquent\Builder;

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
        $others = Server::query()->where('team_id', $server->team_id)->whereKeyNot($server->getKey())->with('team')->orderBy('name')->get()
            ->filter(fn(Server $other): bool => $user->can('view', $other));
        $ids = $others->modelKeys();
        $replicas = DatabaseReplica::query()->where('type', $type)->where(fn(Builder $either) => $either->whereIn('server_id', $ids)->orWhereIn('replica_server_id', $ids))->with('server')->get();
        $holding = ManagedDatabase::query()->whereIn('server_id', $ids)->where('type', $type)->distinct()->pluck('server_id')->flip();

        return $others
            ->map(fn(Server $other): array => ['id' => (string) $other->getKey(), 'name' => (string) $other->name, 'reason' => $this->because($user, $server, $other, $type, $replicas->first(fn(DatabaseReplica $replica): bool => in_array($other->getKey(), [$replica->server_id, $replica->replica_server_id], true)), $holding->has($other->getKey()))])
            ->sortBy(fn(array $place): int => $place['reason'] === null ? 0 : 1)
            ->values()
            ->all();
    }

    public function reason(User $user, Server $server, Server $other, DatabaseType $type): ?string
    {
        return $this->because($user, $server, $other, $type, DatabaseReplica::query()->touching($other)->where('type', $type)->with('server')->first(), ManagedDatabase::query()->where('server_id', $other->getKey())->where('type', $type)->exists());
    }

    private function because(User $user, Server $server, Server $other, DatabaseType $type, ?DatabaseReplica $held, bool $holds): ?string
    {
        $engine = DatabaseEngine::nameOn($server, $type);

        return match (true) {
            $other->status !== ServerStatus::Active => "It isn't ready yet.",
            $other->unreachable_since !== null => "It isn't answering over SSH.",
            $other->pending_host_key_fingerprint !== null => 'It presented a new host key. Check it on its page first.',
            !$user->can('update', $other) => "You can't change it.",
            $held?->replica_server_id === $other->getKey() => "It {$held->holding()}.",
            $held !== null => 'It has a replica of its own.',
            $holds => "It has {$engine} databases of its own.",
            $this->system($other) === '' => "Coresmith doesn't know yet which system it runs.",
            $this->system($server) === '' => "Coresmith doesn't know yet which system {$server->name} runs.",
            $this->system($server) !== $this->system($other) => "It runs {$this->system($other)}, and {$server->name} runs {$this->system($server)}. Both need the same.",
            $other->runs_coresmith && $this->own->sharesEngineOnThisMachine($type) => "Coresmith keeps its own data in {$engine} there.",
            LinkAddresses::apart($server, $other) => "One of the two has only IPv4 and the other only IPv6, so they can't reach each other.",
            default => CloudTask::refusal($other, 'Keep a replica here'),
        };
    }

    private function system(Server $server): string
    {
        $name = OsDetector::TESTED[(string) $server->os_name][0] ?? ucfirst((string) $server->os_name);
        $version = (string) $server->os_version;

        return trim($name . ' ' . (in_array($server->os_name, ['ubuntu', 'debian'], true) ? $version : strtok($version, '.')));
    }
}
