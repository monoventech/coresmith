<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\Ability;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Teams\TeamAccess;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

final class ServerChoice
{
    public const PER_PAGE = 50;

    /**
     * @param  Closure(TeamAccess, User, Team): HasMany  $visible
     */
    private function __construct(private readonly string $held, private readonly string $noun, private readonly Closure $visible) {}

    public static function forApps(): self
    {
        return new self('applications', 'app', fn(TeamAccess $access, User $user, Team $team): HasMany => $access->applications($user, $team));
    }

    public static function forServices(): self
    {
        return new self('services', 'service', fn(TeamAccess $access, User $user, Team $team): HasMany => $access->services($user, $team));
    }

    /**
     * @return LengthAwarePaginator<int, Server>
     */
    public function ready(User $user, Team $team): LengthAwarePaginator
    {
        $access = app(TeamAccess::class);
        $visible = ($this->visible)($access, $user, $team)->select('id');

        return $access->servers($user, $team)
            ->readyForNew()
            ->withCount(["{$this->held} as held_count" => fn(Builder $held) => $held->whereIn($held->qualifyColumn('id'), $visible)])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
    }

    /**
     * @param  LengthAwarePaginator<int, Server>  $servers
     * @param  Closure(Server): string  $href
     * @return array{servers: list<array<string, mixed>>, pages: array<string, mixed>, can: array{createServer: bool}}
     */
    public function props(User $user, Team $team, LengthAwarePaginator $servers, Closure $href, ?FleetSnapshot $fleet = null): array
    {
        $fleet ??= new FleetSnapshot($team, $user);

        return [
            'servers' => $servers->getCollection()->map(function (Server $server) use ($fleet, $href): array {
                $count = (int) $server->getAttribute('held_count');

                return [
                    'id' => $server->getKey(),
                    'name' => $server->name,
                    'href' => $href($server),
                    'state' => $fleet->state($server),
                    'meta' => $count . ' ' . Str::plural($this->noun, $count),
                ];
            })->values()->all(),
            'pages' => Paging::present($servers),
            'can' => ['createServer' => $user->hasTeamAbility($team, Ability::CreateServer)],
        ];
    }
}
