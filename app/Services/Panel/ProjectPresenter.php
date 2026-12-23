<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\DeploymentStatus;
use App\Enums\MonitorKind;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\MonitorAlert;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Projects\AppTags;
use App\Services\Teams\RouteKeys;
use App\Services\Teams\TeamAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Gate;

final class ProjectPresenter
{
    public const CARD_APPS = 4;

    public const DEPLOYS = 10;

    public function __construct(private readonly TeamAccess $access) {}

    /**
     * @param  SupportCollection<int, Project>  $projects
     * @return list<array<string, mixed>>
     */
    public function cards(SupportCollection $projects, User $viewer, Team $team): array
    {
        if ($projects->isEmpty()) {
            return [];
        }

        $ids = $projects->pluck('id')->all();
        $applications = fn(): HasMany => $this->access->applications($viewer, $team)->whereIn('project_id', $ids);
        $shown = $applications()->with('server')->orderBy('name')->orderBy('id')->groupLimit(self::CARD_APPS, 'project_id')->get()->groupBy('project_id');
        $counts = $applications()->toBase()->selectRaw('project_id, count(*) as total')->groupBy('project_id')->pluck('total', 'project_id');
        $databases = $this->access->databases($viewer, $team)->whereIn('project_id', $ids)->toBase()->selectRaw('project_id, count(*) as total')->groupBy('project_id')->pluck('total', 'project_id');
        $newest = Project::query()->whereKey($ids)->select('id')->addSelect(['newest' => Deployment::query()
            ->select('id')
            ->whereIn('application_id', $this->access->applications($viewer, $team)->whereColumn('applications.project_id', 'projects.id')->select('applications.id'))
            ->newestFirst()
            ->limit(1)])->pluck('newest', 'id');
        $latest = Deployment::query()->whereKey($newest->filter()->values()->all())->with('application')->get()->keyBy('id');
        $routes = app(RouteKeys::class);
        $routes->warm($latest->map(fn(Deployment $deployment): ?string => $deployment->application?->server_id));

        return $projects->map(function (Project $project) use ($shown, $counts, $databases, $newest, $latest, $routes): array {
            $apps = $shown->get($project->getKey(), new Collection)->take(self::CARD_APPS);
            $count = (int) $counts->get($project->getKey(), 0);
            $newestId = $newest->get($project->getKey());
            $deployment = $newestId === null ? null : $latest->get($newestId);

            return [
                'id' => $project->getKey(),
                'name' => $project->name,
                'href' => route('projects.show', $project),
                'meta' => self::counts($count, (int) $databases->get($project->getKey(), 0)),
                'apps' => $apps->map(fn(Application $application): array => [
                    'id' => $application->getKey(),
                    'name' => $application->name,
                    'tags' => $application->tags,
                    'state' => ApplicationPresenter::state($application, $application->server),
                ])->values()->all(),
                'more' => $count - $apps->count(),
                'latest' => $deployment?->application === null ? null : [
                    'application' => $deployment->application->name,
                    'when' => Formats::when($deployment->started_at ?? $deployment->created_at),
                    'href' => route('servers.applications.deployments.show', [$routes->server($deployment->application->server_id), $deployment->application, $deployment]),
                ],
            ];
        })->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function page(Project $project, User $viewer): array
    {
        $team = $project->team;
        $applications = $this->applications($project, $viewer)->loadMissing(['server.team', 'team']);
        $databases = $this->databases($project, $viewer)->load('server.team');
        $last = $this->lastDeploys($applications);
        $servers = Server::query()->whereIn('id', [...$applications->pluck('server_id'), ...$databases->pluck('server_id')])->with('team')->orderBy('name')->get();
        $fleet = new FleetSnapshot($team, $viewer);
        $fill = Gate::forUser($viewer)->allows('fill', $project);
        $developer = $viewer->roleIn($team) === TeamRole::Developer;
        $stopped = $fleet->stoppedEngines();
        $attention = $this->attention($applications, $databases, $servers, $last, $fleet, $viewer);
        $shares = Gate::forUser($viewer)->allows('shareAccess', $team);

        return [
            'project' => [
                'id' => $project->getKey(),
                'name' => $project->name,
                'meta' => implode(' · ', array_filter([
                    self::counts($applications->count(), $databases->count()),
                    $servers->isEmpty() ? null : 'on ' . $servers->count() . ' ' . ($servers->count() === 1 ? 'server' : 'servers'),
                ])),
                'healthy' => $applications->isNotEmpty() && $attention === [],
            ],
            'attention' => $attention,
            'applications' => $applications->map(fn(Application $application): array => [
                'id' => $application->getKey(),
                'name' => $application->name,
                'tags' => $application->tags,
                'kind' => ApplicationPresenter::kind($application),
                'state' => $last->get($application->getKey())?->status === DeploymentStatus::Running ? ['key' => 'deploying', 'label' => 'Deploying', 'tone' => 'accent'] : ApplicationPresenter::state($application, $application->server),
                'href' => route('servers.applications.show', [app(RouteKeys::class)->server($application->server_id), $application]),
                'server' => $this->where($viewer, $application->server),
                'domain' => self::domainLink($application),
                'last_deploy' => $this->lastDeploy($last->get($application->getKey())),
                'deploy_href' => Gate::forUser($viewer)->allows('deploy', $application) ? route('servers.applications.deploy', [app(RouteKeys::class)->server($application->server_id), $application]) : null,
                'tags_href' => Gate::forUser($viewer)->allows('update', $application) ? route('servers.applications.tags.update', [app(RouteKeys::class)->server($application->server_id), $application]) : null,
                'remove_href' => $fill && (!$developer || $application->addedBy($viewer)) ? route('projects.applications.destroy', [$project, $application]) : null,
            ])->values()->all(),
            'databases' => $databases->map(fn(ManagedDatabase $database): array => [
                'id' => $database->getKey(),
                'name' => $database->name,
                'type' => $database->type->value,
                'down' => $database->standing($stopped) === ManagedDatabase::DOWN,
                'href' => route('servers.databases.show', [app(RouteKeys::class)->server($database->server_id), $database]),
                'server' => $this->where($viewer, $database->server),
                'offsite' => $database->last_offsite_error !== null
                    ? ['label' => 'Offsite backup failing', 'tone' => 'destructive']
                    : ($database->last_offsite_at === null ? null : ['label' => 'Backed up offsite ' . Formats::when($database->last_offsite_at), 'tone' => 'success']),
                'remove_href' => $fill && (!$developer || $database->addedBy($viewer)) ? route('projects.databases.destroy', [$project, $database]) : null,
            ])->values()->all(),
            'deploys' => Deployment::query()
                ->whereIn('application_id', $applications->modelKeys())
                ->with('application.server')
                ->newestFirst()
                ->limit(self::DEPLOYS)
                ->get()
                ->map(fn(Deployment $deployment): array => DeploymentPresenter::row($deployment))
                ->all(),
            'deploys_href' => route('deployments.index', ['project' => $project->handle ?? $project->getKey()]),
            'servers' => $servers->map(fn(Server $server): array => $this->server($fleet, $viewer, $server))->values()->all(),
            'people' => $shares ? $this->people($project) : null,
            'access_href' => $shares ? route('teams.index') : null,
            'add' => $fill && $viewer->can('create', [Application::class, $project->team]) ? $this->addTargets($project, $viewer) : [],
            'can' => [
                'manage' => Gate::forUser($viewer)->allows('manage', $project),
                'fill' => $fill,
            ],
            'shared_part' => !$this->access->seesWholeProject($viewer, $project),
            'adds_stay_private' => $developer,
            'candidates' => $fill ? $this->candidates($project, $viewer) : ['applications' => [], 'databases' => []],
            'tag_suggestions' => AppTags::suggestions($viewer, $team),
        ];
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function choices(User $viewer, ?Team $team): array
    {
        if (!$team instanceof Team) {
            return [];
        }

        return $this->access->projects($viewer, $team)->orderBy('name')->get()
            ->filter(fn(Project $project): bool => Gate::forUser($viewer)->allows('fill', $project))
            ->map(fn(Project $project): array => ['id' => $project->getKey(), 'name' => $project->name])
            ->values()
            ->all();
    }

    /**
     * @return array{label: string, href: string|null}|null
     */
    public function place(User $viewer, Application|ManagedDatabase $subject): ?array
    {
        $project = $subject->project;

        if (!$project instanceof Project) {
            return null;
        }

        return [
            'label' => $project->name,
            'href' => $this->access->canSeeProject($viewer, $project) ? route('projects.show', $project) : null,
        ];
    }

    public static function counts(int $applications, int $databases): string
    {
        return implode(' · ', array_filter([
            $applications . ' ' . ($applications === 1 ? 'app' : 'apps'),
            $databases > 0 ? $databases . ' ' . ($databases === 1 ? 'database' : 'databases') : null,
        ]));
    }

    /**
     * @return Collection<int, Application>
     */
    private function applications(Project $project, User $viewer): Collection
    {
        return $this->access->applications($viewer, $project->team)->where('project_id', $project->getKey())->with('server')->orderBy('name')->get();
    }

    /**
     * @return Collection<int, ManagedDatabase>
     */
    private function databases(Project $project, User $viewer): Collection
    {
        return $this->access->databases($viewer, $project->team)->where('project_id', $project->getKey())->orderBy('name')->get();
    }

    /**
     * @param  Collection<int, Application>  $applications
     * @return Collection<string, Deployment>
     */
    private function lastDeploys(Collection $applications): Collection
    {
        if ($applications->isEmpty()) {
            return new Collection;
        }

        return Deployment::query()
            ->whereIn('id', Deployment::query()->selectRaw('max(id)')->whereIn('application_id', $applications->modelKeys())->groupBy('application_id'))
            ->with(['triggeredBy', 'application'])
            ->get()
            ->keyBy('application_id');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastDeploy(?Deployment $deployment): ?array
    {
        if (!$deployment instanceof Deployment) {
            return null;
        }

        $subject = trim(strtok((string) $deployment->commit_message, "\n") ?: '');

        return [
            'state' => DeploymentPresenter::state($deployment),
            'when' => Formats::when($deployment->started_at ?? $deployment->created_at),
            'full' => Formats::absolute($deployment->started_at ?? $deployment->created_at),
            'commit' => $subject === '' ? null : $subject,
            'by' => $deployment->triggeredBy?->name ?? ($deployment->commit_author === null || $deployment->commit_author === '' ? null : $deployment->commit_author),
            'href' => $deployment->application === null ? null : route('servers.applications.deployments.show', [app(RouteKeys::class)->server($deployment->application->server_id), $deployment->application, $deployment]),
        ];
    }

    /**
     * @param  Collection<int, Application>  $applications
     * @param  Collection<int, ManagedDatabase>  $databases
     * @param  Collection<int, Server>  $servers
     * @param  Collection<string, Deployment>  $last
     * @return list<array{severity: string, subject: string, summary: string, href: string|null}>
     */
    private function attention(Collection $applications, Collection $databases, Collection $servers, Collection $last, FleetSnapshot $fleet, User $viewer): array
    {
        $items = [];
        $down = MonitorAlert::query()->where('kind', MonitorKind::Apps)->whereNotNull('open_key')->whereIn('application_id', $applications->modelKeys())->pluck('application_id')->all();

        foreach ($servers as $server) {
            if (!$this->access->canSeeServer($viewer, $server)) {
                continue;
            }

            $state = $fleet->state($server);

            if (in_array($state['key'], ['host_key', 'failed', 'disconnected', 'unreachable', 'creation_failed', 'destroy_failed'], true)) {
                $items[] = ['severity' => 'critical', 'subject' => $server->name, 'summary' => strtolower($state['label']), 'href' => route('servers.show', $server)];
            }
        }

        foreach ($applications as $application) {
            $deployment = $last->get($application->getKey());
            $page = route('servers.applications.show', [app(RouteKeys::class)->server($application->server_id), $application]);

            if (in_array($application->getKey(), $down, true)) {
                $items[] = ['severity' => 'critical', 'subject' => $application->name, 'summary' => "isn't answering", 'href' => $page];
            } elseif ($deployment?->status === DeploymentStatus::Failed) {
                $items[] = ['severity' => 'warning', 'subject' => $application->name, 'summary' => 'last deploy failed', 'href' => route('servers.applications.deployments.show', [app(RouteKeys::class)->server($application->server_id), $application, $deployment])];
            } elseif ($application->power_state === PowerState::Stopped) {
                $items[] = ['severity' => 'warning', 'subject' => $application->name, 'summary' => 'stopped', 'href' => $page];
            }
        }

        foreach ($databases as $database) {
            $page = route('servers.databases.show', [app(RouteKeys::class)->server($database->server_id), $database]);

            if ($database->standing($fleet->stoppedEngines()) === ManagedDatabase::DOWN) {
                $items[] = ['severity' => 'critical', 'subject' => $database->name, 'summary' => 'not running', 'href' => $page];
            } elseif ($database->last_offsite_error !== null || $database->backupsInTrouble()) {
                $items[] = ['severity' => 'warning', 'subject' => $database->name, 'summary' => $database->last_offsite_error === null ? 'not backed up' : 'offsite backup failing', 'href' => $page];
            }
        }

        usort($items, static fn(array $a, array $b): int => ($a['severity'] === 'critical' ? 0 : 1) <=> ($b['severity'] === 'critical' ? 0 : 1));

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function server(FleetSnapshot $fleet, User $viewer, Server $server): array
    {
        if (!$this->access->canSeeServer($viewer, $server)) {
            return ['id' => $server->getKey(), 'name' => $server->name, 'href' => null, 'state' => null, 'cpu' => null, 'memory' => null, 'disk' => null];
        }

        $metric = $fleet->latestMetric($server);

        return [
            'id' => $server->getKey(),
            'name' => $server->name,
            'href' => route('servers.show', $server),
            'state' => $fleet->state($server),
            'cpu' => $metric === null ? null : (int) round((float) $metric->cpu_percent),
            'memory' => $metric === null ? null : (int) round((float) $metric->memory_percent),
            'disk' => $metric === null ? null : (int) round((float) $metric->disk_percent),
        ];
    }

    /**
     * @return list<array{name: string, role: string, reach: string}>
     */
    private function people(Project $project): array
    {
        $team = $project->team;
        $members = $team->members()->orderBy('name')->get();
        $contents = ['applications' => $project->applications()->pluck('id')->all(), 'databases' => $project->databases()->pluck('id')->all()];
        $this->access->prime($team, $members);

        return $members
            ->filter(fn(User $member): bool => $this->access->canSeeProject($member, $project))
            ->map(fn(User $member): array => [
                'name' => $member->name,
                'role' => (string) TeamRole::tryFrom((string) $member->pivot->role)?->label(),
                'reach' => match (true) {
                    $this->access->seesEverything($member, $team) => 'Sees everything',
                    $project->addedBy($member) => 'Created it',
                    $this->access->seesWholeProject($member, $project, $contents) => 'Shared with them',
                    default => 'Shared in part',
                },
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{name: string, href: string}>
     */
    private function addTargets(Project $project, User $viewer): array
    {
        return $this->access->servers($viewer, $project->team)->orderBy('name')->get()
            ->map(fn(Server $server): array => ['name' => $server->name, 'href' => route('servers.applications.create', [$server, 'project' => $project->handle ?? $project->getKey()])])
            ->values()
            ->all();
    }

    /**
     * @return array{name: string, href: string|null}
     */
    private function where(User $viewer, ?Server $server): array
    {
        return [
            'name' => (string) $server?->name,
            'href' => $server !== null && $this->access->canSeeServer($viewer, $server) ? route('servers.show', $server) : null,
        ];
    }

    /**
     * @return array{label: string, href: string}|null
     */
    private static function domainLink(Application $application): ?array
    {
        $domain = $application->openableDomain();

        return $domain === null ? null : ['label' => $domain, 'href' => 'https://' . $domain];
    }

    /**
     * @return array{applications: list<array{id: string, name: string, where: string}>, databases: list<array{id: string, name: string, where: string}>}
     */
    private function candidates(Project $project, User $viewer): array
    {
        $place = fn(Application|ManagedDatabase $each): array => [
            'id' => $each->getKey(),
            'name' => $each->name,
            'where' => $each->project?->name ?? 'No project',
        ];

        $own = $viewer->roleIn($project->team) === TeamRole::Developer ? $viewer->getKey() : null;
        $outside = fn($query) => $query->where(fn($elsewhere) => $elsewhere->whereNull('project_id')->orWhere('project_id', '!=', $project->getKey()));

        return [
            'applications' => $this->access->applications($viewer, $project->team)->where($outside)->when($own !== null, fn($query) => $query->where('created_by', $own))->with('project')->orderBy('name')->get()->map($place)->values()->all(),
            'databases' => $this->access->databases($viewer, $project->team)->where($outside)->when($own !== null, fn($query) => $query->where('created_by', $own))->with('project')->orderBy('name')->get()->map($place)->values()->all(),
        ];
    }
}
