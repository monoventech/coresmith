<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Ability;
use App\Enums\Edition;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Services\CheckIns\CheckInPresenter;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Panel\ActivityFeed;
use App\Services\Panel\FleetSnapshot;
use App\Services\Teams\RouteKeys;
use App\Services\Teams\TeamAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardController extends Controller
{
    public function __invoke(Request $request, ActivityFeed $feed, DeploymentPhases $phases, CheckInPresenter $checkIns): Response|RedirectResponse
    {
        $user = $request->user();
        $team = $this->currentTeam();

        if ($team === null && Edition::current()->isCloud()) {
            return to_route('start.show');
        }

        if ($team === null) {
            return Inertia::render('Dashboard', [
                'hasTeam' => false,
                'counts' => ['servers' => 0, 'applications' => 0],
                'live' => null,
                'tiles' => [],
                'servers' => [],
                'activity' => [],
                'can' => ['createServer' => false, 'createApplication' => false],
            ]);
        }

        $fleet = FleetSnapshot::forRequest($request, $team, $user);
        $servers = $fleet->servers();
        $shared = $fleet->sharedApplications();
        $applications = $servers->sum(fn(Server $server): int => $server->applications->count()) + $shared->count();
        $attention = $fleet->attention();
        $running = $fleet->running();
        $uptime = $fleet->uptime();
        $busiest = $servers->sortByDesc(fn(Server $server): int => $server->applications->count())->first();

        return Inertia::render('Dashboard', [
            'hasTeam' => true,
            'counts' => ['servers' => $servers->count(), 'applications' => $applications],
            'live' => $this->live($running->first(), $phases),
            'tiles' => [
                [
                    'id' => 'applications',
                    'label' => 'Apps',
                    'value' => (string) $applications,
                    'sub' => 'across ' . $servers->count() . ' ' . ($servers->count() === 1 ? 'server' : 'servers'),
                    'tone' => 'default',
                    'href' => $busiest === null ? route('dashboard') : route('servers.show', $busiest),
                ],
                [
                    'id' => 'deploys',
                    'label' => 'Deploys this week',
                    'value' => (string) $fleet->deploysThisWeek(),
                    'sub' => $running->isEmpty() ? 'none running' : $running->count() . ' running now',
                    'tone' => 'default',
                    'href' => route('deployments.index'),
                    'bars' => $fleet->deploysPerDay(),
                ],
                [
                    'id' => 'attention',
                    'label' => 'Needs attention',
                    'value' => (string) count($attention),
                    'sub' => $attention === [] ? 'all clear' : $attention[0]['subject'] . ' · ' . $attention[0]['summary'],
                    'tone' => $attention === [] ? 'default' : 'warning',
                    'href' => $attention === [] ? route('deployments.index') : $attention[0]['href'],
                ],
                [
                    'id' => 'uptime',
                    'label' => 'Uptime, ' . FleetSnapshot::UPTIME_DAYS . ' days',
                    'value' => $uptime === null ? 'No readings' : preg_replace('/\.?0+$/', '', number_format($uptime, 2)) . '%',
                    'sub' => $uptime === null ? 'collected every minute' : 'fleet-wide',
                    'tone' => 'default',
                    'href' => route('deployments.index'),
                    'strip' => $fleet->uptimeByDay(),
                ],
            ],
            'servers' => $servers->map(fn(Server $server): array => $fleet->card($server))->values(),
            'shared' => $shared->map(fn(Application $application): array => [
                'id' => $application->id,
                'name' => $application->name,
                'server' => $application->server?->name,
                'href' => route('servers.applications.show', [app(RouteKeys::class)->server($application->server_id), $application]),
            ])->values(),
            'check_ins' => $checkIns->fleet($team, $user),
            'narrowed' => !app(TeamAccess::class)->seesEverything($user, $team),
            'activity' => $feed->forTeam($team, viewer: $user),
            'can' => [
                'createServer' => $user->hasTeamAbility($team, Ability::CreateServer),
                'createApplication' => $user->hasTeamAbility($team, Ability::CreateApplication),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function live(?Deployment $deployment, DeploymentPhases $phases): ?array
    {
        if ($deployment === null || $deployment->application === null) {
            return null;
        }

        $application = $deployment->application;

        return [
            'application' => $application->name,
            'server' => (string) $application->server?->name,
            'phase' => $phases->progress($deployment) ?? 'starting',
            'states' => array_column($phases->states($deployment), 'state'),
            'href' => route('servers.applications.deployments.show', [app(RouteKeys::class)->server($application->server_id), $application, $deployment]),
        ];
    }
}
