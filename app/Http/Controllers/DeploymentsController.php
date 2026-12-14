<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\DeploymentStatus;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Services\Panel\DeploymentPresenter;
use App\Services\Panel\Paging;
use App\Services\Projects\ProjectScope;
use App\Services\Teams\TeamAccess;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DeploymentsController extends Controller
{
    public const PER_PAGE = 50;

    public const FILTERS = [
        'all' => null,
        'running' => DeploymentStatus::Running,
        'deployed' => DeploymentStatus::Succeeded,
        'failed' => DeploymentStatus::Failed,
    ];

    public function index(Request $request): Response|RedirectResponse
    {
        $team = $this->currentTeam();
        $scope = ProjectScope::from($request, $request->user(), $team);

        return $this->page(
            $request,
            fn(): Builder => Deployment::query()
                ->whereIn('application_id', $team === null ? [] : $scope->apply(app(TeamAccess::class)->applications($request->user(), $team))->select('id')),
            fn(array $query): string => route('deployments.index', [...$query, ...$scope->query()]),
            ['scope' => $scope->value(), 'scopes' => ProjectScope::options($request->user(), $team)],
        );
    }

    public function application(Request $request, Server $server, Application $application): Response|RedirectResponse
    {
        $this->authorize('view', $application);
        abort_unless($application->server_id === $server->id, 404);

        return $this->page(
            $request,
            fn(): Builder => Deployment::query()->where('application_id', $application->getKey()),
            fn(array $query): string => route('servers.applications.deployments.index', [$server, $application, ...$query]),
            ['application' => [
                'name' => $application->name,
                'href' => route('servers.applications.show', [$server, $application]),
                'deploy_href' => route('servers.applications.deploy', [$server, $application]),
                'can_deploy' => $request->user()->can('deploy', $application),
            ]],
        );
    }

    /**
     * @param  Closure(): Builder<Deployment>  $base
     * @param  Closure(array<string, string>): string  $href
     * @param  array<string, mixed>  $props
     */
    private function page(Request $request, Closure $base, Closure $href, array $props): Response|RedirectResponse
    {
        $filter = array_key_exists((string) $request->query('status'), self::FILTERS) ? (string) $request->query('status') : 'all';
        $status = self::FILTERS[$filter];

        $deployments = $base()
            ->when($status !== null, fn(Builder $query) => $query->where('status', $status->value))
            ->with('application.server')
            ->orderByRaw('case when status = ? then 0 else 1 end', [DeploymentStatus::Running->value])
            ->newestFirst()
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        if ($deployments->isEmpty() && $deployments->currentPage() > 1) {
            return redirect()->to($deployments->url($deployments->lastPage()));
        }

        return Inertia::render('deployments/Index', [
            'filter' => $filter,
            'filters' => collect(self::FILTERS)->map(fn(?DeploymentStatus $each, string $key): array => [
                'key' => $key,
                'label' => ucfirst($key),
                'count' => $base()->when($each !== null, fn(Builder $query) => $query->where('status', $each->value))->count(),
                'href' => $href($key === 'all' ? [] : ['status' => $key]),
            ])->values(),
            'deployments' => $deployments->getCollection()->map(fn(Deployment $deployment): array => DeploymentPresenter::row($deployment))->values(),
            'pages' => Paging::present($deployments),
            ...$props,
        ]);
    }
}
