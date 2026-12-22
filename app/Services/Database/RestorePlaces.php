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
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final readonly class RestorePlaces
{
    public function __construct(private TeamAccess $access) {}

    /**
     * @param  list<int>|null  $majors
     * @return list<array{id: string, name: string, reason: string|null}>
     */
    public function for(User $user, ManagedDatabase $database, ?array $majors = null): array
    {
        $home = $database->server;

        if ($home === null) {
            return [];
        }

        $servers = $majors === null || $this->seesWhole($user, $home, $database->type)
            ? Server::query()->where('team_id', $database->team_id)->with(['cloudProvider', 'team'])->orderBy('name')->get()->filter(fn(Server $server): bool => $server->is($home) || $user->can('view', $server))
            : collect([$home]);
        $ids = $servers->map(fn(Server $server): string => (string) $server->getKey());
        $engines = DatabaseEngine::query()->whereIn('server_id', $ids)->where('type', $database->type)->get()->keyBy('server_id');
        $stopped = DatabaseEngine::stoppedOn($ids);
        $replicas = DatabaseReplica::query()->with('server')->whereIn('replica_server_id', $ids)->where('type', $database->type)->get()->keyBy('replica_server_id');
        $holding = ManagedDatabase::query()->whereIn('server_id', $ids)->where('type', $database->type)->distinct()->pluck('server_id')->flip();

        return $servers
            ->map(fn(Server $server): array => [
                'id' => (string) $server->getKey(),
                'name' => (string) $server->name,
                'reason' => $this->away($server, $engines[$server->getKey()] ?? null, $stopped) ?? ($server->is($home) && ($majors === null || $database->type === DatabaseType::Postgresql) ? null : $this->refusal($database, $server, $engines, $replicas[$server->getKey()] ?? null, $majors, $holding->has($server->getKey()))),
            ])
            ->sortBy(fn(array $place): int => match (true) {
                $place['id'] === $home->getKey() => 0,
                $place['reason'] === null => 1,
                default => 2,
            })
            ->values()
            ->all();
    }

    /**
     * @param  list<int>|null  $majors
     */
    public function pick(User $user, ManagedDatabase $database, ?string $id, ?array $majors = null): Server
    {
        $place = collect($this->for($user, $database, $majors))->firstWhere('id', $id ?? (string) $database->server_id);

        if ($place === null) {
            throw ValidationException::withMessages(['on' => 'Pick a server from the list.']);
        }

        $server = Server::query()->findOrFail($place['id']);

        if ($place['reason'] !== null) {
            $engine = DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', $database->type)->first();

            throw ValidationException::withMessages(['on' => "{$place['name']} {$place['reason']}."])->status($this->away($server, $engine, DatabaseEngine::stoppedOn([$server->getKey()])) === null ? 422 : 409);
        }

        return $server;
    }

    public function startOn(Server $home, Server $server, DatabaseType $type, ?int $exact = null): void
    {
        if ($type === DatabaseType::Mysql) {
            DatabaseEngine::startOn($server, $exact ?? ($server->is($home) ? null : MysqlVersions::major($this->version($home, $type))), $type);

            return;
        }

        $wanted = $exact ?? ($server->is($home) ? null : PostgresVersions::major($this->version($home, $type)));

        if ($type === DatabaseType::Postgresql && $wanted !== null) {
            DatabaseEngine::startOn($server, self::starts($server, $wanted, $exact !== null));
        }
    }

    private static function starts(Server $server, int $wanted, bool $exact, ?bool $holdsDatabases = null): ?int
    {
        return collect(PostgresVersions::toStartOn($server, $holdsDatabases))->filter(fn(int $offered): bool => $exact ? $offered === $wanted : $offered >= $wanted)->min();
    }

    private function seesWhole(User $user, Server $home, DatabaseType $type): bool
    {
        return $home->databases()->where('type', $type)->count() === $this->access->databasesOn($user, $home)->where('type', $type)->count();
    }

    /**
     * @param  list<string>  $stopped
     */
    private function away(Server $server, ?DatabaseEngine $engine, array $stopped): ?string
    {
        return match (true) {
            $server->status !== ServerStatus::Active => "isn't ready yet",
            $server->unreachable_since !== null => "isn't answering",
            $server->pending_host_key_fingerprint !== null => 'has a new host key to check on its page',
            CloudTask::refusal($server, '') !== null => 'is being changed at its provider',
            $engine?->changing() === true => "is having its {$engine->name()} changed",
            in_array($engine?->key(), $stopped, true) => "has {$engine->name()} turned off",
            default => null,
        };
    }

    /**
     * @param  Collection<array-key, DatabaseEngine>  $engines
     * @param  list<int>|null  $majors
     */
    private function refusal(ManagedDatabase $database, Server $server, Collection $engines, ?DatabaseReplica $held, ?array $majors, bool $holdsDatabases): ?string
    {
        if ($held !== null) {
            return $held->holding();
        }

        $home = $engines[$database->server_id]->version ?? null;
        $there = $engines[$server->getKey()]->version ?? null;
        $reasons = array_map(fn(?int $major): ?string => $database->type === DatabaseType::Postgresql
            ? $this->postgres($database, $server, $there, $major ?? PostgresVersions::major($home), $major !== null, $holdsDatabases)
            : $this->mysql($database->server, $server, $there, $major), $majors ?? [null]);

        return in_array(null, $reasons, true) ? null : end($reasons);
    }

    private function postgres(ManagedDatabase $database, Server $server, ?string $version, ?int $wanted, bool $exact, bool $holdsDatabases): ?string
    {
        $there = PostgresVersions::major($version);
        $offered = $there === null ? PostgresVersions::toStartOn($server, $holdsDatabases) : [];
        $runs = $there ?? ($wanted === null ? null : self::starts($server, $wanted, $exact, $holdsDatabases));
        $lacks = collect((array) $database->extensions)->first(fn(mixed $name): bool => PostgresExtensions::packaged((string) $name) && !in_array($name, PostgresExtensions::installableWith($server, $runs), true));

        return match (true) {
            $wanted !== null && $offered !== [] && $runs === null => "can't have PostgreSQL {$wanted}, which this needs",
            $wanted !== null && $there !== null && $exact && $there !== $wanted => "has PostgreSQL {$there}, and this needs {$wanted}",
            $wanted !== null && $there !== null && $there < $wanted => "has PostgreSQL {$there}, and this needs {$wanted} or newer",
            $lacks !== null => "can't have " . (PostgresExtensions::about((string) $lacks)['label'] ?? $lacks) . ", which {$database->name} uses",
            default => null,
        };
    }

    private function mysql(Server $home, Server $server, ?string $version, ?int $major): ?string
    {
        [$wanted, $there] = [DatabaseEngine::nameOn($home, DatabaseType::Mysql), DatabaseEngine::nameOn($server, DatabaseType::Mysql)];
        $needs = $major === null ? null : intdiv($major, 100) . '.' . $major % 100;
        $runs = preg_match('/^\d+\.\d+/', (string) $version, $read) === 1 ? $read[0] : null;

        return match (true) {
            $wanted !== $there => "has {$there}, and this needs {$wanted}",
            $major !== null && $runs !== null && !in_array(MysqlVersions::major($version), MysqlVersions::readers($major), true) => "has {$there} {$runs}, and this needs {$needs}",
            $major !== null && $runs === null && MysqlVersions::fromOracle($server) && !MysqlVersions::reachableOn($server, $major) => "can't have {$there} {$needs}, which this needs",
            $needs !== null && $runs === null && [$home->os_name, $home->os_version] !== [$server->os_name, $server->os_version] => "runs another system than {$home->name}, so its {$there} may be another version",
            default => null,
        };
    }

    private function version(Server $server, DatabaseType $type): ?string
    {
        return DatabaseEngine::query()->where('server_id', $server->getKey())->where('type', $type)->value('version');
    }
}
