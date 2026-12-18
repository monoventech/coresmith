<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Enums\DatabaseType;
use App\Enums\DeploymentStatus;
use App\Enums\Edition;
use App\Enums\ServerStatus;
use App\Jobs\CheckDefaultDomain;
use App\Models\Application;
use App\Models\DatabaseReplica;
use App\Models\DatabaseUser;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerFrontDoor;
use App\Models\ServerTunnel;
use App\Models\User;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomains;
use App\Services\Billing\TeamBilling;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Database\DatabaseHandOver;
use App\Services\Links\ServerLinks;
use App\Services\Panel\SmartToggles;
use App\Services\Server\PortAllocator;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final readonly class MoveTargets
{
    public function __construct(private TeamAccess $access, private DefaultDomains $domains, private TeamBilling $billing, private ServerLinks $links) {}

    /**
     * @return list<array{id: string, name: string, usable: bool, reason: string|null, note: string|null}>
     */
    public function for(User $user, Application $application): array
    {
        $team = $application->team;

        if ($team === null) {
            return [];
        }

        $holding = $application->databases()->where('databases.server_id', '!=', $application->server_id)->with('server')->get()->pluck('server')->filter()->unique('id');

        return $this->access->servers($user, $team)
            ->where('status', ServerStatus::Active->value)
            ->whereKeyNot($application->server_id)
            ->orderBy('name')
            ->get()
            ->map(function (Server $server) use ($application, $user, $holding): array {
                $reason = $this->reason($server) ?? $this->clash($application, $server) ?? $holding->map(fn(Server $databases): ?string => $this->links->refusal($user, $databases, $server))->filter()->first();

                return ['id' => (string) $server->getKey(), 'name' => (string) $server->name, 'usable' => $reason === null, 'reason' => $reason, 'note' => $this->note($application, $server)];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function staying(Application $application): array
    {
        return $application->databases()->where('databases.server_id', '!=', $application->server_id)->with('server')->orderBy('name')->get()
            ->groupBy('server_id')
            ->map(fn(Collection $databases): string => $databases->pluck('name')->join(', ', ' and ') . ($databases->count() === 1 ? ' stays' : ' stay')
                . " on {$databases->first()?->server?->name}. {$application->name} keeps using " . ($databases->count() === 1 ? 'it.' : 'them.'))
            ->values()
            ->all();
    }

    public function refusal(Application $application): ?string
    {
        $team = $application->team;
        $moving = $application->activeMove()->with('toServer')->first();

        return match (true) {
            $team?->moving_at !== null => "This team is moving, so {$application->name} can't move to another server until that finishes.",
            Edition::current()->isCloud() && $team !== null && $this->billing->status($team)->readOnly() => "This team is read-only, so {$application->name} can't move.",
            $moving !== null => "{$application->name} is still moving to {$moving->toServer?->name}. Finish or cancel that move first.",
            DatabaseHandOver::switching($application) => "{$application->name} is switching to another database. Move it once that's done.",
            $application->deployments()->whereIn('status', [DeploymentStatus::Pending->value, DeploymentStatus::Running->value])->exists() => "A deploy is running. Move {$application->name} once it finishes.",
            default => null,
        };
    }

    public function liveCommit(Application $application): ?string
    {
        $hash = $application->current_release === null ? null : $application->deployments()
            ->where('server_id', $application->server_id)
            ->where('release', $application->current_release)
            ->where('status', DeploymentStatus::Succeeded->value)
            ->whereNotNull('commit_hash')
            ->latest('id')
            ->value('commit_hash');

        return is_string($hash) ? substr($hash, 0, 7) : null;
    }

    /**
     * @return list<array{host: string, coresmith: bool}>
     */
    public function domains(Application $application): array
    {
        $server = $application->server;
        $tunnel = $server?->tunnel()->where('state', ServerTunnel::OPEN)->first();
        $door = $server?->frontDoor()->where('state', ServerFrontDoor::OPEN)->first();
        $domain = $this->domains->for($application->team);
        $records = $domain !== null && $application->default_domain !== null && DefaultAddress::under($application->default_domain, $domain) && $this->domains->zone($domain) !== null;

        return array_map(fn(string $host): array => [
            'host' => $host,
            'coresmith' => ($records && strcasecmp($host, (string) $application->default_domain) === 0) || $tunnel?->carries($host) === true || $door?->carries($host) === true,
        ], $application->allDomains());
    }

    private function clash(Application $application, Server $server): ?string
    {
        $databases = $application->databases()->where('server_id', $application->server_id)->with('extraUsers')->get()->reject(fn(ManagedDatabase $database): bool => $database->onSharedRedis());
        $held = $databases->reject(fn(ManagedDatabase $database): bool => $database->is_external)->pluck('type')->unique()->map(fn(DatabaseType $type): ?DatabaseReplica => DatabaseReplica::heldBy($server, $type))->filter()->first();

        if ($held !== null) {
            return "{$server->name} {$held->holding()}, so it can't take {$application->name}'s database.";
        }

        $names = $databases->pluck('name')->all();
        $taken = $names === [] ? null : ManagedDatabase::query()->where('server_id', $server->getKey())->whereIn('name', $names)->value('name');

        if ($taken !== null) {
            return "{$server->name} already has a database called {$taken}.";
        }

        $user = $databases->flatMap->extraUsers->pluck('name')->first(fn(string $name): bool => DatabaseUser::takenOn($server, $name));

        return $user === null ? null : "{$server->name} already has a database user called {$user}.";
    }

    private function reason(Server $server): ?string
    {
        return match (true) {
            $server->unreachable_since !== null => "{$server->name} isn't answering over SSH.",
            $server->pending_host_key_fingerprint !== null => "{$server->name} presented a new host key. Check it on its page first.",
            default => CloudTask::refusal($server, 'Move apps here'),
        };
    }

    private function note(Application $application, Server $server): ?string
    {
        $notes = array_filter([$this->addressNote($application, $server), $this->ssrNote($application, $server)]);

        return $notes === [] ? null : implode(' ', $notes);
    }

    private function ssrNote(Application $application, Server $server): ?string
    {
        if ((int) $application->ssr_port !== PortAllocator::SSR_DEFAULT_PORT || !app(SmartToggles::class)->ssrOn($application) || app(SmartToggles::class)->bundledSsr($application)) {
            return null;
        }

        $holder = Application::query()->where('server_id', $server->getKey())->where('ssr_port', PortAllocator::SSR_DEFAULT_PORT)->value('name');

        return $holder === null ? null : "{$holder} already serves Inertia SSR on port " . PortAllocator::SSR_DEFAULT_PORT . " on {$server->name}, so {$application->name}'s SSR server gets another port there. It only starts if it listens on the port in INERTIA_SSR_PORT.";
    }

    private function addressNote(Application $application, Server $server): ?string
    {
        $address = $application->default_domain;
        $domain = $this->domains->for($application->team);

        if ($address === null || $domain === null || !DefaultAddress::under($address, $domain) || $this->domains->zone($domain) !== null) {
            return null;
        }

        $reading = collect((array) (Cache::get(CheckDefaultDomain::cacheKey($application->team))['servers'] ?? []))->firstWhere('id', (string) $server->getKey());

        return is_array($reading) && ($reading['usable'] ?? false) === false
            ? "*.{$domain} doesn't point at {$server->name}, so {$address} stops working there. Give {$application->name} a domain of its own after the move."
            : null;
    }
}
