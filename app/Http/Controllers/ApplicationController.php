<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\AppSize;
use App\Enums\DeploymentStatus;
use App\Enums\MonitorKind;
use App\Enums\PowerState;
use App\Enums\ServerStatus;
use App\Exceptions\PortExhaustedException;
use App\Http\Requests\Application\StoreApplicationRequest;
use App\Http\Requests\Application\UpdateApplicationRequest;
use App\Http\Responses\BackAfterRename;
use App\Jobs\CheckCertificates;
use App\Jobs\ClearMovedApplication;
use App\Jobs\DetachApplication;
use App\Jobs\LinkRepository;
use App\Jobs\ReservePortBlock;
use App\Jobs\SyncApplicationRoute;
use App\Jobs\UnlinkRepository;
use App\Models\Application;
use App\Models\ApplicationBucket;
use App\Models\ApplicationMove;
use App\Models\DatabaseEngine;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\MonitorAlert;
use App\Models\Project;
use App\Models\Server;
use App\Models\SourceProvider;
use App\Models\SqliteDatabase;
use App\Models\User;
use App\Services\Address\AppAddressNames;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomains;
use App\Services\Address\DomainRouting;
use App\Services\Address\DomainTwins;
use App\Services\Billing\SubscriptionCheck;
use App\Services\Cron\CronRunLine;
use App\Services\Database\AppDatabaseChoice;
use App\Services\Database\DjangoSqlite;
use App\Services\Database\ExpectedDatabases;
use App\Services\Database\RailsDatabases;
use App\Services\Deployment\AppSettings;
use App\Services\Deployment\CrontabBuilder;
use App\Services\Deployment\DependencyReuse;
use App\Services\Deployment\DeployScript;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Deployment\StartingEnvironment;
use App\Services\Detection\LaravelSchedule;
use App\Services\Detection\RepositoryAccess;
use App\Services\Git\DeployKeyManager;
use App\Services\Git\Repository;
use App\Services\Monitors\AppUptime;
use App\Services\Moves\Servers\AppMovePresenter;
use App\Services\Moves\Servers\MoveSnapshot;
use App\Services\Network\ServerAddresses;
use App\Services\Panel\AddAppForm;
use App\Services\Panel\AiPresenter;
use App\Services\Panel\ApplicationPresenter;
use App\Services\Panel\AppProcesses;
use App\Services\Panel\AppRuntimes;
use App\Services\Panel\CronJobs;
use App\Services\Panel\DeploymentPresenter;
use App\Services\Panel\Formats;
use App\Services\Panel\ProjectPresenter;
use App\Services\Panel\RollbackHistory;
use App\Services\Panel\SmartToggles;
use App\Services\Php\PhpLimitsCard;
use App\Services\Projects\AppTags;
use App\Services\Runtime\Catalog;
use App\Services\Runtime\FrameworkVersion;
use App\Services\Runtime\ResolvedRuntime;
use App\Services\Runtime\RuntimeDetector;
use App\Services\Runtime\RuntimeLifecycle;
use App\Services\Runtime\Stack;
use App\Services\Server\CertificateCheck;
use App\Services\Server\PortAllocator;
use App\Services\SlugGenerator;
use App\Services\SSH\HostKeyFingerprint;
use App\Services\Teams\TeamAccess;
use App\Stacks\GoFrameworks;
use App\Stacks\GoTooling;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

final class ApplicationController extends Controller
{
    public const SECRET_KEYS = '/(PASSWORD|SECRET|TOKEN|KEY|DSN|PRIVATE)/i';

    public function create(Request $request, Server $server, ProjectPresenter $projects, AddAppForm $form): Response
    {
        $this->authorize('view', $server);
        $this->authorize('create', [Application::class, $server->team]);

        $choices = $projects->choices($request->user(), $server->team);
        $wanted = $request->query('project');
        $chosen = is_string($wanted) && $wanted !== ''
            ? Project::query()->where('team_id', $server->team_id)->where(fn($match) => $match->where('handle', $wanted)->orWhere('id', strtolower($wanted)))->value('id')
            : null;

        $ai = AiPresenter::button($server->team, route('servers.repository-stack.ai.store', $server), $request->user());

        return Inertia::render('applications/Create', [
            ...$form->props($request->user(), $server),
            'projects' => $choices,
            'project' => collect($choices)->firstWhere('id', $chosen)['id'] ?? null,
            'tag_suggestions' => AppTags::suggestions($request->user(), $server->team),
            'databases' => $form->databases($request->user(), $server),
            'ai_suggest' => $ai['href'],
            'ai_off' => $ai['off'],
            'ai_upgrade' => $ai['upgrade'],
        ]);
    }

    public function store(
        StoreApplicationRequest $request,
        Server $server,
        SlugGenerator $slugs,
        PortAllocator $ports,
        SubscriptionCheck $subscriptions,
        TeamAccess $access,
    ): RedirectResponse {
        $subscriptions->confirm($server->team);

        $slug = $slugs->fromName($request->string('name')->value(), $server);

        $runtime = $request->runtime();
        $pin = $request->runtimePin();

        $connection = $request->githubConnection();
        $repository = $request->githubRepository();
        $oauth = $request->oauthConnection();
        $picked = $request->oauthRepository();
        $checked = $request->checkedRead();
        $type = ApplicationType::tryFrom($request->string('type')->value());
        $initial = app(StartingEnvironment::class)->variables($checked?->facts, $type, $request->input('framework'), $request->validated('domain'), $request->string('name')->value());
        $framework = $checked?->facts === null ? null : app(FrameworkVersion::class)->detect(new Application(['type' => $type, 'framework' => $request->input('framework')]), $checked->facts);

        $attributes = [
            ...$request->safe()->except(['runtime_version', 'acknowledge_eol', 'source_provider_id', 'repository_id', 'detection', 'database', 'redis', 'redirect_twin']),
            ...($connection === null || $repository === null ? [] : [
                'repository_url' => 'https://github.com/' . $repository['full_name'] . '.git',
                'repository_provider' => 'github',
                'source_provider_id' => $connection->getKey(),
                'repository_id' => $repository['id'],
            ]),
            ...($oauth === null || $picked === null ? [] : [
                'repository_url' => $picked['ssh_url'],
                'repository_provider' => $oauth->type->value,
                'source_provider_id' => $oauth->getKey(),
                'repository_id' => $picked['id'],
            ]),
            'runtime_pins' => $pin === null ? null : [$runtime => $pin],
            'env_variables' => $initial === [] ? null : app(EnvironmentFile::class)->render($initial),
            'stack' => array_filter([
                'framework' => $framework,
                'databases' => $type === ApplicationType::Ruby ? RailsDatabases::fromFacts($checked?->facts)?->toArray() : null,
                'sqlite_file' => $type === ApplicationType::Python && strtolower((string) $request->input('framework')) === 'django' ? DjangoSqlite::file($checked?->facts) : null,
            ]) ?: null,
            'repository_checked_at' => $checked === null ? null : now(),
            'repository_check_pending' => $request->hasRepository() && $checked === null,
            'server_id' => $server->id,
            'team_id' => $server->team_id,
            'slug' => $slug,
            'system_user' => $slugs->systemUser($slug),
            'status' => ApplicationStatus::Pending,
            'quick_deploy' => $request->hasRepository(),
            'default_domain_off' => filled($request->validated('domain')),
            'twins_off' => filled($request->validated('domain')) && $request->has('redirect_twin') && !$request->boolean('redirect_twin') ? [$request->validated('domain')] : null,
        ];

        try {
            $application = $ports->lock($server)->block(PortAllocator::LOCK_SECONDS, fn(): Application => Application::create([...$attributes, 'base_port' => $ports->allocate($server)]));
        } catch (PortExhaustedException $exhausted) {
            return back()->withInput()->with('error', $exhausted->getMessage());
        } catch (LockTimeoutException) {
            return back()->withInput()->with('error', PortAllocator::busy($server));
        }

        activity()->performedOn($application)->log('application_created');

        $given = rescue(fn(): ?string => app(DefaultAddress::class)->ensure($application), null, report: true);

        if ($given !== null && blank($request->validated('domain'))) {
            $initial = app(StartingEnvironment::class)->variables($checked?->facts, $type, $request->input('framework'), $given, $request->string('name')->value());
            $application->forceFill(['env_variables' => $initial === [] ? null : app(EnvironmentFile::class)->render($initial)])->save();
        }

        $horizon = $type === ApplicationType::Php && strtolower((string) $request->input('framework')) === 'laravel' && AppDatabaseChoice::horizon($checked?->facts);
        app(AppDatabaseChoice::class)->apply($application, $request->validated('database'), $request->validated('redis'), $horizon);

        if ($horizon) {
            $application->forceFill(['stack' => [...(array) $application->stack, 'packages' => ['horizon' => true]]])->save();
            app(SmartToggles::class)->preset($application, SmartToggles::QUEUE);
        }

        if ($type === ApplicationType::Php && strtolower((string) $request->input('framework')) === 'laravel' && LaravelSchedule::detected($checked?->facts)) {
            app(SmartToggles::class)->preset($application, SmartToggles::SCHEDULER);
        }

        $access->grant($server->team, $request->user(), $application);

        if ($pin !== null && $request->isEndOfLife((string) $runtime, $pin)) {
            activity()->performedOn($application)->withProperties(['runtime' => $runtime, 'line' => $pin])->log('runtime_eol_chosen');
        }

        if ($server->status === ServerStatus::Active) {
            ReservePortBlock::dispatch($application);
        }

        if ($oauth !== null && $picked !== null) {
            LinkRepository::dispatch(app(DeployKeyManager::class)->ensure($application));
        }

        app(DomainTwins::class)->owners($application->allDomains(), $application)->each(fn(Application $other) => SyncApplicationRoute::dispatch($other));

        return to_route('servers.applications.show', [$server, $application])
            ->with('success', $application->quick_deploy
                ? "App added. Deploy it when you're ready. After that, pushes to {$application->repository_branch} deploy on their own."
                : "App added. Deploy it when you're ready.");
    }

    public function show(Request $request, Server $server, Application $application, DeployKeyManager $keys, SmartToggles $toggles, RollbackHistory $rollbacks, CertificateCheck $certificates, CronJobs $cron): Response
    {
        $this->authorize('view', $application);
        $this->assertBelongsTo($server, $application);

        if ($server->unreachable_since === null && CertificateCheck::domains($application) !== [] && $certificates->stale($application)) {
            rescue(function () use ($server): void {
                CheckCertificates::dispatch($server);
            }, report: true);
        }

        $user = $request->user();
        $settings = app(AppSettings::class);
        $canManageEnvironment = $user->can('manageEnvironment', $application);
        $latest = $application->deployments()->newestFirst()->first();
        $running = $latest?->status === DeploymentStatus::Running ? $latest : null;
        $failedLive = $latest !== null && $latest->status === DeploymentStatus::Failed && DeploymentPresenter::reachedUsers($latest);
        $rollback = $rollbacks->sinceLastLive($application);
        $live = $application->current_release === null ? null : $application->deployments()->where('release', $application->current_release)->with('triggeredBy')->latest('id')->first();
        $previous = $application->current_release === null ? null : $rollbacks->previous($application);
        $github = $this->github($application);
        $usesKey = !($github['usable'] ?? false) && $keys->usesDeployKey($application);
        $publicKey = $usesKey ? $keys->ensure($application)->deploy_key_public : null;
        $visit = $application->current_release === null ? null : $application->openableDomain();

        $stopped = DatabaseEngine::stoppedOn([$server->getKey(), ...$application->databases()->pluck('databases.server_id')]);

        return Inertia::render('applications/Show', [
            'server' => ['id' => $server->id, 'name' => $server->name, 'href' => app(TeamAccess::class)->canSeeServer($user, $server) ? route('servers.show', $server) : null, 'away' => $server->unreachable_since !== null],
            'place' => app(ProjectPresenter::class)->place($user, $application),
            'application' => [
                'id' => $application->id,
                'name' => $application->name,
                'tags' => $application->tags,
                'tags_href' => $user->can('update', $application) ? route('servers.applications.tags.update', [$server, $application]) : null,
                'state' => $running === null ? ApplicationPresenter::state($application, $server) : ['key' => 'deploying', 'label' => 'Deploying', 'tone' => 'accent'],
                'kind' => ApplicationPresenter::kind($application),
                'runtime' => ApplicationPresenter::runtime($application),
                'domain' => $application->domain,
                'additional_domains' => array_values((array) $application->additional_domains),
                'default_domain' => $application->default_domain,
                'address_domain' => $application->default_domain_off ? null : app(DefaultDomains::class)->for($application->team),
                'default_address' => $this->defaultAddressOffer($user, $server, $application),
                'address_pick' => $this->addressPick($user, $server, $application),
                'address_picked' => $application->address_label !== null,
                'domain_remove_href' => $user->can('update', $application) ? route('servers.applications.domains.destroy', [$server, $application]) : null,
                'redirects' => array_map(fn(string $domain, string $to): array => ['domain' => $domain, 'to' => $to], array_keys($twins = app(DomainTwins::class)->for($application)), $twins),
                'redirect_offers' => $user->can('update', $application) ? array_map(fn(string $domain, string $to): array => ['domain' => $domain, 'to' => $to], array_keys($offers = app(DomainTwins::class)->offers($application)), $offers) : [],
                'redirect_href' => $user->can('update', $application) ? route('servers.applications.redirects.store', [$server, $application]) : null,
                'certificates' => $certificates->forApplication($application),
                'domain_reach' => $this->domainReach($application),
                'uptime' => app(AppUptime::class)->for($application),
                'domain_check_href' => route('servers.applications.domains.check', [$server, $application]),
                'dns_targets' => ServerAddresses::targetsFor($server),
                'repository' => Repository::slug((string) $application->repository_url) ?? $application->repository_url,
                'branch' => $application->repository_branch,
                'current_release' => Formats::release($application->current_release),
                'release' => $application->current_release === null ? null : $this->release($application, $live),
                'rollback_href' => $previous === null || !$user->can('deploy', $application) ? null : route('servers.applications.releases.index', [$server, $application, 'rollback' => $previous->release]),
                'power_state' => $application->power_state?->value,
                'stopped' => $application->power_state === PowerState::Stopped,
                'maintenance' => (bool) (((array) $application->toggles)['maintenance_mode'] ?? false),
                'processes' => array_values(array_filter((array) $application->processes, 'is_array')),
                'deploy_key' => $publicKey === null ? null : [
                    'fingerprint' => HostKeyFingerprint::fromPublicKey($publicKey),
                    'short' => Formats::fingerprint(HostKeyFingerprint::fromPublicKey($publicKey)),
                    'public_key' => $publicKey,
                ],
                'github' => $github,
                'repository_link' => $this->repositoryLink($request->user(), $server, $application),
                'environment' => $this->environmentPreview((string) $application->env_variables, $canManageEnvironment),
                'databases' => $application->databases()->orderBy('name')->get()
                    ->filter(fn(ManagedDatabase $database): bool => $request->user()->can('view', $database))
                    ->map(fn(ManagedDatabase $database): array => ['name' => (string) $database->name, 'href' => route('servers.databases.show', [$database->server ?? $server, $database]), 'status' => $database->standing($stopped, $database->server?->unreachable_since === null ? [] : [$database->server_id]), 'server' => $database->server_id === $server->id ? null : $database->server?->name])
                    ->values()->all(),
                'sqlite' => $this->sqlite($user, $server, $application),
                'expected_databases' => app(ExpectedDatabases::class)->banners($application, $request->user()),
                'databases_href' => route('servers.applications.databases.store', [$server, $application]),
                'object_storage' => $this->objectStorage($server, $application, $canManageEnvironment),
                'env' => $canManageEnvironment ? (string) $application->env_variables : null,
                'settings' => $settings->state($application),
                'restarts' => $settings->restarts($application) && $user->can('update', $application),
                'starts_later' => $settings->runs($application) && AppSettings::idle($application),
                'settings_href' => $user->can('update', $application) ? route('servers.applications.env.restart', [$server, $application]) : null,
                'latest_deployment' => $latest === null ? null : [
                    ...DeploymentPresenter::row($latest->setRelation('application', $application->setRelation('server', $server))),
                    'href' => route('servers.applications.deployments.show', [$server, $application, $latest, 'from' => 'app']),
                ],
                'running_href' => $running === null ? null : route('servers.applications.deployments.show', [$server, $application, $running, 'from' => 'app']),
                'releases_href' => route('servers.applications.releases.index', [$server, $application]),
                'deployments_href' => route('servers.applications.deployments.index', [$server, $application]),
                'deploy_href' => route('servers.applications.deploy', [$server, $application]),
                'repository_check' => $application->needsRepositoryCheck() ? [
                    'access' => match (true) {
                        RepositoryAccess::forApplication($application)->github !== null => 'github',
                        $keys->usesDeployKey($application) => 'key',
                        default => 'https',
                    },
                    'result' => $application->repository_check,
                    'check_href' => route('servers.applications.repository-check', [$server, $application]),
                    'apply_href' => route('servers.applications.repository-check.apply', [$server, $application]),
                ] : null,
                'logs_href' => route('servers.applications.logs', [$server, $application]),
                'visit_href' => $visit === null ? null : 'https://' . $visit,
                'terminal_href' => $application->current_release !== null && $server->status === ServerStatus::Active && $user->can('openTerminal', $server)
                    ? route('servers.terminal', [$server, 'app' => $application->getRouteKey()])
                    : null,
                'recent_log_href' => route('servers.applications.logs.recent', [$server, $application]),
                'last_failed' => $latest !== null && $latest->status === DeploymentStatus::Failed,
                'last_failed_live' => $failedLive,
                'last_failed_reason' => $failedLive && $latest->release === $application->current_release ? $latest->failure_reason : null,
                'rollback_failed' => in_array($rollback?->description, [RollbackHistory::DID_NOT_START, RollbackHistory::WORKER_DID_NOT_START], true) ? [
                    'release' => Formats::release((string) ($rollback->properties['to'] ?? $application->current_release)),
                    'error' => (string) ($rollback->properties['error'] ?? ''),
                    'worker' => $rollback->description === RollbackHistory::WORKER_DID_NOT_START ? (string) ($rollback->properties['worker'] ?? '') : null,
                ] : null,
                'oom' => $this->recentOomKill($application),
                'runtime_eol' => ApplicationPresenter::runtimeEol($application),
            ],
            'toggles' => array_map(fn(array $toggle): array => [
                ...$toggle,
                'href' => route('servers.applications.toggles.update', [$server, $application, $toggle['key']]),
            ], $toggles->describe($application)),
            'addresses' => [
                'tailnet' => (bool) $application->tailnet,
                'preview' => (bool) $application->preview,
                'tailnet_url' => $application->tailnet && $application->tailnet_ip !== null ? "http://{$application->tailnet_ip}:{$application->addressPort()}" : null,
                'preview_url' => $application->preview ? 'http://' . (string) $server->ip_address . ':' . $application->addressPort() : null,
                'problem' => $application->address_problem,
                'href' => route('servers.applications.addresses.update', [$server, $application]),
            ],
            'cron' => $this->cron($server, $application, $cron, $user),
            'php' => PhpLimitsCard::describe($application),
            'can' => [
                'update' => $user->can('update', $application),
                'delete' => $user->can('delete', $application),
                'deploy' => $user->can('deploy', $application),
                'move' => $user->can('move', $application),
                'manageEnvironment' => $canManageEnvironment,
                'viewLogs' => $user->can('viewLogs', $application),
            ],
            'move' => app(AppMovePresenter::class)->present($user, $server, $application),
            'move_href' => $user->can('move', $application) ? route('servers.applications.move.store', [$server, $application]) : null,
            'runtime_choices' => $user->can('update', $application) ? $this->runtimeChoices($server, $application) : [],
            'tag_suggestions' => $user->can('update', $application) ? AppTags::suggestions($user, $server->team) : [],
            'setup' => [
                'href' => $user->can('update', $application) ? route('servers.applications.setup.edit', [$server, $application]) : null,
                'reuses_packages' => !DeployScript::custom($application) && DependencyReuse::applies($application, Stack::fromArray($application->stack)),
                'rows' => array_values(array_filter([
                    ['label' => 'Repository', 'value' => Repository::display((string) $application->repository_url)],
                    ['label' => 'Branch', 'value' => (string) $application->repository_branch],
                    ['label' => 'Folder', 'value' => $application->directory ?? '/'],
                    $application->type->language()->route($application)->servesFiles() ? ['label' => 'Web root', 'value' => $application->web_directory ?? '/'] : null,
                    $application->type === ApplicationType::Go ? ['label' => 'Main package', 'value' => $application->main_package ?? '.'] : null,
                    $application->type === ApplicationType::Rust && filled($application->main_package) ? ['label' => 'Binary', 'value' => (string) $application->main_package] : null,
                    ['label' => 'Size', 'value' => ucfirst((string) $application->app_size)],
                ])),
            ],
            'deploy_script' => [
                ...app(DeployScript::class)->present($application),
                'update_href' => $user->can('update', $application) ? route('servers.applications.deploy-script.update', [$server, $application]) : null,
                'reset_href' => $user->can('update', $application) ? route('servers.applications.deploy-script.destroy', [$server, $application]) : null,
                'check_href' => $user->can('update', $application) ? route('servers.applications.deploy-script.check', [$server, $application]) : null,
                'ai' => $user->can('update', $application) ? AiPresenter::button($application->team, route('servers.applications.deploy-script.ai.store', [$server, $application]), $user) : null,
                'migrations_href' => $user->can('update', $application) ? route('servers.applications.update', [$server, $application]) : null,
            ],
            'held' => $this->held($application, $live),
            'processes' => app(AppProcesses::class)->rows($application, $user),
            'runtimes' => app(AppRuntimes::class)->rows($application, $user),
            'recent_deploys' => $application->deployments()->newestFirst()->limit(3)->get()
                ->map(fn(Deployment $deployment): array => [
                    ...DeploymentPresenter::row($deployment->setRelation('application', $application->setRelation('server', $server))),
                    'href' => route('servers.applications.deployments.show', [$server, $application, $deployment, 'from' => 'app']),
                ])->values()->all(),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function objectStorage(Server $server, Application $application, bool $manage): ?array
    {
        $declared = $application->framework === GoFrameworks::ENCORE ? (GoTooling::fromArray(((array) $application->stack)['language_tooling'] ?? null)?->encore['buckets'] ?? []) : [];
        $bucket = $application->bucket()->first();

        if ($declared === [] && $bucket === null) {
            return null;
        }

        return [
            'declared' => $declared,
            'default_folder' => ApplicationBucket::defaultFolder($application),
            'connected' => $bucket === null ? null : [
                'endpoint' => $bucket->endpoint,
                'region' => $bucket->region,
                'bucket' => $bucket->bucket,
                'prefix' => $bucket->prefix,
                'public_base_url' => $bucket->public_base_url,
                'folders' => array_map(fn(string $declared): string => $bucket->folder($application, $declared), $declared),
            ],
            'update_href' => $manage ? route('servers.applications.bucket.update', [$server, $application]) : null,
            'destroy_href' => $manage ? route('servers.applications.bucket.destroy', [$server, $application]) : null,
        ];
    }

    /**
     * @return array{href: string, last: string|null, failing: bool}|null
     */
    private function sqlite(User $user, Server $server, Application $application): ?array
    {
        $database = SqliteDatabase::query()->where('application_id', $application->getKey())->where('server_id', $server->getKey())->first();

        return $database === null || !$user->can('view', $database) ? null : [
            'href' => route('servers.databases.show', [$server, $database]),
            'last' => Formats::when($database->last_backup_at),
            'failing' => $database->backupsInTrouble(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function runtimeChoices(Server $server, Application $application): array
    {
        $catalog = app(Catalog::class);

        return array_map(fn(string $runtime): array => [
            'runtime' => $runtime,
            'label' => $catalog->label($runtime),
            'recommended' => $catalog->recommendedLine($runtime),
            'sources' => RuntimeDetector::SOURCES[$runtime],
            'options' => app(RuntimeLifecycle::class)->options($runtime),
            'pin' => $application->pin($runtime),
            'href' => route('servers.applications.runtime', [$server, $application]),
        ], $application->runtimeNames());
    }

    /**
     * @return array<string, string|null>
     */
    private function release(Application $application, ?Deployment $deployment): array
    {
        $message = trim(explode("\n", (string) $deployment?->commit_message, 2)[0]);

        return [
            'id' => Formats::release($application->current_release),
            'commit' => $deployment?->commit_hash === null ? null : substr($deployment->commit_hash, 0, 7),
            'message' => $message === '' ? null : $message,
            'author' => $deployment === null ? null : ($deployment->commit_author ?? $deployment->triggeredBy?->name),
            'branch' => $deployment === null ? null : ($deployment->branch ?? $application->repository_branch),
            'when' => Formats::when($deployment?->finished_at),
            'full' => Formats::absolute($deployment?->finished_at),
        ];
    }

    /**
     * @return array{current: string, newest: string, packages: list<string>, command: string}|null
     */
    private function held(Application $application, ?Deployment $live): ?array
    {
        $runtime = $application->type?->runtime($application->js_runtime);
        $stack = $live?->stack;

        if ($runtime === null) {
            return null;
        }

        $data = is_array($stack) ? ($stack['runtimes'][$runtime] ?? null) : null;

        if (!is_array($data)) {
            return null;
        }

        $resolved = ResolvedRuntime::fromArray($data);

        if ($resolved->heldBy === [] || $resolved->newest === null) {
            return null;
        }

        return [
            'current' => ResolvedRuntime::line($resolved->version),
            'newest' => ResolvedRuntime::line($resolved->newest),
            'packages' => $resolved->heldBy,
            'command' => 'composer update ' . implode(' ', array_map(fn(string $held): string => strtok($held, ' ') ?: $held, $resolved->heldBy)),
        ];
    }

    public function update(UpdateApplicationRequest $request, Server $server, Application $application): RedirectResponse
    {
        $this->assertBelongsTo($server, $application);

        $before = $application->allDomains();
        $name = $application->name;

        $application->fill($request->safe()->except(['redirect_twin']));

        if ($request->has('redirect_twin') && !$request->boolean('redirect_twin')) {
            $added = array_diff(array_map(strtolower(...), $application->allDomains()), array_map(strtolower(...), $before));
            $off = array_values(array_unique([...array_map(strtolower(...), (array) $application->twins_off), ...$added]));
            $application->twins_off = $off === [] ? null : $off;
        }

        $application->save();

        if ($application->name !== $name) {
            activity()->performedOn($application)->withProperties(['from' => $name, 'to' => $application->name])->log('application_renamed');
            rescue(fn(): ?string => app(DefaultAddress::class)->ensure($application), null, report: true);
        }

        if ($application->wasChanged('run_migrations')) {
            activity()->performedOn($application)->withProperties(['on' => (bool) $application->run_migrations])->log('migrations_changed');
        }

        $domains = $application->allDomains();

        foreach (array_diff($domains, $before, [(string) $application->default_domain]) as $domain) {
            activity()->performedOn($application)->withProperties(['domain' => $domain])->log('domain_added');
        }

        if ($domains !== $before) {
            app(DomainRouting::class)->changed($application, $before, $domains);
        }

        return ($application->wasChanged('handle') ? app(BackAfterRename::class)->to($request, 'application', $application) : back())->with('success', 'Saved.');
    }

    /**
     * @return list<array{domain: string, ready: bool|null, problems: list<string>, notes: list<string>, checked: string|null}>
     */
    private function domainReach(Application $application): array
    {
        $stored = (array) $application->domain_reach;

        return array_map(function (string $domain) use ($stored): array {
            $reading = is_array($stored[$domain] ?? null) ? $stored[$domain] : [];

            return [
                'domain' => $domain,
                'ready' => is_bool($reading['ready'] ?? null) ? $reading['ready'] : null,
                'problems' => array_values(array_map('strval', (array) ($reading['problems'] ?? []))),
                'notes' => array_values(array_map('strval', (array) ($reading['notes'] ?? []))),
                'records' => array_values(array_filter((array) ($reading['records'] ?? []), fn(mixed $record): bool => is_array($record) && is_string($record['type'] ?? null) && is_string($record['name'] ?? null) && is_string($record['value'] ?? null))),
                'checked' => is_string($reading['checked_at'] ?? null) ? Formats::when(Carbon::parse($reading['checked_at'])) : null,
            ];
        }, [...$application->allDomains(), ...array_keys(app(DomainTwins::class)->for($application))]);
    }

    public function destroy(Server $server, Application $application): RedirectResponse
    {
        $this->authorize('delete', $application);
        $this->assertBelongsTo($server, $application);

        activity()->performedOn($application)->log('application_removed');

        $move = $application->activeMove()->first();
        $application->delete();

        if ($application->repository_key_id !== null || $application->webhookEndpoints()->whereNotNull('hook_id')->exists()) {
            UnlinkRepository::dispatch($application);
        }

        if ($move !== null) {
            if ($move->deploying()) {
                $move->forceFill(['state' => ApplicationMove::CANCELLED, 'finished_at' => now()])->save();
            }

            ClearMovedApplication::dispatch($move, MoveSnapshot::FROM);
        }

        $freed = app(DomainTwins::class)->owners($application->allDomains(), $application);
        $here = fn(Application $other): bool => $other->server_id === $application->server_id;

        Bus::chain([new DetachApplication($application), ...$freed->filter($here)->map(fn(Application $other): SyncApplicationRoute => new SyncApplicationRoute($other))->values()->all()])->dispatch();
        $freed->reject($here)->each(fn(Application $other) => SyncApplicationRoute::dispatch($other));

        return to_route('servers.show', $server)->with('success', "Removed. {$application->name} was stopped and detached.");
    }

    /**
     * @return array{provider: string, repository: string|null, state: string, message: string|null, retry_href: string|null}|null
     */
    private function repositoryLink(User $user, Server $server, Application $application): ?array
    {
        $connection = $application->sourceProvider;

        if (!$connection instanceof SourceProvider || !in_array($connection->type, LinkRepository::TYPES, true)) {
            return null;
        }

        $linked = $application->repository_key_id !== null && $application->webhookEndpoints()->whereNotNull('hook_id')->exists();

        return [
            'provider' => $connection->type->label(),
            'repository' => Repository::slug((string) $application->repository_url),
            'state' => $application->repository_link_error !== null ? 'failed' : ($linked ? 'linked' : 'pending'),
            'message' => $application->repository_link_error,
            'retry_href' => $application->repository_link_error !== null && $user->can('update', $application) ? route('servers.applications.repository-link.store', [$server, $application]) : null,
        ];
    }

    /**
     * @return array{domain: string, address: string|null, state: string, href: string}|null
     */
    private function defaultAddressOffer(User $user, Server $server, Application $application): ?array
    {
        $domain = app(DefaultDomains::class)->for($application->team);

        if ($domain === null || $application->default_domain !== null || !$user->can('update', $application)) {
            return null;
        }

        $label = AppAddressNames::wanted($application);
        $address = $label === '' ? null : "{$label}.{$domain}";

        if ($address !== null && in_array(strtolower($address), array_map(strtolower(...), $application->allDomains()), true)) {
            return null;
        }

        $state = match (true) {
            $address === null || app(AppAddressNames::class)->refused($label) => 'unavailable',
            app(DefaultAddress::class)->holds($address, $application->team_id, $application->getKey()) => 'taken',
            default => 'open',
        };

        return ['domain' => $domain, 'address' => $address, 'state' => $state, 'href' => route('servers.applications.default-domain.restore', [$server, $application])];
    }

    /**
     * @return array{domain: string, suggested: string, href: string}|null
     */
    private function addressPick(User $user, Server $server, Application $application): ?array
    {
        $domain = app(DefaultDomains::class)->for($application->team);

        if ($domain === null || !$user->can('update', $application)) {
            return null;
        }

        return ['domain' => $domain, 'suggested' => AppAddressNames::label((string) $application->name), 'href' => route('servers.applications.default-domain.update', [$server, $application])];
    }

    private function assertBelongsTo(Server $server, Application $application): void
    {
        abort_unless($application->server_id === $server->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function cron(Server $server, Application $application, CronJobs $cron, User $viewer): array
    {
        $card = $cron->describe($application);
        $ai = AiPresenter::button($application->team, route('servers.applications.cron-jobs.ai.store', [$server, $application]), $viewer);
        $runs = (array) $application->cron_runs;
        $timezone = CronJobs::timezone($application);
        $scheduled = app(CrontabBuilder::class)->runs($application);
        $alerts = MonitorAlert::query()
            ->where('application_id', $application->getKey())
            ->where('kind', MonitorKind::Cron)
            ->whereNotNull('open_key')
            ->get()
            ->keyBy('job');

        return [
            ...$card,
            'jobs' => array_map(fn(array $job): array => [
                ...$job,
                'href' => route('servers.applications.cron-jobs.update', [$server, $application, $job['id']]),
                'run' => CronRunLine::for($job, (array) ($runs[$job['id']] ?? []), now()->getTimestamp(), $timezone, $alerts->get($job['id']), $scheduled),
            ], $card['jobs']),
            'store_href' => route('servers.applications.cron-jobs.store', [$server, $application]),
            'sync_href' => route('servers.applications.cron-jobs.sync', [$server, $application]),
            'log_href' => route('servers.applications.cron-jobs.log', [$server, $application]),
            'ai_href' => $ai['href'],
            'ai_off' => $ai['off'],
            'ai_upgrade' => $ai['upgrade'],
        ];
    }

    /**
     * @return array{repository: string, branch: string, usable: bool, problem: 'removed'|'suspended'|null, settings_href: string}|null
     */
    private function github(Application $application): ?array
    {
        $connection = $application->githubConnection();

        if ($connection === null) {
            return null;
        }

        return [
            'repository' => $application->repositoryFullName() ?? (string) $application->repository_url,
            'branch' => (string) $application->repository_branch,
            'usable' => $application->usesGitHubToken(),
            'problem' => $application->githubProblem(),
            'settings_href' => route('source-providers.index'),
        ];
    }

    /**
     * @return array{process: string, when: string, limit_mb: int, size: string}|null
     */
    private function recentOomKill(Application $application): ?array
    {
        $kill = Activity::query()
            ->where('subject_type', $application->getMorphClass())
            ->where('subject_id', $application->getKey())
            ->where('description', 'app_oom_killed')
            ->where('created_at', '>=', now()->subDay())
            ->latest('id')
            ->first();

        if ($kill === null) {
            return null;
        }

        $at = CarbonImmutable::parse((string) ($kill->properties['at'] ?? $kill->created_at));

        return [
            'process' => (string) ($kill->properties['process'] ?? 'web'),
            'when' => $at->isToday() ? 'at ' . $at->format('H:i') : 'on ' . $at->format('M j'),
            'limit_mb' => (int) ($kill->properties['limit_mb'] ?? 0),
            'size' => ucfirst((AppSize::tryFrom((string) $application->app_size) ?? AppSize::Small)->value),
        ];
    }

    /**
     * @return list<array{key: string, value: string, secret: bool, empty: bool}>
     */
    private function environmentPreview(string $env, bool $reveal): array
    {
        $lines = [];

        foreach (array_slice(app(EnvironmentFile::class)->parse($env), 0, 4, true) as $key => $value) {
            $secret = preg_match(self::SECRET_KEYS, $key) === 1;
            $empty = $reveal && $value === '';

            $lines[] = [
                'key' => $key,
                'value' => $empty ? '' : ($secret || !$reveal ? '••••••••' : $value),
                'secret' => $secret,
                'empty' => $empty,
            ];
        }

        return $lines;
    }
}
