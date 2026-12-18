<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Links;

use App\Enums\ServerStatus;
use App\Jobs\LinkServers;
use App\Models\Application;
use App\Models\DatabasePool;
use App\Models\DatabaseReplica;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\User;
use App\Services\Database\DatabaseHandOver;
use App\Services\Database\Replica\ReplicaLinks;
use App\Services\Database\Replica\ReplicaReach;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ServerLinks
{
    public function __construct(private readonly ReplicaLinks $replicas, private readonly LinksInUse $use) {}

    public static function across(Application $application, ManagedDatabase $database): bool
    {
        return $application->server_id !== $database->server_id;
    }

    public function refusal(User $user, Server $databases, Server $apps): ?string
    {
        if ($databases->is($apps) || ServerLink::between($databases, $apps) !== null || ($user->can('update', $databases) && $user->can('update', $apps))) {
            return null;
        }

        return "Coresmith has to link {$apps->name} to {$databases->name} first. Ask someone who can change both servers.";
    }

    /**
     * @return Collection<int, Server>
     */
    public function partners(User $user, Server $server, bool $holdsDatabases): Collection
    {
        return Server::query()->where('team_id', $server->team_id)->orderBy('name')->get()
            ->filter(fn(Server $other): bool => ($holdsDatabases ? $this->refusal($user, $server, $other) : $this->refusal($user, $other, $server)) === null)
            ->keyBy('id');
    }

    public function open(Application $application, ManagedDatabase $database): void
    {
        if (!self::across($application, $database)) {
            return;
        }

        LinkServers::dispatch($this->row((string) $database->server_id, (string) $application->server_id));
    }

    /**
     * @return Collection<int, ServerLink>
     */
    public function needed(Application $application): Collection
    {
        $stalled = now()->subMinutes(DatabaseHandOver::STALLED_MINUTES);

        return $application->databases()
            ->where('databases.server_id', '!=', $application->server_id)
            ->where(fn(EloquentBuilder $stays) => $stays->whereNull('application_database.switching_at')->orWhere('application_database.switching_at', '<', $stalled))
            ->get()->unique('server_id')->values()
            ->map(fn(ManagedDatabase $database): ServerLink => $this->row((string) $database->server_id, (string) $application->server_id));
    }

    /**
     * @return Collection<int, ServerLink>
     */
    public function unready(Application $application): Collection
    {
        $ports = $application->databases()->get()->groupBy('server_id')->map(fn(Collection $databases): array => $databases->map(fn(ManagedDatabase $database): int => (int) $database->portForApps())->all());

        return $this->needed($application)->reject(fn(ServerLink $link): bool => $link->state === ServerLink::LINKED && ($link->ports === null || array_diff($ports[$link->database_server_id] ?? [], $link->ports) === []))->values();
    }

    public function bring(Application $application): ?string
    {
        return $this->needed($application)->reduce(fn(?string $refused, ServerLink $link): ?string => $refused ?? $this->join($link));
    }

    public function join(ServerLink $link): ?string
    {
        try {
            (new LinkServers($link))->runNow();
        } catch (LockTimeoutException) {
            return "Coresmith is still working on the links of {$link->appServer?->name} or {$link->databaseServer?->name}. Try again in a few minutes.";
        }

        $link->refresh();

        return $link->state === ServerLink::LINKED ? null : (string) $link->error;
    }

    public function settle(Server $databases, Server $apps): void
    {
        $link = ServerLink::between($databases, $apps);

        if ($link !== null) {
            LinkServers::dispatch($link);
        }
    }

    public function tidy(Application $application): void
    {
        ServerLink::query()->where('app_server_id', $application->server_id)->get()
            ->reject(fn(ServerLink $link): bool => $this->wanted($link))
            ->each(fn(ServerLink $link) => LinkServers::dispatch($link));
    }

    public function sweep(): void
    {
        foreach ($this->pairs()->where('database_servers.status', ServerStatus::Active)->where('app_servers.status', ServerStatus::Active)->distinct()->get(['databases.server_id as database', 'places.server_id as app']) as $pair) {
            $this->row((string) $pair->database, (string) $pair->app);
        }

        foreach ($this->replicas->all() as $pair) {
            $this->row($pair['databases'], $pair['apps']);
        }

        ServerLink::query()
            ->whereDoesntHave('databaseServer', fn(EloquentBuilder $server) => $server->where('status', '!=', ServerStatus::Active))
            ->whereDoesntHave('appServer', fn(EloquentBuilder $server) => $server->where('status', '!=', ServerStatus::Active))
            ->each(fn(ServerLink $link) => LinkServers::dispatch($link));
    }

    public function removal(Server $server): ?string
    {
        $apps = $this->pairs()->where('databases.server_id', $server->getKey())->orderBy('app_servers.name')->value('app_servers.name');

        return $apps === null ? $this->use->removal($server) ?? $this->replicaOn($server) : "Apps on {$apps} use a database on {$server->name}. Connect them to another one first.";
    }

    public function wanted(ServerLink $link): bool
    {
        return $this->pairs()->where('databases.server_id', $link->database_server_id)->where('places.server_id', $link->app_server_id)->exists()
            || $this->replicas->wants((string) $link->database_server_id, (string) $link->app_server_id)
            || $this->use->ports((string) $link->database_server_id, (string) $link->app_server_id) !== [];
    }

    /**
     * @return list<int>
     */
    public function ports(Server $databases, ?Server $apps = null): array
    {
        $used = fn(): Builder => $this->pairs()
            ->where('databases.server_id', $databases->getKey())
            ->when($apps !== null, fn(Builder $query) => $query->where('places.server_id', $apps?->getKey()));
        $pooled = $used()->join('database_pools', 'database_pools.database_id', '=', 'databases.id')->whereIn('database_pools.state', [DatabasePool::ON, DatabasePool::ENDING])->exists();

        return $used()
            ->distinct()
            ->orderBy('databases.port')
            ->pluck('databases.port')
            ->push(
                ...($pooled ? [DatabasePool::PORT] : []),
                ...$this->replicas->ports((string) $databases->getKey(), $apps === null ? null : (string) $apps->getKey()),
                ...$this->use->ports((string) $databases->getKey(), $apps === null ? null : (string) $apps->getKey()),
            )
            ->map(fn(mixed $port): int => (int) $port)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return list<Server>
     */
    public function neighbours(Server $server, ?ServerLink $except = null): array
    {
        return ServerLink::query()->of($server)->whereKeyNot($except?->getKey())->with(['databaseServer', 'appServer'])->get()
            ->map(fn(ServerLink $link): ?Server => $link->database_server_id === $server->getKey() ? $link->appServer : $link->databaseServer)
            ->filter(fn(?Server $other): bool => $other?->link_key !== null)
            ->unique(fn(Server $other): string => (string) $other->getKey())
            ->sortBy(fn(Server $other): string => (string) $other->link_address)
            ->values()
            ->all();
    }

    public function between(Server $databases, Server $apps): ServerLink
    {
        return $this->row((string) $databases->getKey(), (string) $apps->getKey());
    }

    private function replicaOn(Server $server): ?string
    {
        return DatabaseReplica::query()->touching($server)->where('state', '!=', DatabaseReplica::LEFT)->with(['server', 'replicaServer'])->orderBy('id')->get()
            ->map(fn(DatabaseReplica $replica): ?string => $this->keeps($server, $replica))->filter()->first();
    }

    private function keeps(Server $server, DatabaseReplica $replica): ?string
    {
        if (ReplicaReach::gone($replica->replicaServer)) {
            return null;
        }

        $live = $replica->server_id === $server->getKey();
        $bothAway = $replica->server?->unreachable_since !== null && $replica->replicaServer->unreachable_since !== null;

        return match (true) {
            $live && $bothAway => "{$replica->engine()} on {$server->name} has a replica on {$replica->replicaServer->name}, which may have the only copy left. If that server is gone too, remove it first.",
            $live => "{$replica->engine()} on {$server->name} has a replica on {$replica->replicaServer->name}. Switch to it, or remove the replica first.",
            $bothAway => null,
            default => "{$server->name} {$replica->holding()}. Remove the replica first.",
        };
    }

    private function row(string $databases, string $apps): ServerLink
    {
        return ServerLink::query()->firstOrCreate(['database_server_id' => $databases, 'app_server_id' => $apps], ['state' => ServerLink::LINKING]);
    }

    private function pairs(): Builder
    {
        $places = DB::table('applications')->whereNull('deleted_at')->select(['id as application_id', 'server_id'])
            ->union(DB::table('application_moves')->join('applications', 'applications.id', '=', 'application_moves.application_id')->whereNull(['application_moves.finished_at', 'applications.deleted_at'])->select(['application_moves.application_id', 'application_moves.from_server_id as server_id']));

        return DB::table('application_database')
            ->joinSub($places, 'places', 'places.application_id', '=', 'application_database.application_id')
            ->join('databases', 'databases.id', '=', 'application_database.database_id')
            ->join('servers as database_servers', 'database_servers.id', '=', 'databases.server_id')
            ->join('servers as app_servers', 'app_servers.id', '=', 'places.server_id')
            ->whereNull(['application_database.left_at', 'databases.deleted_at', 'database_servers.deleted_at', 'app_servers.deleted_at'])
            ->whereColumn('places.server_id', '!=', 'databases.server_id');
    }
}
