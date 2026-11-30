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
use App\Services\Deployment\ReleasePaths;
use App\Services\Panel\Formats;
use App\Services\Panel\Paging;
use App\Services\Panel\ReleasesOverview;
use App\Services\Panel\RollbackHistory;
use App\Services\Projects\ProjectScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;

final class ReleasesController extends Controller
{
    public const PER_PAGE = 20;

    public const PICKS = 20;

    private const SEARCH_LENGTH = 100;

    public function overview(Request $request, ReleasesOverview $overview): Response|RedirectResponse
    {
        $team = $this->currentTeam();
        $scope = ProjectScope::from($request, $request->user(), $team);
        $search = mb_substr(trim((string) $request->query('q', '')), 0, self::SEARCH_LENGTH);
        $listing = $overview->listing($request->user(), $team, $scope, $search);
        $page = Paging::page($request->query('page'));
        $apps = new LengthAwarePaginator(
            array_slice($listing['ids'], ($page - 1) * ReleasesOverview::PER_PAGE, ReleasesOverview::PER_PAGE),
            count($listing['ids']),
            ReleasesOverview::PER_PAGE,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        if ($apps->isEmpty() && $page > 1) {
            return redirect()->to($apps->url($apps->lastPage()));
        }

        return Inertia::render('releases/Overview', [
            'groups' => $overview->groups($apps->items(), $scope),
            'pages' => Paging::present($apps),
            'search' => $search,
            'total' => $listing['total'],
            'scope' => $scope->value(),
            'scopes' => $team === null ? [] : ProjectScope::options($request->user(), $team),
        ]);
    }

    public function index(Request $request, Server $server, Application $application, RollbackHistory $history): Response|RedirectResponse
    {
        $this->authorize('view', $application);
        abort_unless($application->server_id === $server->id, 404);

        $released = fn(): HasMany => $application->deployments()
            ->where(fn(Builder $query) => $query
                ->where('status', DeploymentStatus::Succeeded->value)
                ->when($application->current_release, fn(Builder $query, string $live) => $query->orWhere(fn(Builder $query) => $query
                    ->where('status', DeploymentStatus::Failed->value)
                    ->where('release', $live))))
            ->whereNotNull('release')
            ->latest('finished_at')
            ->latest('id');

        $deployments = $released()->with(['triggeredBy', 'server'])->paginate(self::PER_PAGE)->withQueryString();

        if ($deployments->isEmpty() && $deployments->currentPage() > 1) {
            return redirect()->to($deployments->url($deployments->lastPage()));
        }

        $newest = $released()->where('server_id', $application->server_id)->limit(ReleasePaths::KEEP_RELEASES)->pluck('release');
        $onDisk = $newest->push($application->current_release)->filter()->all();
        $current = $application->current_release ?? $newest->first();
        $rolledBack = $history->rolledBack($application);

        return Inertia::render('releases/Index', [
            'application' => [
                'id' => $application->id,
                'name' => $application->name,
                'server' => $server->name,
                'href' => route('servers.applications.show', [$server, $application]),
                'deploy_href' => route('servers.applications.deploy', [$server, $application]),
                'rollback_href' => route('servers.applications.rollback', [$server, $application]),
                'rolled_back' => $rolledBack ? Formats::release($current) : null,
            ],
            'apps_href' => route('releases.apps'),
            'overview_href' => route('releases.index'),
            'releases' => $deployments->getCollection()->map(fn(Deployment $deployment): array => [
                'id' => $deployment->id,
                'release' => $deployment->release,
                'directory' => 'releases/' . Formats::release($deployment->release),
                'commit' => $deployment->commit_hash === null ? null : substr($deployment->commit_hash, 0, 7),
                'subject' => Formats::subject($deployment->commit_message),
                'author' => $deployment->commit_author ?? $deployment->triggeredBy?->name,
                'tag' => $deployment->tag,
                'signed' => $deployment->tag_signed,
                'branch' => $deployment->branch ?? $application->repository_branch,
                'when' => Formats::when($deployment->finished_at),
                'full' => Formats::absolute($deployment->finished_at),
                'current' => $deployment->release === $current,
                'on_disk' => $deployment->server_id === $application->server_id && in_array($deployment->release, $onDisk, true),
                'built_on' => $deployment->server_id === $application->server_id ? null : $deployment->server?->name,
                'pin' => $deployment->server_id === $application->server_id ? null : $deployment->commit_hash,
            ])->values(),
            'pages' => Paging::present($deployments),
            'rollback' => $request->query('rollback'),
            'can' => ['deploy' => $request->user()->can('deploy', $application)],
        ]);
    }

    public function apps(Request $request, ReleasesOverview $overview): JsonResponse
    {
        $team = $this->currentTeam();
        $search = mb_substr(trim((string) $request->query('q', '')), 0, self::SEARCH_LENGTH);
        $listing = $overview->listing($request->user(), $team, ProjectScope::from($request, $request->user(), $team), $search);

        return response()->json([
            'apps' => $overview->picks(array_slice($listing['ids'], 0, self::PICKS)),
            'total' => count($listing['ids']),
        ]);
    }
}
