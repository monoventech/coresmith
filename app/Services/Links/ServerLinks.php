<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Links;

use App\Jobs\LinkServers;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ServerLinks
{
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

    public function bring(Application $application): ?string
    {
        foreach ($application->databases()->get()->filter(fn(ManagedDatabase $database): bool => self::across($application, $database))->unique('server_id') as $database) {
            $link = $this->row((string) $database->server_id, (string) $application->server_id);
            app()->call([new LinkServers($link), 'handle']);

            if ($link->refresh()->state !== ServerLink::LINKED) {
                return (string) $link->error;
            }
        }

        return null;
    }

    public function settle(Server $databases, Server $apps): void
    {
        $link = ServerLink::between($databases, $apps);

        if ($link !== null) {
            LinkServers::dispatch($link);
        }
    }

    public function sweep(): void
    {
        foreach ($this->pairs()->distinct()->get(['databases.server_id as database', 'places.server_id as app']) as $pair) {
            $this->row((string) $pair->database, (string) $pair->app);
        }

        ServerLink::query()->each(fn(ServerLink $link) => LinkServers::dispatch($link));
    }

    public function wanted(ServerLink $link): bool
    {
        return $this->pairs()->where('databases.server_id', $link->database_server_id)->where('places.server_id', $link->app_server_id)->exists();
    }

    /**
     * @return list<int>
     */
    public function ports(Server $databases, ?Server $apps = null): array
    {
        return $this->pairs()
            ->where('databases.server_id', $databases->getKey())
            ->when($apps !== null, fn(Builder $query) => $query->where('places.server_id', $apps?->getKey()))
            ->distinct()
            ->orderBy('databases.port')
            ->pluck('databases.port')
            ->map(fn(mixed $port): int => (int) $port)
            ->all();
    }

    /**
     * @return list<Server>
     */
    public function neighbours(Server $server): array
    {
        return ServerLink::query()->of($server)->with(['databaseServer', 'appServer'])->get()
            ->map(fn(ServerLink $link): ?Server => $link->database_server_id === $server->getKey() ? $link->appServer : $link->databaseServer)
            ->filter(fn(?Server $other): bool => $other?->link_key !== null)
            ->unique(fn(Server $other): string => (string) $other->getKey())
            ->sortBy(fn(Server $other): string => (string) $other->link_address)
            ->values()
            ->all();
    }

    private function row(string $databases, string $apps): ServerLink
    {
        return ServerLink::query()->firstOrCreate(['database_server_id' => $databases, 'app_server_id' => $apps], ['state' => ServerLink::LINKING]);
    }

    private function pairs(): Builder
    {
        $places = DB::table('applications')->whereNull('deleted_at')->select(['id as application_id', 'server_id'])
            ->union(DB::table('application_moves')->whereNull('finished_at')->select(['application_id', 'from_server_id as server_id']));

        return DB::table('application_database')
            ->joinSub($places, 'places', 'places.application_id', '=', 'application_database.application_id')
            ->join('databases', 'databases.id', '=', 'application_database.database_id')
            ->join('servers as database_servers', 'database_servers.id', '=', 'databases.server_id')
            ->join('servers as app_servers', 'app_servers.id', '=', 'places.server_id')
            ->whereNull(['databases.deleted_at', 'database_servers.deleted_at', 'app_servers.deleted_at'])
            ->whereColumn('places.server_id', '!=', 'databases.server_id');
    }
}
