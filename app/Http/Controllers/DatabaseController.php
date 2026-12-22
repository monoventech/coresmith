<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Ability;
use App\Enums\ApplicationType;
use App\Enums\DatabaseType;
use App\Enums\PowerState;
use App\Enums\RedisRole;
use App\Enums\ServerStatus;
use App\Http\Requests\Database\DestroyDatabaseRequest;
use App\Http\Requests\Database\StoreDatabaseRequest;
use App\Jobs\BackupDatabase;
use App\Jobs\CreateDatabase;
use App\Jobs\ListDatabaseBackups;
use App\Jobs\ReadDatabaseHealth;
use App\Jobs\ReadQueryStats;
use App\Jobs\ReadRedisUsage;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\DatabaseReplica;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\SqliteDatabase;
use App\Models\User;
use App\Services\Database\AppDatabaseChoice;
use App\Services\Database\Backup;
use App\Services\Database\BackupListing;
use App\Services\Database\BackupWatch;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DatabaseBackups;
use App\Services\Database\DatabaseConnections;
use App\Services\Database\DatabaseCreator;
use App\Services\Database\DatabaseHandOver;
use App\Services\Database\DatabaseHealth;
use App\Services\Database\DatabaseManager;
use App\Services\Database\DatabaseTunnel;
use App\Services\Database\DatabaseUsage;
use App\Services\Database\DatabaseUsers;
use App\Services\Database\DataPresenter;
use App\Services\Database\DeletedDatabases;
use App\Services\Database\EnginePresenter;
use App\Services\Database\ExtensionChange;
use App\Services\Database\History\HistoryPresenter;
use App\Services\Database\NewDatabase;
use App\Services\Database\NumbersPresenter;
use App\Services\Database\OffsiteBackups;
use App\Services\Database\Pool\PoolPresenter;
use App\Services\Database\PostgresExtensions;
use App\Services\Database\PostgresVersions;
use App\Services\Database\QueryPresenter;
use App\Services\Database\QueryStats;
use App\Services\Database\Redis\RedisKeys;
use App\Services\Database\RedisMemory;
use App\Services\Database\RedisUsage;
use App\Services\Database\Replica\ReplicaPresenter;
use App\Services\Database\RestorePlaces;
use App\Services\Database\RestoreSources;
use App\Services\Database\SharedRedis;
use App\Services\Database\TestCopies\TestCopyPresenter;
use App\Services\Deployment\AppSettings;
use App\Services\Links\ServerLinks;
use App\Services\Network\ServerAddresses;
use App\Services\Panel\Formats;
use App\Services\Panel\Paging;
use App\Services\Panel\ProjectPresenter;
use App\Services\Panel\ServerPresenter;
use App\Services\Server\OsDetector;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

final class DatabaseController extends Controller
{
    public const PER_PAGE = 50;

    public const BACKUPS_PER_PAGE = 10;

    public const SQLITE_FILES = 10;

    public function index(Request $request, Server $server, ServerPresenter $presenter, SharedRedis $sharedRedis, TeamAccess $access, DeletedDatabases $deletedDatabases): Response|RedirectResponse
    {
        if ($server->trashed()) {
            return $this->destroyedServer($server);
        }

        $this->authorize('view', $server);

        $visible = fn() => $access->databasesOn($request->user(), $server);
        $sqlite = fn() => $access->sqliteOn($request->user(), $server);
        $databases = ManagedDatabase::query()
            ->withoutGlobalScope(ManagedDatabase::ENGINE_SCOPE)
            ->where(fn(Builder $query) => $query->whereIn('id', $visible()->select('id'))->orWhereIn('id', $sqlite()->select('id')))
            ->with('application')
            ->orderBy('name')->orderBy('id')->paginate(self::PER_PAGE)->withQueryString()->fragment('databases');

        if ($databases->isEmpty() && $databases->currentPage() > 1) {
            return redirect()->to($databases->url($databases->lastPage()));
        }

        $stopped = DatabaseEngine::stoppedOn([$server->getKey()]);
        $deleted = $deletedDatabases->listed($request->user(), $server, Paging::page($request->query('deleted_page')), $request->url());

        return Inertia::render('servers/Databases', [
            'server' => $presenter->header($server, $request->user()),
            'databases' => $databases->getCollection()->map(
                fn(ManagedDatabase $database): array => [
                    ...$this->summarise($database, $stopped, $server->unreachable_since !== null),
                    'app' => $database->application?->name,
                    'href' => route('servers.databases.show', [$server, $database]),
                ],
            )->values(),
            'pages' => Paging::present($databases),
            'deleted' => $deleted->getCollection()->map(fn(ManagedDatabase $database): array => [
                'id' => $database->id,
                'name' => (string) $database->name,
                'type' => $database->type?->value,
                'deleted_on' => $database->deleted_at?->format('M j'),
                'kept_until' => $database->backups_kept_until?->format('M j'),
                'href' => route('servers.databases.show', [$server, $database]),
            ])->values(),
            'deleted_pages' => Paging::present($deleted),
            'notes' => [
                'external' => $visible()->where('is_external', true)->exists(),
                'sqlite' => $sqlite()->exists(),
                'only_sqlite' => !$visible()->exists(),
                'shared_redis' => $visible()->where('type', DatabaseType::Redis->value)->where('port', ManagedDatabase::SHARED_REDIS_PORT)->exists(),
            ],
            'can' => [
                'create' => $request->user()->can('create', [ManagedDatabase::class, $server->team]),
                'update' => $request->user()->can('update', $server),
            ],
            'shared_redis' => $sharedRedis->state($server),
            'holds' => $this->holds($request->user(), $server),
        ]);
    }

    public function create(Request $request, Server $server, DatabaseCreator $creator, ServerLinks $links): Response
    {
        $this->authorize('view', $server);
        $this->authorize('create', [ManagedDatabase::class, $server->team]);

        $partners = $links->partners($request->user(), $server, true);

        return Inertia::render('databases/Create', [
            'server' => ['id' => $server->id, 'name' => $server->name, 'href' => route('servers.databases.index', $server)],
            'apps' => Application::query()->whereIn('server_id', $partners->keys())->with('databases')->orderBy('name')->get()
                ->filter(fn(Application $application): bool => $request->user()->can('manageEnvironment', $application))
                ->sortBy(fn(Application $application): int => $application->server_id === $server->id ? 0 : 1)
                ->map(fn(Application $application): array => [
                    'id' => $application->id,
                    'name' => (string) $application->name,
                    'server' => $application->server_id === $server->id ? null : (string) $partners[$application->server_id]->name,
                    'uses' => AppDatabaseChoice::uses($request->user(), $application),
                    'names' => $application->server_id !== $server->id ? null : [
                        'postgresql' => $creator->freeName($server, (string) $application->slug, DatabaseType::Postgresql),
                        'mysql' => $creator->freeName($server, (string) $application->slug, DatabaseType::Mysql),
                        'redis' => $creator->freeName($server, $application->slug . '_redis', DatabaseType::Redis),
                    ],
                ])
                ->values()->all(),
            'add_app_href' => $request->user()->hasTeamAbility($server->team, Ability::CreateApplication) ? route('servers.applications.create', $server) : null,
            'holds' => $this->holds($request->user(), $server),
            'postgres' => ['versions' => PostgresVersions::toStartOn($server), 'shipped' => PostgresVersions::shippedOn($server), 'system' => OsDetector::TESTED[(string) $server->os_name][0] ?? ucfirst((string) $server->os_name)],
        ]);
    }

    public function store(StoreDatabaseRequest $request, Server $server, NewDatabase $new): RedirectResponse
    {
        $application = $request->application();

        try {
            $database = $new->make($application, $server, $request->type(), $request->privileges(), $request->version());
        } catch (QueryException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return to_route('servers.databases.index', $server)
            ->with('success', "Creating {$database->name} for {$application->name}. Its connection is already in {$application->name}'s variables, so deploy {$application->name} to use it.");
    }

    public function show(Request $request, Server $server, ManagedDatabase $database, DatabaseBackups $backups, DatabaseUsage $usage, TeamAccess $access, RedisUsage $redisUsage, BackupWatch $watch, DatabaseHealth $health, DatabaseTunnel $tunnel, EnginePresenter $engines, QueryStats $stats, QueryPresenter $queries, DatabaseUsers $users): Response|RedirectResponse
    {
        $this->authorize('view', $database);

        if ($database->server_id !== $server->id && $database->server !== null && $database->team_id === $server->team_id) {
            return to_route('servers.databases.show', [$database->server, $database]);
        }

        $this->assertBelongsTo($server, $database);

        $user = $request->user();
        $restore = $user->can('restore', $database) && $database->takesBackups();
        $sqlite = $database instanceof SqliteDatabase ? $database : null;
        $import = $restore && $database->importsData() && !$database->isTestCopy() && !app(CoresmithDatabase::class)->holds($database);

        return Inertia::render('databases/Show', [
            'server' => ['id' => $server->id, 'name' => $server->name, 'href' => $access->canSeeServer($user, $server) ? route('servers.databases.index', $server) : null],
            'database' => fn(): array => $this->summarise($database, DatabaseEngine::stoppedOn([$server->getKey()]), $server->unreachable_since !== null),
            'sqlite' => $sqlite === null ? null : $this->sqlite($server, $sqlite),
            'place' => app(ProjectPresenter::class)->place($user, $database->subject()),
            'can' => [
                'viewCredentials' => $user->can('viewCredentials', $database),
                'backup' => $user->can('backup', $database) && $database->takesBackups() && $database->status === ManagedDatabase::READY && !app(CoresmithDatabase::class)->holds($database),
                'delete' => $user->can('delete', $database) && ($sqlite === null || $sqlite->files === []),
                'restore' => $restore,
                'import' => $import,
                'copy' => $restore && $sqlite === null && $user->hasTeamAbility($server->team, Ability::CreateDatabase),
                'retry' => $this->mayRetry($user, $server, $database),
            ],
            'offsite' => !$this->goesToS3($database) ? null : [
                'sent' => Formats::when($database->last_offsite_at),
                'error' => $database->last_offsite_error,
            ],
            'backups' => $this->listedBackups($request, $database, $backups),
            'schedule' => !$database->takesBackups() || $database->status !== ManagedDatabase::READY || app(CoresmithDatabase::class)->holds($database) ? null : [
                'every' => app(OffsiteBackups::class)->everyHour($database) ? 'hour' : 'night',
                'kept' => DatabaseManager::KEEP_ON_SERVER,
                'last' => Formats::when($database->last_backup_at),
                'error' => $database->last_backup_error ?? ($database->backupsInTrouble() ? $watch->late($database) : null),
            ],
            'redis_memory' => $database->ownsRedis() ? $this->redis($database, $server, $redisUsage, $user->can('configure', $database)) : null,
            'restore' => $this->restoreState($user, $database),
            'restore_places' => fn(): array => $restore && $sqlite === null ? app(RestorePlaces::class)->for($user, $database) : [],
            'health' => $this->health($database, $health),
            'data_href' => $this->dataHref($user, $server, $database),
            'logs_href' => $database->importsData() && $user->can('update', $server) ? route('servers.logs', [$server, 'window' => '24h', 'sources' => ['databases']]) : null,
            'engine' => fn(): ?array => $engines->for($user, $server, $database),
            'stopped' => fn(): ?array => $engines->stopped($user, $server, $database),
            'version' => fn(): ?array => $engines->version($user, $server, $database),
            'queries' => fn(): ?array => $this->queries($user, $server, $database, $stats, $queries),
            'users' => fn(): ?array => $users->present($user, $database),
            'history' => fn(): ?array => app(HistoryPresenter::class)->for($user, $server, $database),
            'numbers' => fn(): ?array => app(NumbersPresenter::class)->for($database),
            'replica' => fn(): ?array => app(ReplicaPresenter::class)->for($user, $server, $database),
            'test_copies' => fn(): ?array => $sqlite === null ? app(TestCopyPresenter::class)->for($user, $server, $database) : null,
            'pool' => fn(): ?array => app(PoolPresenter::class)->for($user, $database),
            'extensions' => fn(): ?array => app(PostgresExtensions::class)->present($user, $database, $health->cached($database), app(ExtensionChange::class)->of($database)),
            'needed_extension' => $this->neededExtension($request, $user, $database),
            'import_address' => $import ? (collect(ServerAddresses::targets($server->public_addresses))->firstWhere('type', 'A')['value'] ?? null) : null,
            'tunnel' => $sqlite === null && $user->can('viewCredentials', $database) ? $tunnel->for($user, $database) : null,
            'link_host' => $server->link_address,
            'connected' => [
                ...$this->connected($user, $server, $database, $database->usedBy()->filter(fn(Application $application): bool => $access->canSeeApplication($user, $application))),
                ...($sqlite === null ? $this->left($user, $server, $database) : []),
            ],
            'connected_hidden' => fn(): int => $database->usedBy()->reject(fn(Application $application): bool => $access->canSeeApplication($user, $application))->count(),
            'connect_href' => $sqlite === null && $user->can('viewCredentials', $database) ? route('servers.databases.apps.store', [$server, $database]) : null,
            'apps' => !$restore || $sqlite !== null ? [] : Application::query()->near((string) $server->id, (string) $database->getKey())->with('server')->orderBy('name')->get()
                ->filter(fn(Application $application): bool => $access->canSeeApplication($user, $application) && $user->can('update', $application))
                ->map(fn(Application $application): array => [
                    'id' => $application->id,
                    'name' => $application->name . ($application->server_id === $server->id ? '' : " on {$application->server?->name}"),
                    'uses' => $usage->mentions($application, $database),
                    'running' => $application->power_state === PowerState::Active && $application->current_release !== null,
                ])->values()->all(),
        ]);
    }

    /**
     * @return list<array{type: string, engine: string, server: string, href: string|null, create_href: string|null}>
     */
    private function holds(User $user, Server $server): array
    {
        return DatabaseReplica::query()->where('replica_server_id', $server->getKey())->with('server')->orderBy('type')->get()
            ->filter(fn(DatabaseReplica $held): bool => $held->server !== null)
            ->map(fn(DatabaseReplica $held): array => [
                'type' => $held->type->value,
                'engine' => $held->engine(),
                'server' => (string) $held->server->name,
                'href' => $user->can('view', $held->server) ? route('servers.databases.index', $held->server) : null,
                'create_href' => $user->can('view', $held->server) ? route('servers.databases.create', $held->server) : null,
            ])->values()->all();
    }

    /**
     * @return array{name: string, label: string, deploy_href: string|null}|null
     */
    private function neededExtension(Request $request, User $user, ManagedDatabase $database): ?array
    {
        $name = $request->query('extension');
        $about = is_string($name) ? PostgresExtensions::about($name) : null;

        if ($about === null || $database->type !== DatabaseType::Postgresql || !$user->can('configure', $database)) {
            return null;
        }

        $id = $request->query('deploy');
        $deployment = is_string($id) ? Deployment::query()->with('application.server')->whereIn('application_id', $database->applications()->select('applications.id'))->whereKey($id)->first() : null;

        return [
            'name' => $name,
            'label' => $about['label'],
            'deploy_href' => $deployment !== null && $user->can('view', $deployment->application) ? route('servers.applications.deployments.show', [$deployment->application->server, $deployment->application, $deployment]) : null,
        ];
    }

    private function dataHref(User $user, Server $server, ManagedDatabase $database): ?string
    {
        return match (true) {
            !$user->can('viewCredentials', $database) => null,
            RedisKeys::offered($database) => route('servers.databases.keys.index', [$server, $database]),
            app(DataPresenter::class)->offers($database) => route('servers.databases.data.index', [$server, $database]),
            default => null,
        };
    }

    /**
     * @return array{app: string, href: string, running: bool, files: list<array{path: string, size: string}>, more: int, rails: bool}
     */
    private function sqlite(Server $server, SqliteDatabase $database): array
    {
        $application = $database->application;
        $files = (array) $database->files;

        return [
            'app' => (string) $application->name,
            'href' => route('servers.applications.show', [$server, $application]),
            'running' => $application->power_state === PowerState::Active,
            'files' => array_map(fn(array $file): array => ['path' => (string) $file['path'], 'size' => Formats::bytes((int) $file['bytes'])], array_slice($files, 0, self::SQLITE_FILES)),
            'more' => max(0, count($files) - self::SQLITE_FILES),
            'rails' => $application->type === ApplicationType::Ruby && strtolower((string) $application->framework) === 'rails',
        ];
    }

    /**
     * @param  Collection<int, Application>  $applications
     * @return list<array{name: string, href: string, server: string|null, disconnect_href: string|null, link: array{state: string, error: string|null, retry: string|null}|null}>
     */
    private function connected(User $user, Server $server, ManagedDatabase $database, Collection $applications): array
    {
        $elsewhere = Server::query()->whereKey($applications->pluck('server_id')->unique())->whereKeyNot($server->getKey())->get()->keyBy('id');
        $links = $elsewhere->isEmpty() ? collect() : ServerLink::query()->where('database_server_id', $server->getKey())->get()->keyBy('app_server_id');

        $settings = app(AppSettings::class);

        return $applications->map(function (Application $application) use ($user, $server, $database, $elsewhere, $links, $settings): array {
            $apps = $elsewhere[$application->server_id] ?? null;
            $link = $links[$application->server_id] ?? null;

            return [
                'name' => (string) $application->name,
                'href' => route('servers.applications.show', [$apps ?? $server, $application]),
                'server' => $apps?->name,
                'away' => $apps?->unreachable_since !== null,
                'runs' => $settings->restarts($application),
                'settings' => $settings->state($application),
                'can_restart' => $user->can('update', $application),
                'disconnect_href' => !$database instanceof SqliteDatabase && $user->can('manageEnvironment', $application) ? route('servers.databases.apps.destroy', [$server, $database, $application]) : null,
                'link' => $apps === null || $link === null || $apps->unreachable_since !== null ? null : [
                    'state' => $link->state,
                    'error' => $link->error,
                    'retry' => $user->can('update', $server) && $user->can('update', $apps) ? route('servers.links.retry', [$server, $link]) : null,
                ],
            ];
        })->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function left(User $user, Server $server, ManagedDatabase $database): array
    {
        $apps = app(DatabaseConnections::class)->runningWith($database)->filter(fn(Application $application): bool => app(TeamAccess::class)->canSeeApplication($user, $application));

        return array_map(fn(array $row): array => [...$row, 'left' => true, 'settings' => null, 'disconnect_href' => null, 'link' => null], $this->connected($user, $server, $database, $apps));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function queries(User $user, Server $server, ManagedDatabase $database, QueryStats $stats, QueryPresenter $queries): ?array
    {
        if (!$database->importsData()) {
            return null;
        }

        $reading = $stats->cached($database);

        if ($reading === null) {
            ReadQueryStats::dispatch($database);
        }

        return $queries->card($user, $server, $database, $reading);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function health(ManagedDatabase $database, DatabaseHealth $health): ?array
    {
        if (in_array($database->type, [DatabaseType::Redis, DatabaseType::Sqlite], true) || $database->status !== ManagedDatabase::READY) {
            return null;
        }

        $reading = $health->cached($database);

        if ($reading === null) {
            ReadDatabaseHealth::dispatch($database);
        }

        return $health->present($reading);
    }

    /**
     * @return array{rows: list<array{stamp: string, when: string, size: string, on_server: bool, in_s3: bool, note: string|null}>, pages: array<string, mixed>, server_error: string|null, s3_error: string|null}|null
     */
    private function listedBackups(Request $request, ManagedDatabase $database, DatabaseBackups $backups): ?array
    {
        if (!$database->takesBackups()) {
            return null;
        }

        $listing = $backups->cached($database);

        if ($listing === null) {
            ListDatabaseBackups::dispatch($database);

            return null;
        }

        return $this->backups($request, $database, $listing);
    }

    /**
     * @return array{rows: list<array{stamp: string, when: string, size: string, on_server: bool, in_s3: bool, note: string|null}>, pages: array<string, mixed>, server_error: string|null, s3_error: string|null}
     */
    private function backups(Request $request, ManagedDatabase $database, BackupListing $listing): array
    {
        $restore = (array) $database->restore;
        $import = is_string($restore['import'] ?? null) ? $restore['import'] : null;
        $rows = array_map(fn(Backup $backup): array => [
            'stamp' => $backup->stamp,
            'when' => $backup->at->format('M j, H:i'),
            'size' => Formats::bytes($backup->size),
            'on_server' => $backup->onServer(),
            'in_s3' => $backup->inS3(),
            'note' => match ($backup->stamp) {
                $restore['safety'] ?? null => $import === null ? 'before the restore' : 'before the import',
                $import === null ? null : ($restore['stamp'] ?? null) => "data from {$import}",
                default => null,
            },
        ], $listing->backups);
        $last = max(1, (int) ceil(count($rows) / self::BACKUPS_PER_PAGE));
        $current = min(Paging::page($request->query('backups_page')), $last);
        $page = new LengthAwarePaginator(array_slice($rows, ($current - 1) * self::BACKUPS_PER_PAGE, self::BACKUPS_PER_PAGE), count($rows), self::BACKUPS_PER_PAGE, $current, ['path' => $request->url(), 'pageName' => 'backups_page']);

        return [
            'rows' => array_values($page->items()),
            'pages' => Paging::present($page->withQueryString()),
            'server_error' => $listing->serverError,
            's3_error' => $listing->s3Error,
        ];
    }

    /**
     * @return array{state: string, when: string, step: string|null, error: string|null, copy_of: string|null, apps: list<array{name: string, href: string, state: string|null, error: string|null, away: string|null}>}|null
     */
    private function restoreState(User $user, ManagedDatabase $database): ?array
    {
        $restore = (array) $database->restore;
        $finished = is_string($restore['finished_at'] ?? null) ? CarbonImmutable::parse($restore['finished_at']) : null;

        if (!is_string($restore['stamp'] ?? null) || ($database->restoring() === false && ($finished === null || $finished->lt(now()->subDay())))) {
            return null;
        }

        return [
            'state' => (string) ($restore['state'] ?? 'failed'),
            'when' => ($restore['back'] ?? false) === true ? Backup::moment($restore['stamp']) : Backup::at($restore['stamp'])->format('M j, H:i'),
            'step' => is_string($restore['step'] ?? null) ? $restore['step'] : null,
            'error' => is_string($restore['error'] ?? null) ? $restore['error'] : null,
            'copy_of' => is_string($restore['copy_of'] ?? null) ? $restore['copy_of'] : null,
            'apps' => app(DatabaseHandOver::class)->present($user, $database),
            'back' => (bool) ($restore['back'] ?? false),
            'import' => is_string($restore['import'] ?? null) ? $restore['import'] : null,
            'left' => array_values(array_filter((array) ($restore['left'] ?? []), is_string(...))),
        ];
    }

    public function destroy(DestroyDatabaseRequest $request, Server $server, ManagedDatabase $database, SSHConnectionManager $connections, DatabaseManager $databases, CoresmithDatabase $coresmith, ServerLinks $links, DeletedDatabases $deleted): RedirectResponse
    {
        $this->assertBelongsTo($server, $database);

        if ($database instanceof SqliteDatabase) {
            return $this->forget($server, $database);
        }

        $needed = RestoreSources::database($database);

        if ($needed !== null) {
            return back()->with('error', $needed);
        }

        $own = $coresmith->holds($database);

        $lock = $database->credentialsLock();

        if (!$lock->get()) {
            return back()->with('error', 'Coresmith is still working on this database. Try again in a minute.');
        }

        $before = now();

        try {
            if (!$own && !$database->onSharedRedis() && !$this->dropped($connections, $databases, $server, $database)) {
                return back()->with('error', "Coresmith couldn't delete {$database->name} from {$server->name}, so it's still there. Check the server is online and nothing is using the database, then try again.");
            }

            $elsewhere = $database->applications()->where('applications.server_id', '!=', $server->getKey())->with('server')->get()->pluck('server')->filter()->unique('id');
            $database->savedQueries()->delete();
            $database->delete();
            $own || $deleted->keep($database, $before);
            $elsewhere->each(fn(Server $apps) => $links->settle($server, $apps));
        } finally {
            $lock->release();
        }

        activity()->performedOn($database)->log('database_deleted');

        $back = app(TeamAccess::class)->canSeeServer($request->user(), $server) ? to_route('servers.databases.index', $server) : to_route('dashboard');

        return $back->with('success', match (true) {
            $own => "Removed {$database->name} from Coresmith. It's the database Coresmith itself uses on {$server->name}, so it stays there.",
            $database->onSharedRedis() => "Removed {$database->name}. The shared Redis on {$server->name} keeps what's in it.",
            $database->type === DatabaseType::Redis => "Deleted {$database->name} and its Redis instance from {$server->name}.",
            default => "Deleted {$database->name} and its user from {$server->name}.",
        });
    }

    private function forget(Server $server, SqliteDatabase $database): RedirectResponse
    {
        abort_unless($database->files === [], 404);

        $application = $database->application;
        $database->forceDelete();
        activity()->performedOn($application)->withProperties(['database' => $database->name])->log('sqlite_backups_stopped');

        return to_route('servers.applications.show', [$server, $application])->with('success', "Coresmith stopped looking for {$application->name}'s SQLite files. If it keeps some again, backups start again.");
    }

    private function dropped(SSHConnectionManager $connections, DatabaseManager $databases, Server $server, ManagedDatabase $database): bool
    {
        try {
            $databases->drop($connections->for($server), $database);
            $database->extraUsers()->delete();
        } catch (RuntimeException $e) {
            report($e);

            return false;
        } finally {
            $connections->disconnect($server);
        }

        return true;
    }

    public function backup(Server $server, ManagedDatabase $database): RedirectResponse
    {
        $this->authorize('backup', $database);
        $this->assertBelongsTo($server, $database);
        abort_unless($database->takesBackups(), 404);

        if ($database->restoring()) {
            return back()->with('error', "Wait for the restore of {$database->name} to finish, then back up.");
        }

        BackupDatabase::dispatch($database, now()->format('YmdHis'), offsite: $this->goesToS3($database));

        return back()->with('success', 'Backup started.');
    }

    private function goesToS3(ManagedDatabase $database): bool
    {
        return app(OffsiteBackups::class)->covers($database);
    }

    public function retry(Request $request, Server $server, ManagedDatabase $database): RedirectResponse
    {
        $this->authorize('view', $database);
        $this->assertBelongsTo($server, $database);
        abort_unless($this->mayRetry($request->user(), $server, $database), 403);

        $database->forceFill(['status' => ManagedDatabase::CREATING, 'creation_error' => null])->save();
        CreateDatabase::dispatch($database);

        return back()->with('success', "Creating {$database->name} again.");
    }

    private function mayRetry(User $user, Server $server, ManagedDatabase $database): bool
    {
        return $database->status === ManagedDatabase::FAILED && !isset(((array) $database->restore)['copy_of']) && $server->status === ServerStatus::Active && $user->hasTeamAbility($server->team, Ability::CreateDatabase);
    }

    private function assertBelongsTo(Server $server, ManagedDatabase $database): void
    {
        abort_unless($database->server_id === $server->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function redis(ManagedDatabase $database, Server $server, RedisUsage $usage, bool $canChange): array
    {
        $reading = $usage->cached($database);

        if ($reading === null) {
            ReadRedisUsage::dispatch($database);
        }

        return [
            'role' => $database->redisRole()->value,
            'roles' => array_map(fn(RedisRole $role): array => ['value' => $role->value, 'label' => $role->label(), 'description' => $role->description()], RedisRole::cases()),
            'memory_mb' => $database->redisMemoryMb(),
            'default_mb' => RedisMemory::defaultFor($server),
            'smallest_mb' => RedisMemory::SMALLEST_MB,
            'largest_mb' => RedisMemory::largestFor($server),
            'read' => $reading !== null,
            'used_mb' => $reading['used_mb'] ?? null,
            'applied' => $database->redis_written_at !== null,
            'error' => $database->redis_error,
            'can_change' => $canChange,
        ];
    }

    /**
     * @param  list<string>  $stopped
     * @return array<string, mixed>
     */
    private function summarise(ManagedDatabase $database, array $stopped, bool $away): array
    {
        return [
            'id' => $database->id,
            'name' => $database->name,
            'type' => $database->type?->value,
            'db_user' => $database->db_user,
            'host' => $database->host,
            'port' => $database->port,
            'status' => $database->standing($stopped, $away ? [$database->server_id] : []),
            'creation_error' => $database->creation_error,
            'privilege_level' => $database->privilege_level,
            'is_external' => (bool) $database->is_external,
            'has_password' => $database->hasPassword(),
            'shared_redis' => $database->onSharedRedis(),
            'password_shown' => $database->credentials_shown_at !== null,
            'backups_failing' => $database->backupsInTrouble(),
        ];
    }
}
