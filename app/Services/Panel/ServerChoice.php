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
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

final class ServerChoice
{
    public const PER_PAGE = 50;

    public function __construct(private readonly TeamAccess $access) {}

    /**
     * @param  'applications'|'services'  $held
     * @return LengthAwarePaginator<int, Server>
     */
    public function ready(User $user, Team $team, string $held): LengthAwarePaginator
    {
        return $this->access->servers($user, $team)
            ->readyForNew()
            ->withCount("{$held} as held_count")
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
    public function props(User $user, Team $team, LengthAwarePaginator $servers, string $noun, Closure $href): array
    {
        $fleet = new FleetSnapshot($team, $user);

        return [
            'servers' => $servers->getCollection()->map(function (Server $server) use ($fleet, $noun, $href): array {
                $count = (int) $server->getAttribute('held_count');

                return [
                    'id' => $server->getKey(),
                    'name' => $server->name,
                    'href' => $href($server),
                    'state' => $fleet->state($server),
                    'meta' => $count . ' ' . Str::plural($noun, $count),
                ];
            })->values()->all(),
            'pages' => Paging::present($servers),
            'can' => ['createServer' => $user->hasTeamAbility($team, Ability::CreateServer)],
        ];
    }
}
