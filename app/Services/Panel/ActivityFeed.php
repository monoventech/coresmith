<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\DatabaseType;
use App\Enums\DeploymentStatus;
use App\Enums\RedisRole;
use App\Http\Controllers\ApplicationDeployScriptController;
use App\Http\Controllers\ApplicationSetupController;
use App\Http\Controllers\ApplicationTagsController;
use App\Http\Controllers\ServerTagsController;
use App\Jobs\ApplyPhpLimits;
use App\Jobs\SyncApplicationCron;
use App\Models\Application;
use App\Models\CloudProvider;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Service;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\Backup;
use App\Services\Database\MysqlVersions;
use App\Services\Php\PhpLimits;
use App\Services\Runtime\Catalog;
use App\Services\Server\CertificateCheck;
use App\Services\Server\ReturningServer;
use App\Services\Teams\RouteKeys;
use App\Services\Teams\TeamAccess;
use App\Services\Updates\UpdateStatus;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

final class ActivityFeed
{
    public const PAGE = 25;

    private const QUIET = ['ssh_command_executed', 'authorized_keys_synced', SmartToggles::STARTED];

    private const PANEL_UPDATES = ['panel_updated', 'panel_update_rolled_back', 'panel_update_failed'];

    public const ALERTS = [
        'disk_pressure',
        'memory_pressure',
        'cpu_pressure',
        'load_pressure',
        'monitor_recovered',
        'app_not_answering',
        'app_answering',
        'cron_failed',
        'cron_missed',
        'cron_recovered',
        'app_oom_killed',
        'service_keeps_stopping',
        'service_not_running',
        'service_running_again',
        'service_oom_killed',
        'engine_not_running',
        'engine_crowded',
        'engine_running_again',
        'pool_not_running',
        'pool_running_again',
        'replica_stopped',
        'replica_failed',
        'replica_follows_again',
        'server_unreachable',
        'server_reachable',
        'certificate_expiring',
    ];

    /**
     * @return list<array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}>
     */
    public function forTeam(Team $team, int $limit = 5, ?User $viewer = null): array
    {
        if ($viewer !== null && !app(TeamAccess::class)->seesEverything($viewer, $team)) {
            $access = app(TeamAccess::class);
            $servers = $access->servers($viewer, $team)->get()->keyBy('id');
            $applications = $access->applications($viewer, $team)->with('server')->get()->keyBy('id');
            $databases = $access->databases($viewer, $team)->get()->keyBy('id');
            $services = $access->services($viewer, $team)->get()->keyBy('id');

            return $this->merge($servers, $applications, $databases, $services, collect(), $limit, panel: true)['rows'];
        }

        $servers = Server::withTrashed()->where('team_id', $team->getKey())->get()->keyBy('id');
        $applications = Application::withTrashed()->where('team_id', $team->getKey())->with(['server' => fn($query) => $query->withTrashed()])->get()->keyBy('id');
        $databases = ManagedDatabase::withTrashed()->where('team_id', $team->getKey())->get()->keyBy('id');
        $services = Service::withTrashed()->where('team_id', $team->getKey())->get()->keyBy('id');
        $accounts = CloudProvider::withTrashed()->where('team_id', $team->getKey())->get()->keyBy('id');

        return $this->merge($servers, $applications, $databases, $services, $accounts, $limit, panel: true)['rows'];
    }

    /**
     * @return list<array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}>
     */
    public function forServer(Server $server, int $limit = self::PAGE, ?User $viewer = null, bool $alerts = false): array
    {
        return $this->serverPage($server, 1, $limit, $viewer, $alerts)['rows'];
    }

    /**
     * @return array{rows: list<array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}>, more: bool}
     */
    public function serverPage(Server $server, int $page, int $limit = self::PAGE, ?User $viewer = null, bool $alerts = false): array
    {
        $team = $server->team;
        $access = app(TeamAccess::class);
        $narrowed = $viewer !== null && $team !== null && !$access->seesEverything($viewer, $team);
        $applications = Application::withTrashed()->where('server_id', $server->getKey())
            ->when($narrowed, fn($query) => $query->whereIn('id', $access->applications($viewer, $team)->withTrashed()->select('id')))
            ->with('server')->get()->keyBy('id');
        $databases = ManagedDatabase::withTrashed()->where('server_id', $server->getKey())
            ->when($narrowed, fn($query) => $query->whereIn('id', $access->databases($viewer, $team)->withTrashed()->select('id')))
            ->get()->keyBy('id');
        $services = Service::withTrashed()->where('server_id', $server->getKey())
            ->when($narrowed, fn($query) => $query->whereIn('id', $access->services($viewer, $team)->withTrashed()->select('id')))
            ->get()->keyBy('id');

        return $this->merge(collect([$server->getKey() => $server]), $applications, $databases, $services, collect(), $limit, alerts: $alerts, skip: (max(1, $page) - 1) * $limit);
    }

    /**
     * @param  Collection<string, Server>  $servers
     * @param  Collection<string, Application>  $applications
     * @param  Collection<string, ManagedDatabase>  $databases
     * @param  Collection<string, Service>  $services
     * @param  Collection<string, CloudProvider>  $accounts
     * @return array{rows: list<array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}>, more: bool}
     */
    private function merge(Collection $servers, Collection $applications, Collection $databases, Collection $services, Collection $accounts, int $limit, bool $panel = false, bool $alerts = false, int $skip = 0): array
    {
        $rows = [];
        $window = $skip + $limit + 1;

        $activities = Activity::query()
            ->whereNotIn('description', self::QUIET)
            ->when($alerts, fn($query) => $query->whereIn('description', self::ALERTS))
            ->where(function ($query) use ($servers, $applications, $databases, $services, $accounts, $panel): void {
                $query->where(fn($inner) => $inner->where('subject_type', (new Server)->getMorphClass())->whereIn('subject_id', $servers->keys()))
                    ->orWhere(fn($inner) => $inner->where('subject_type', (new Application)->getMorphClass())->whereIn('subject_id', $applications->keys()))
                    ->orWhere(fn($inner) => $inner->where('subject_type', (new ManagedDatabase)->getMorphClass())->whereIn('subject_id', $databases->keys()))
                    ->orWhere(fn($inner) => $inner->where('subject_type', (new Service)->getMorphClass())->whereIn('subject_id', $services->keys()))
                    ->orWhere(fn($inner) => $inner->where('subject_type', (new CloudProvider)->getMorphClass())->whereIn('subject_id', $accounts->keys()));

                if ($panel) {
                    $query->orWhere(fn($inner) => $inner->whereNull('subject_type')->whereIn('description', self::PANEL_UPDATES));
                }
            })
            ->latest('created_at')
            ->latest('id')
            ->limit($window)
            ->get();

        $connections = $this->relinkedTo($activities);

        foreach ($activities as $activity) {
            $row = match (true) {
                $activity->subject_type === null => $this->describePanel($activity),
                $activity->subject_type === (new CloudProvider)->getMorphClass() => $this->describeAccount($activity, $accounts->get($activity->subject_id)),
                $activity->subject_type === (new Service)->getMorphClass() => $this->describeService($activity, $services->get($activity->subject_id)),
                default => $this->describe($activity, $servers, $applications, $databases, $connections),
            };

            if ($row !== null) {
                $rows[] = $row;
            }
        }

        $deployments = Deployment::query()
            ->whereIn('application_id', $alerts ? [] : $applications->keys())
            ->whereNot('status', DeploymentStatus::Cancelled->value)
            ->whereNotNull('started_at')
            ->latest('started_at')
            ->latest('id')
            ->limit($window)
            ->get();

        foreach ($deployments as $deployment) {
            $application = $applications->get($deployment->application_id);

            if ($application !== null) {
                $rows[] = $this->deployment($deployment, $application);
            }
        }

        usort($rows, static fn(array $a, array $b): int => strcmp($b['at'], $a['at']));

        return ['rows' => array_slice($rows, $skip, $limit), 'more' => count($rows) > $skip + $limit];
    }

    /**
     * @return array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}|null
     */
    private function describePanel(Activity $activity): ?array
    {
        $properties = $activity->properties?->toArray() ?? [];
        $to = (string) ($properties['to'] ?? '');
        $from = (string) ($properties['from'] ?? '');
        $step = lcfirst(UpdateStatus::STEPS[(string) ($properties['step'] ?? '')] ?? 'updating');

        $text = match ($activity->description) {
            'panel_updated' => ($properties['trigger'] ?? null) === 'auto'
                ? "Auto-update applied, Coresmith v{$to}, backup taken, health check passed"
                : "Coresmith updated to v{$to}, backup taken, health check passed",
            'panel_update_rolled_back' => "Coresmith update to v{$to} failed while {$step}, rolled back to v{$from}",
            'panel_update_failed' => "Coresmith update to v{$to} failed and needs attention",
            default => null,
        };

        return $text === null ? null : $this->row($activity->created_at, [$this->text($text)], route('settings.general'));
    }

    /**
     * @return array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}|null
     */
    private function describeAccount(Activity $activity, ?CloudProvider $account): ?array
    {
        $properties = $activity->properties?->toArray() ?? [];
        $provider = (string) ($properties['provider'] ?? $account?->type->label());
        $name = (string) ($properties['name'] ?? $account?->name);

        $parts = match ($activity->description) {
            'cloud_provider_connected' => [$this->text($provider . ' connected as '), $this->mono($name)],
            'cloud_provider_token_replaced' => [$this->text('Token replaced for '), $this->mono($name)],
            'cloud_provider_removed' => [$this->text($provider . ' account '), $this->mono($name), $this->text(' removed')],
            default => null,
        };

        return $parts === null ? null : $this->row($activity->created_at, $parts, route('cloud-providers.index'));
    }

    /**
     * @return array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}
     */
    private function deployment(Deployment $deployment, Application $application): array
    {
        $release = Formats::release($deployment->release);
        $href = route('servers.applications.deployments.show', [app(RouteKeys::class)->server($application->server_id), $application, $deployment]);

        return match ($deployment->status) {
            DeploymentStatus::Succeeded => $this->row($deployment->finished_at ?? $deployment->started_at, [
                $this->mono($application->name),
                $this->text(' deployed to ' . $application->server?->name . ($deployment->tag ? ', ' . $deployment->tag : ($release ? ', ' . $release : '')) . ', zero downtime'),
            ], $href),
            DeploymentStatus::Failed => $this->row($deployment->finished_at ?? $deployment->started_at, [
                $this->text('Deploy failed, '),
                $this->mono($application->name),
                $this->text(', the current release kept serving'),
            ], $href),
            default => $this->row($deployment->started_at, [
                $this->text('Deploy started, '),
                $this->mono($application->name),
                $this->text(implode(', ', array_filter([$release ? ' release ' . $release : null, $deployment->branch ? 'branch ' . $deployment->branch : null]))),
            ], $href),
        };
    }

    /**
     * @param  Collection<int, Activity>  $activities
     * @return Collection<string, string>
     */
    private function relinkedTo(Collection $activities): Collection
    {
        $ids = $activities->where('description', 'application_relinked')
            ->map(fn(Activity $activity): mixed => $activity->properties?->get('to'))
            ->filter(fn(mixed $id): bool => is_string($id) && $id !== '')
            ->unique()
            ->values();

        return $ids->isEmpty() ? collect() : SourceProvider::withTrashed()->whereIn('id', $ids)->pluck('name', 'id');
    }

    /**
     * @return array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}|null
     */
    private function describeService(Activity $activity, ?Service $service): ?array
    {
        $properties = $activity->properties?->toArray() ?? [];
        $name = $this->mono($service?->name);

        $parts = match ($activity->description) {
            'service_added' => [$this->text('Service '), $name, $this->text(' added')],
            'service_ready' => [$this->text('Service '), $name, $this->text(' set up')],
            'service_setup_failed' => [$this->text("Couldn't set up "), $name],
            'service_started' => [$name, $this->text(' started' . $this->cancelledBy($properties['by'] ?? null))],
            'service_stopped' => [$name, $this->text(' stopped' . $this->cancelledBy($properties['by'] ?? null))],
            'service_restarted' => [$name, $this->text(' restarted' . $this->cancelledBy($properties['by'] ?? null))],
            'service_changed' => [$this->text('Settings of '), $name, $this->text(' changed' . $this->cancelledBy($properties['by'] ?? null))],
            'service_keeps_stopping' => [$name, $this->text(' keeps stopping')],
            'service_not_running' => [$name, $this->text(" isn't running")],
            'service_running_again' => [$name, $this->text(' running again')],
            'service_oom_killed' => [$name, $this->text(' went over its ' . Formats::size((int) ($properties['limit_mb'] ?? 0)) . ' memory limit, and the process using the most was stopped')],
            'service_terminal_opened' => [$this->text('Terminal opened as '), $name, $this->text($this->cancelledBy($properties['by'] ?? null))],
            'service_deleted' => [$this->text('Service '), $name, $this->text(' deleted')],
            default => null,
        };

        $href = $service === null || $service->trashed() ? null : route('servers.services.show', [app(RouteKeys::class)->server($service->server_id), $service]);

        return $parts === null ? null : $this->row($activity->created_at, $parts, $href);
    }

    /**
     * @param  Collection<string, Server>  $servers
     * @param  Collection<string, Application>  $applications
     * @param  Collection<string, ManagedDatabase>  $databases
     * @param  Collection<string, string>  $connections
     * @return array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}|null
     */
    private function describe(Activity $activity, Collection $servers, Collection $applications, Collection $databases, Collection $connections): ?array
    {
        $properties = $activity->properties?->toArray() ?? [];
        $server = $servers->get($activity->subject_id);
        $application = $applications->get($activity->subject_id);
        $database = $databases->get($activity->subject_id);

        $serverHref = $server !== null && !$server->trashed() ? route('servers.show', $server) : null;
        $applicationHref = $application !== null && !$application->trashed() ? route('servers.applications.show', [app(RouteKeys::class)->server($application->server_id), $application]) : null;

        $parts = match ($activity->description) {
            'server_added' => [$this->mono($server?->name), $this->text(' added to Coresmith, waiting for its key')],
            'server_creation_started' => [$this->mono($server?->name), $this->text(' is being created at ' . ($properties['provider'] ?? 'its provider') . ', ' . ($properties['size'] ?? '') . ' in ' . ($properties['region'] ?? ''))],
            'server_created_at_provider' => [$this->mono($server?->name), $this->text(' created at ' . ($properties['provider'] ?? 'its provider') . $this->took($properties['seconds'] ?? null) . ', checking it before provisioning')],
            'server_creation_failed' => [$this->text('Creating '), $this->mono($server?->name), $this->text(' at ' . ($properties['provider'] ?? 'its provider') . ' failed')],
            'server_destroyed' => [$this->mono($server?->name), $this->text(' destroyed at ' . ($properties['provider'] ?? 'its provider') . ', billing for it stopped')],
            'server_destroy_failed' => [$this->text('Destroying '), $this->mono($server?->name), $this->text(' at ' . ($properties['provider'] ?? 'its provider') . ' failed')],
            'server_provisioned' => [$this->mono($server?->name), $this->text(' provisioned and hardened' . $this->took($properties['duration_seconds'] ?? null))],
            'server_renamed' => [$this->text('Server renamed to '), $this->mono($server?->name)],
            ServerTagsController::CHANGED => [$this->text('Tags on '), $this->mono($server?->name), $this->text(($properties['to'] ?? []) === [] ? ' cleared' : ' set to ' . implode(', ', array_map('strval', (array) $properties['to'])))],
            'runtime_updated' => [
                $this->text(($properties['runtime'] ?? 'A runtime') . ' ' . ($properties['from'] ?? '') . ' updated to ' . ($properties['to'] ?? '') . ' on '),
                $this->mono($server?->name),
                $this->text((int) ($properties['apps'] ?? 0) === 1 ? ', 1 app deploying' : ', ' . (int) ($properties['apps'] ?? 0) . ' apps deploying'),
            ],
            'runtime_removed' => [$this->text(($properties['runtime'] ?? 'A runtime') . ' ' . ($properties['version'] ?? '') . ' removed from '), $this->mono($server?->name)],
            'runtime_update_failed' => [
                $this->text(($properties['runtime'] ?? 'A runtime') . ' ' . ($properties['to'] ?? '') . " couldn't be installed on "),
                $this->mono($server?->name),
                $this->text(is_string($properties['reason'] ?? null) ? ': ' . $properties['reason'] : ', so no app was deployed'),
            ],
            'server_rebooted' => [$this->mono($server?->name), $this->text(' rebooted, and its apps started again')],
            'server_reboot_requested' => [$this->text(($properties['via'] ?? 'Its provider') . ' accepted a reboot of '), $this->mono($server?->name)],
            'server_reboot_failed' => [$this->mono($server?->name), $this->text(' did not reboot. ' . ($properties['reason'] ?? 'The provider did not answer.'))],
            'engine_not_running' => [$this->text(($properties['engine'] ?? 'A database engine') . ' on '), $this->mono($server?->name), $this->text(" isn't running")],
            'engine_crowded' => [$this->text(($properties['engine'] ?? 'A database engine') . ' on '), $this->mono($server?->name), $this->text(is_int($properties['open'] ?? null) && is_int($properties['most'] ?? null) ? " has {$properties['open']} of {$properties['most']} connections open" : ' is out of connections')],
            'engine_running_again' => [$this->text(($properties['engine'] ?? 'A database engine') . ' on '), $this->mono($server?->name), $this->text(' running again')],
            'pool_not_running' => [$this->text('Connection pooling on '), $this->mono($server?->name), $this->text(' stopped')],
            'pool_running_again' => [$this->text('Connection pooling on '), $this->mono($server?->name), $this->text(' is running again')],
            'replica_made' => [$this->text('Replica of ' . ($properties['engine'] ?? 'a database engine') . ' on '), $this->mono($server?->name), $this->text(' made on '), $this->mono((string) ($properties['on'] ?? ''))],
            'replica_stopped' => [$this->text('Replica of ' . ($properties['engine'] ?? 'a database engine') . ' on '), $this->mono($server?->name), $this->text(' stopped following on '), $this->mono((string) ($properties['on'] ?? ''))],
            'replica_failed' => [$this->text("Couldn't copy " . ($properties['engine'] ?? 'a database engine') . ' from '), $this->mono($server?->name), $this->text(' to '), $this->mono((string) ($properties['on'] ?? ''))],
            'replica_not_removed' => [$this->text("Couldn't remove the replica of " . ($properties['engine'] ?? 'a database engine') . ' on '), $this->mono($server?->name), $this->text(' from '), $this->mono((string) ($properties['on'] ?? ''))],
            'replica_follows_again' => [$this->text('Replica of ' . ($properties['engine'] ?? 'a database engine') . ' on '), $this->mono($server?->name), $this->text(' is up to date again')],
            'replica_switched' => [$this->text(($properties['engine'] ?? 'A database engine') . ' moved from '), $this->mono((string) ($properties['from'] ?? '')), $this->text(' to '), $this->mono((string) ($properties['to'] ?? ''))],
            'replica_not_switched' => [$this->text("Couldn't switch " . ($properties['engine'] ?? 'a database engine') . ' from '), $this->mono($server?->name), $this->text(' to '), $this->mono((string) ($properties['on'] ?? ''))],
            'replica_removed' => [$this->text('Replica of ' . ($properties['engine'] ?? 'a database engine') . ' on '), $this->mono($server?->name), $this->text(' removed from '), $this->mono((string) ($properties['on'] ?? ''))],
            'engine_started' => [$this->text(($properties['engine'] ?? 'A database engine') . ' on '), $this->mono($server?->name), $this->text(' started')],
            'engine_settings_changed' => [$this->text(($properties['engine'] ?? 'A database engine') . ' on '), $this->mono($server?->name), $this->text(' set to ' . (int) ($properties['memory_mb'] ?? 0) . ' MB of memory and ' . (int) ($properties['max_connections'] ?? 0) . ' connections')],
            'engine_upgraded' => [$this->text(($properties['engine'] ?? 'A database engine') . ' on '), $this->mono($server?->name), $this->text(' upgraded from ' . $this->major($properties, 'from') . ' to ' . $this->major($properties, 'to'))],
            'engine_upgrade_failed' => [$this->text("Couldn't upgrade " . ($properties['engine'] ?? 'a database engine') . ' on '), $this->mono($server?->name), $this->text(' to ' . $this->major($properties, 'to'))],
            'engine_went_back' => [$this->text(($properties['engine'] ?? 'A database engine') . ' on '), $this->mono($server?->name), $this->text(' went back from ' . $this->major($properties, 'from') . ' to ' . $this->major($properties, 'to'))],
            'engine_return_failed' => [$this->text(($properties['engine'] ?? 'A database engine') . ' on '), $this->mono($server?->name), $this->text(" couldn't go back to " . $this->major($properties, 'to'))],
            'query_stats_turned_on' => [$this->text(($properties['engine'] ?? 'A database engine') . ' on '), $this->mono($server?->name), $this->text(' set to keep track of its queries')],
            'server_resized' => [$this->mono($server?->name), $this->text(' resized from ' . ($properties['from'] ?? 'its old size') . ' to ' . ($properties['to'] ?? 'a new size'))],
            'server_resize_failed' => [$this->text('Resizing '), $this->mono($server?->name), $this->text(' failed')],
            'server_audited' => [$this->text('Pre-provisioning check on '), $this->mono($server?->name), $this->text(', ' . (int) ($properties['blockers'] ?? 0) . ' blocking, ' . (int) ($properties['warnings'] ?? 0) . ' to review')],
            'provisioning_retried' => [$this->text('Provisioning resumed on '), $this->mono($server?->name), $this->text(' from phase ' . (int) ($properties['phase'] ?? 1))],
            'provisioning_restarted' => [$this->text('Provisioning started over on '), $this->mono($server?->name)],
            'audit_fix_applied' => [$this->mono((string) ($properties['service'] ?? '')), $this->text(' stopped and disabled on '), $this->mono($server?->name), $this->text(' so Coresmith can take ports 80 and 443')],
            'server_detached' => [$this->mono($server?->name), $this->text(' detached, the VM itself is untouched')],
            'server_returned' => [$this->mono($server?->name), $this->text(' is back' . (($back = ReturningServer::describe($properties)) === null ? '' : " with {$back}"))],
            'removed_apps_cleared' => [$this->text('Folders cleared on '), $this->mono($server?->name), $this->text(' for ' . (int) ($properties['apps'] ?? 0) . ' apps removed over 7 days ago')],
            'deleted_databases_cleared' => [$this->text('Backups cleared on '), $this->mono($server?->name), $this->text(' for ' . (int) ($properties['databases'] ?? 0) . ((int) ($properties['databases'] ?? 0) === 1 ? ' database' : ' databases') . ' deleted over 7 days ago')],
            'releases_pruned' => [$this->text('Old releases pruned on '), $this->mono($server?->name), $this->text(', ' . (int) ($properties['removed'] ?? 0) . ' removed')],
            'disk_pressure' => ($properties['level'] ?? 'warning') === 'critical'
                ? [$this->text('Disk at ' . (int) ($properties['percent'] ?? 0) . '% on '), $this->mono($server?->name), $this->text(', deploys are paused until space is freed')]
                : [$this->text('Disk warning, '), $this->mono($server?->name), $this->text(' at ' . (int) ($properties['percent'] ?? 0) . '%, consider pruning old releases')],
            'memory_pressure' => [$this->text('Memory warning, '), $this->mono($server?->name), $this->text(' at ' . (int) ($properties['percent'] ?? 0) . '%' . $this->lasting($properties['minutes'] ?? null, ' for three minutes'))],
            'cpu_pressure' => [$this->text('Processor warning, '), $this->mono($server?->name), $this->text(' at ' . (int) ($properties['percent'] ?? 0) . '%' . $this->lasting($properties['minutes'] ?? null))],
            'load_pressure' => [$this->text('Load warning, '), $this->mono($server?->name), $this->text(' at ' . number_format((float) ($properties['load'] ?? 0), 2) . ' per core' . $this->lasting($properties['minutes'] ?? null))],
            'monitor_recovered' => [$this->text($this->recovered($properties['kind'] ?? null) . ' back to normal on '), $this->mono($server?->name), $this->text(is_numeric($properties['minutes'] ?? null) ? ' after ' . $this->span((int) $properties['minutes']) : '')],
            'provisioning_failed' => [$this->text('Provisioning stopped on '), $this->mono($server?->name), $this->text(' at phase ' . (int) ($properties['phase'] ?? 1) . ', ' . ($properties['name'] ?? 'Provisioning'))],
            'firewall_rule_changed' => [$this->text('Firewall ' . ($properties['action'] ?? 'changed') . ' port ' . ($properties['port'] ?? '') . ' on '), $this->mono($server?->name)],
            'terminal_opened' => [$this->text(($properties['mode'] ?? '') === 'root' ? 'Root terminal opened on ' : 'Terminal opened as ' . ($properties['app'] ?? 'an app') . "'s user on "), $this->mono($server?->name), $this->text($this->cancelledBy($properties['by'] ?? null))],
            'terminal_ended' => ($properties['reason'] ?? '') === 'failed' && (int) ($properties['minutes'] ?? 0) === 0
                ? [$this->text("A terminal couldn't open on "), $this->mono($server?->name)]
                : [$this->text(is_string($properties['by'] ?? null) && $properties['by'] !== '' ? $properties['by'] . "'s terminal on " : 'Terminal on '), $this->mono($server?->name), $this->text(' ended ' . $this->terminalEnding($properties))],
            'terminal_changed' => [$this->text('A terminal session on '), $this->mono($server?->name), $this->text(' changed ' . $this->terminalChanges((array) ($properties['changes'] ?? [])) . $this->cancelledBy($properties['by'] ?? null))],
            'tunnel_opened' => [$this->text('Visitors reach '), $this->mono($server?->name), $this->text(' through Cloudflare now, over IPv4 and IPv6')],
            'tunnel_closed' => [$this->text('Visitors reach '), $this->mono($server?->name), $this->text(' directly again, not through Cloudflare')],
            'server_unreachable' => [$this->mono($server?->name), $this->text(' stopped answering over SSH')],
            'server_reachable' => [$this->mono($server?->name), $this->text(' answering again' . $this->after($properties['seconds'] ?? null))],
            'ssh_host_key_changed' => [$this->mono($server?->name), $this->text(' presented a different host key, operations paused')],
            'ssh_host_key_accepted' => [$this->text('New host key trusted on '), $this->mono($server?->name)],
            'ssh_host_key_rejected' => [$this->text('Host key change dismissed on '), $this->mono($server?->name)],
            'apparmor_profiles_in_complain_mode' => [$this->text('AppArmor has ' . (int) ($properties['profiles_in_complain_mode'] ?? 0) . ' profiles in complain mode on '), $this->mono($server?->name)],
            'application_created' => [$this->mono($application?->name), $this->text(' created on ' . $application?->server?->name)],
            'application_renamed' => is_string($properties['from'] ?? null) && is_string($properties['to'] ?? null)
                ? [$this->mono($properties['from']), $this->text(' renamed to '), $this->mono($properties['to'])]
                : [$this->text('App renamed to '), $this->mono($application?->name)],
            'application_removed' => [$this->mono($application?->name), $this->text(' stopped and detached from ' . $application?->server?->name)],
            'application_moving' => [$this->mono($application?->name), $this->text(' moving from '), $this->mono((string) ($properties['from'] ?? '')), $this->text(' to '), $this->mono((string) ($properties['to'] ?? ''))],
            'application_moved' => [$this->mono($application?->name), $this->text(' moved from '), $this->mono((string) ($properties['from'] ?? '')), $this->text(' to '), $this->mono((string) ($properties['to'] ?? ''))],
            'application_move_failed' => [$this->mono($application?->name), $this->text(" couldn't move to "), $this->mono((string) ($properties['to'] ?? '')), $this->text(' and stays on '), $this->mono((string) ($properties['from'] ?? ''))],
            'application_move_cancelled' => [$this->mono($application?->name), $this->text(' stays on '), $this->mono((string) ($properties['from'] ?? '')), $this->text(', its move to '), $this->mono((string) ($properties['to'] ?? '')), $this->text(' was cancelled')],
            'application_move_finished' => ($properties['left'] ?? false) === true
                ? [$this->mono((string) ($properties['from'] ?? '')), $this->text(' never answered, so the old copy of '), $this->mono($application?->name), $this->text(' is still there')]
                : [$this->text('The old copy of '), $this->mono($application?->name), $this->text(' was removed from '), $this->mono((string) ($properties['from'] ?? ''))],
            'default_domain_dropped' => [$this->mono($application?->name), $this->text(' no longer answers at '), $this->mono((string) ($properties['domain'] ?? '')), $this->text(", since the default domain doesn't reach "), $this->mono((string) ($properties['server'] ?? ''))],
            'deployment_cancelled' => [$this->text('Deploy cancelled, '), $this->mono($application?->name), $this->text($this->cancelledBy($properties['by'] ?? null) . ', nothing changed')],
            'application_renewed' => [$this->mono($application?->name), $this->text(($properties['started'] ?? true) === true ? ' restarted with its new settings' : ' has its new settings for when it starts')],
            'application_not_renewed' => [$this->mono($application?->name), $this->text(($properties['kept'] ?? false) === true ? " couldn't restart with its new settings, so it keeps the older ones" : " couldn't restart with its new settings")],
            'application_rolled_back' => [$this->mono($application?->name), $this->text(' rolled back to ' . Formats::release($properties['to'] ?? null) . ', no rebuild')],
            'application_relinked' => [
                $this->mono($application?->name),
                $this->text(' now clones '),
                $this->mono((string) ($properties['repository'] ?? '')),
                ...($connections->has($properties['to'] ?? '') ? [$this->text(' through GitHub on '), $this->mono($connections->get($properties['to']))] : [$this->text(' through another GitHub connection')]),
            ],
            RollbackHistory::WORKER_DID_NOT_START => [$this->mono($application?->name), $this->text(' rolled back to ' . Formats::release($properties['to'] ?? null) . ', but ' . ($properties['worker'] ?? 'a worker') . ' did not start. Open the app to see why.')],
            'rollback_blocked' => [$this->mono($application?->name), $this->text(' wasn\'t rolled back, because a deploy was running. Roll back again once it finishes.')],
            'rollback_processes_failed' => [$this->mono($application?->name), $this->text(' rolled back to ' . Formats::release($properties['to'] ?? null) . ', but its processes did not start. Open the app to see why, then deploy a release that starts.')],
            'application_stopped' => [$this->mono($application?->name), $this->text(' stopped, visitors see the maintenance page')],
            'application_started' => [$this->mono($application?->name), $this->text(' started again')],
            'process_restarted' => [$this->text('Restarted ' . ($properties['process'] ?? 'a process') . ' for '), $this->mono($application?->name)],
            'certificate_expiring' => [$this->text('Certificate for '), $this->mono((string) ($properties['domain'] ?? '')), $this->text(' on '), $this->mono($application?->name), $this->text(' ' . CertificateCheck::expiry((int) ($properties['days'] ?? 0)))],
            'app_oom_killed' => [$this->mono($application?->name), $this->text(' ' . ($properties['process'] ?? 'a') . ' process killed for going over its ' . (int) ($properties['limit_mb'] ?? 0) . ' MB memory limit and was started again')],
            'app_not_answering' => [$this->mono($application?->name), $this->text((is_numeric($properties['status'] ?? null) ? ' answered ' . (int) $properties['status'] : ' stopped answering') . ' at ' . ($properties['domain'] ?? 'its domain'))],
            'cron_failed' => [$this->mono($application?->name), $this->text(' cron job '), $this->mono((string) ($properties['job'] ?? '')), $this->text(' failed with exit code ' . (int) ($properties['exit'] ?? 1))],
            'cron_missed' => [$this->mono($application?->name), $this->text(' cron job '), $this->mono((string) ($properties['job'] ?? '')), $this->text(" didn't run when it was due")],
            'cron_recovered' => [$this->mono($application?->name), $this->text(' cron job '), $this->mono((string) ($properties['job'] ?? '')), $this->text(' ran without an error again')],
            'app_answering' => [$this->mono($application?->name), $this->text(' answering again' . (is_numeric($properties['minutes'] ?? null) ? ' after ' . $this->span((int) $properties['minutes']) : ''))],
            'runtime_eol_chosen' => [$this->mono($application?->name), $this->text(' was added on ' . app(Catalog::class)->label((string) ($properties['runtime'] ?? '')) . ' ' . ($properties['line'] ?? '') . ', which no longer gets security fixes')],
            CronJobs::ADDED => [$this->text('Cron job added to '), $this->mono($application?->name), $this->text(', ' . CronSchedule::phrase((string) ($properties['schedule'] ?? ''), $application === null ? 'UTC' : CronJobs::timezone($application)))],
            CronJobs::UPDATED => [$this->text('Cron job changed on '), $this->mono($application?->name), $this->text(', runs ' . CronSchedule::phrase((string) ($properties['schedule'] ?? ''), $application === null ? 'UTC' : CronJobs::timezone($application)))],
            CronJobs::REMOVED => [$this->text('Cron job removed from '), $this->mono($application?->name)],
            SyncApplicationCron::FAILED => [$this->text("Couldn't write the cron jobs for "), $this->mono($application?->name), $this->text('. ' . ($properties['error'] ?? 'The server did not respond.'))],
            'maintenance_enabled' => [$this->text('Maintenance page turned on for '), $this->mono($application?->name)],
            'maintenance_disabled' => [$this->text('Maintenance page turned off for '), $this->mono($application?->name)],
            'environment_updated' => [$this->text('Environment updated on '), $this->mono($application?->name)],
            'migrations_changed' => ($properties['on'] ?? false)
                ? [$this->text('Migrations turned on for '), $this->mono($application?->name), $this->text(', from the next deploy')]
                : [$this->text('Migrations turned off for '), $this->mono($application?->name), $this->text(', deploys skip them')],
            'application_filed' => [$this->mono($application?->name), $this->text($this->filing($properties))],
            ApplicationSetupController::CHANGED => [$this->text('Setup changed on '), $this->mono($application?->name), $this->text(': ' . Str::of(collect((array) ($properties['changed'] ?? []))->map(fn(mixed $field): string => ApplicationSetupController::LABELS[(string) $field] ?? (string) $field)->join(', ', ' and '))->value())],
            ApplicationDeployScriptController::CHANGED => [$this->text('Deploy script for '), $this->mono($application?->name), $this->text(($properties['custom'] ?? false) ? ' changed, the next deploy runs it' : " is back to Coresmith's default")],
            ApplicationTagsController::CHANGED => [$this->text('Tags on '), $this->mono($application?->name), $this->text(($properties['to'] ?? []) === [] ? ' cleared' : ' set to ' . implode(', ', array_map('strval', (array) $properties['to'])))],
            'toggle_changed' => match (true) {
                ($properties['toggle'] ?? null) !== SmartToggles::AUTO_DEPLOY => [$this->text('Smart toggle ' . (($properties['on'] ?? false) ? 'enabled' : 'disabled') . ', ' . ($properties['label'] ?? 'a toggle') . ' on '), $this->mono($application?->name), $this->text(', no deployment needed')],
                (bool) ($properties['on'] ?? false) => [$this->text('Auto deploy turned on for '), $this->mono($application?->name), $this->text(', it deploys the branch if the live release is behind')],
                default => [$this->text('Auto deploy turned off for '), $this->mono($application?->name)],
            },
            ApplyPhpLimits::CHANGED => [$this->text('PHP limits changed on '), $this->mono($application?->name), $this->text(': ' . PhpLimits::sentence((array) ($properties['to'] ?? [])))],
            ApplyPhpLimits::FAILED => [$this->text("Couldn't apply the PHP limits on "), $this->mono($application?->name), $this->text(', ' . ($properties['error'] ?? 'the server did not respond'))],
            'processes_sync_failed' => [$this->text('Couldn\'t apply the process change on '), $this->mono($application?->name), $this->text(', ' . ($properties['error'] ?? 'the server did not respond'))],
            SmartToggles::START_FAILED => ($properties['toggle'] ?? null) === SmartToggles::INERTIA_SSR
                ? [$this->text('Inertia SSR did not start on '), $this->mono($application?->name), $this->text(', pages render in the browser until the next deploy')]
                : [$this->text(($properties['label'] ?? 'A worker') . ' did not start on '), $this->mono($application?->name), $this->text(', so its toggle is off again')],
            'domain_added' => [$this->mono((string) ($properties['domain'] ?? '')), $this->text(' added to '), $this->mono($application?->name)],
            'domain_removed' => [$this->mono((string) ($properties['domain'] ?? '')), $this->text(' removed from '), $this->mono($application?->name)],
            'domain_redirect_added' => [$this->mono((string) ($properties['twin'] ?? '')), $this->text(' now redirects to '), $this->mono((string) ($properties['domain'] ?? ''))],
            'domain_redirect_removed' => [$this->mono((string) ($properties['twin'] ?? '')), $this->text(' no longer redirects to '), $this->mono((string) ($properties['domain'] ?? ''))],
            'default_domain_given' => [$this->mono($application?->name), $this->text(' now answers at '), $this->mono((string) ($properties['domain'] ?? ''))],
            'default_domain_taken' => [$this->mono((string) ($properties['domain'] ?? '')), $this->text(' is in use somewhere else, so '), $this->mono($application?->name), $this->text(' no longer answers at it')],
            'port_block_moved' => [$this->mono($application?->name), $this->text(' moved to ports ' . (int) ($properties['to'] ?? 0) . '–' . ((int) ($properties['to'] ?? 0) + 9) . ', ' . ($properties['process'] ?? 'another process') . ' already listens on ' . (int) ($properties['port'] ?? 0))],
            'webhook_signature_rejected' => [$this->text((int) ($properties['count'] ?? 1) > 1 ? ((int) $properties['count']) . ' webhooks with a bad signature were rejected' : 'A webhook with a bad signature was rejected')],
            'database_created' => [$this->text('Database '), $this->mono($database?->name), $this->text(' created')],
            'database_creation_failed' => [$this->text("Couldn't create "), $this->mono($database?->name)],
            'database_connected' => [$this->mono($application?->name), $this->text(' connected to '), $this->mono((string) ($properties['database'] ?? ''))],
            'database_not_switched' => [$this->mono($application?->name), $this->text(" didn't switch to "), $this->mono((string) ($properties['to'] ?? ''))],
            'database_disconnected' => [$this->mono($application?->name), $this->text(' no longer connected to '), $this->mono((string) ($properties['database'] ?? ''))],
            'object_storage_connected' => [$this->mono($application?->name), $this->text(' keeps its buckets in '), $this->mono((string) ($properties['bucket'] ?? ''))],
            'object_storage_disconnected' => [$this->mono($application?->name), $this->text(' no longer keeps its buckets in '), $this->mono((string) ($properties['bucket'] ?? ''))],
            'database_backed_up' => [$this->text('Backup taken of '), $this->mono($database?->name)],
            'database_backup_downloaded' => [$this->text('Backup of '), $this->mono($database->name ?? (string) ($properties['database'] ?? '')), $this->text(' downloaded')],
            'history_turned_on' => [$this->text('Going back in time turned on for ' . ($properties['engine'] ?? 'PostgreSQL') . ' on '), $this->mono($server?->name)],
            'history_turned_off' => [$this->text('Going back in time turned off for ' . ($properties['engine'] ?? 'PostgreSQL') . ' on '), $this->mono($server?->name)],
            'database_rebuilt' => [$this->mono($database?->name), $this->text(' made from '), $this->mono((string) ($properties['of'] ?? '')), $this->text(' as it was at ' . Backup::moment((string) ($properties['at'] ?? '')))],
            'database_restored' => [$this->mono($database->name ?? (string) ($properties['database'] ?? '')), $this->text(' restored from the backup of ' . Backup::at((string) ($properties['from'] ?? ''))->format('M j, H:i'))],
            'database_restore_failed' => [$this->text("Couldn't restore "), $this->mono($database->name ?? (string) ($properties['database'] ?? '')), $this->text(' from the backup of ' . Backup::at((string) ($properties['from'] ?? ''))->format('M j, H:i'))],
            'database_went_back' => [$this->mono($database->name ?? (string) ($properties['database'] ?? '')), $this->text(' holds what was there at ' . Backup::moment((string) ($properties['from'] ?? '')))],
            'database_back_failed' => [$this->text("Couldn't make "), $this->mono($database->name ?? (string) ($properties['database'] ?? '')), $this->text(' as it was at ' . Backup::moment((string) ($properties['from'] ?? '')))],
            'database_imported' => [$this->text('Data from '), $this->mono((string) ($properties['from'] ?? '')), $this->text(' imported into '), $this->mono($database->name ?? (string) ($properties['database'] ?? ''))],
            'database_import_failed' => [$this->text("Couldn't import data into "), $this->mono($database->name ?? (string) ($properties['database'] ?? '')), $this->text(' from '), $this->mono((string) ($properties['from'] ?? ''))],
            'sqlite_backups_stopped' => [$this->text('Backups of '), $this->mono((string) ($properties['database'] ?? '')), $this->text(' stopped, its files are gone')],
            'database_copied' => [$this->mono($database?->name), $this->text(' created from a backup of '), $this->mono((string) ($properties['of'] ?? ''))],
            'database_test_copied' => [$this->mono($database?->name), $this->text(' made as a test copy of '), $this->mono((string) ($properties['of'] ?? '')), $this->text($this->hidden((int) ($properties['hides'] ?? 0)))],
            'database_test_refreshed' => [$this->mono($database?->name), $this->text(' refreshed from '), $this->mono((string) ($properties['of'] ?? '')), $this->text($this->hidden((int) ($properties['hides'] ?? 0)))],
            'database_deleted' => [$this->text('Database '), $this->mono($database?->name), $this->text(' deleted')],
            'database_backups_deleted' => [$this->text('Backups of '), $this->mono($database?->name), $this->text(' deleted')],
            'database_filed' => [$this->text('Database '), $this->mono($database?->name), $this->text($this->filing($properties))],
            'database_moved_off_shared_redis' => [$this->mono($database?->name), $this->text(' moved to a Redis of its own on port ' . (int) ($properties['port'] ?? 0))],
            'shared_redis_turned_off' => [$this->text('Shared Redis turned off on '), $this->mono($server?->name)],
            'database_password_shown' => [$this->text('Password of '), $this->mono($database?->name), $this->text(' shown')],
            'database_password_read' => [$this->text('Password of '), $this->mono($database?->name), $this->text(' read with the token '), $this->mono($properties['token'] ?? null)],
            'database_password_rotated' => [$this->text('Password of '), $this->mono($database?->name), $this->text(' rotated')],
            'database_extension_turned_on' => [$this->text(($properties['extension'] ?? 'An extension') . ' turned on for '), $this->mono($database?->name)],
            'database_extension_turned_off' => [$this->text(($properties['extension'] ?? 'An extension') . ' turned off for '), $this->mono($database?->name)],
            'database_user_added' => [$this->text('User '), $this->mono($properties['user'] ?? null), $this->text(' added to '), $this->mono($database?->name), $this->text(isset($properties['access']) ? ', ' . strtolower((string) $properties['access']) : '')],
            'database_user_password_rotated' => [$this->text('Password of '), $this->mono($properties['user'] ?? null), $this->text(' on '), $this->mono($database?->name), $this->text(' rotated')],
            'database_user_removed' => [$this->text('User '), $this->mono($properties['user'] ?? null), $this->text(' removed from '), $this->mono($database?->name)],
            'database_data_opened' => [$this->text('Data of '), $this->mono($database?->name), $this->text(' opened')],
            'database_row_added' => [$this->text('Row added to '), $this->mono($properties['table'] ?? null), $this->text(' in '), $this->mono($database?->name)],
            'database_row_changed' => [$this->text('Row changed in '), $this->mono($properties['table'] ?? null), $this->text(' of '), $this->mono($database?->name), $this->text(': ' . (string) Formats::some((array) ($properties['columns'] ?? [])))],
            'database_row_deleted' => [$this->text('Row deleted from '), $this->mono($properties['table'] ?? null), $this->text(' in '), $this->mono($database?->name)],
            'database_rows_downloaded' => [$this->text('Rows of '), $this->mono($properties['table'] ?? null), $this->text(' in '), $this->mono($database?->name), $this->text(' downloaded')],
            'database_sql_ran' => [$this->text('SQL run on '), $this->mono($database?->name), $this->text(($properties['changed'] ?? []) === [] ? '' : ': ' . implode(', ', (array) $properties['changed']))],
            'saved_query_added' => [$this->text('Query '), $this->mono($properties['query'] ?? null), $this->text(' saved for '), $this->mono($database?->name)],
            'saved_query_changed' => [$this->text('Query '), $this->mono($properties['query'] ?? null), $this->text(' of '), $this->mono($database?->name), $this->text(' changed')],
            'saved_query_deleted' => [$this->text('Query '), $this->mono($properties['query'] ?? null), $this->text(' of '), $this->mono($database?->name), $this->text(' deleted')],
            'query_stats_started_again' => [$this->text('Query numbers of '), $this->mono($database?->name), $this->text(' started again')],
            'database_pool_on' => [$this->text('Connection pooling turned on for '), $this->mono($database?->name), $this->text(', up to ' . (int) ($properties['size'] ?? 0) . ' connections')],
            'database_pool_changed' => [$this->text('Connection pooling changed for '), $this->mono($database?->name), $this->text(', up to ' . (int) ($properties['size'] ?? 0) . ' connections')],
            'database_pool_off' => [$this->text('Connection pooling turned off for '), $this->mono($database?->name)],
            'redis_key_deleted' => [$this->text('A key deleted from '), $this->mono($database?->name)],
            'redis_emptied' => [$this->text('Database ' . (int) ($properties['number'] ?? 0) . ' of '), $this->mono($database?->name), $this->text(' emptied')],
            'redis_settings_changed' => [$this->text('Memory limit of '), $this->mono($database?->name), $this->text(' set to ' . (int) ($properties['memory_mb'] ?? 0) . ' MB, for ' . mb_strtolower((RedisRole::tryFrom((string) ($properties['role'] ?? '')) ?? RedisRole::Mixed)->label()))],
            default => null,
        };

        if ($parts === null) {
            return null;
        }

        $href = $application !== null ? $applicationHref : $serverHref;

        return $this->row($activity->created_at, $parts, $href);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function filing(array $properties): string
    {
        $project = $properties['project'] ?? null;

        if (!is_string($project)) {
            return ' taken out of ' . (string) ($properties['from'] ?? 'its project');
        }

        return is_string($properties['environment'] ?? null) ? ' filed in ' . $project . ' › ' . $properties['environment'] : ' added to ' . $project;
    }

    private function took(mixed $seconds): string
    {
        if (!is_numeric($seconds)) {
            return '';
        }

        $seconds = (int) $seconds;

        return ' in ' . intdiv($seconds, 60) . 'm ' . ($seconds % 60) . 's';
    }

    private function after(mixed $seconds): string
    {
        return is_numeric($seconds) ? ' after ' . Formats::downFor((int) $seconds) : '';
    }

    private function lasting(mixed $minutes, string $fallback = ''): string
    {
        return is_numeric($minutes) && (int) $minutes > 0 ? ' for ' . $this->span((int) $minutes) : $fallback;
    }

    private function span(int $minutes): string
    {
        return match (true) {
            $minutes <= 1 => 'a minute',
            $minutes < 60 => "{$minutes} minutes",
            default => Formats::downFor($minutes * 60),
        };
    }

    private function recovered(mixed $kind): string
    {
        return match ($kind) {
            'disk' => 'Disk space',
            'memory' => 'Memory',
            'load' => 'Load',
            'cpu' => 'Processor',
            default => 'Server',
        };
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function terminalEnding(array $properties): string
    {
        $minutes = (int) ($properties['minutes'] ?? 0);
        $after = $minutes < 1 ? 'after less than a minute' : "after {$minutes} " . ($minutes === 1 ? 'minute' : 'minutes');

        return $after . match ((string) ($properties['reason'] ?? '')) {
            'idle' => ', 10 minutes after the last typing',
            'hour' => ', the most a session stays open',
            'left' => ', when its page closed',
            'signed_out' => ', at sign-out',
            'password_changed' => ', when the password changed',
            'two_factor_off' => ', when two-factor sign-in was turned off',
            'role_changed' => ', when a role changed',
            'left_team' => ', when its user left the team',
            'root_off' => ', when Root terminals was turned off',
            'server_unavailable' => ', when the server became unavailable',
            'updated' => ', while Coresmith updated',
            'failed' => ', when the connection failed',
            default => '',
        };
    }

    /**
     * @param  array<int, mixed>  $changes
     */
    private function terminalChanges(array $changes): string
    {
        $titles = array_values(array_map(fn(mixed $title): string => lcfirst((string) $title), array_filter($changes, is_string(...))));

        return match (count($titles)) {
            0 => 'what Coresmith looks after',
            1 => $titles[0],
            default => implode(', ', array_slice($titles, 0, -1)) . ' and ' . $titles[count($titles) - 1],
        };
    }

    private function cancelledBy(mixed $name): string
    {
        return is_string($name) && $name !== '' ? ', by ' . $name : '';
    }

    /**
     * @param  list<array{text: string, mono: bool}>  $parts
     * @return array{time: string, at: string, parts: list<array{text: string, mono: bool}>, href: string|null}
     */
    private function row(?CarbonInterface $moment, array $parts, ?string $href): array
    {
        return [
            'time' => (string) Formats::clock($moment),
            'at' => (string) $moment?->toIso8601String(),
            'parts' => array_values(array_filter($parts, static fn(array $part): bool => $part['text'] !== '')),
            'href' => $href,
        ];
    }

    private function hidden(int $columns): string
    {
        return match ($columns) {
            0 => ', nothing hidden',
            1 => ', 1 column hidden',
            default => ", {$columns} columns hidden",
        };
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function major(array $properties, string $key): string
    {
        $major = (int) ($properties[$key] ?? 0);

        return ($properties['type'] ?? null) === DatabaseType::Mysql->value ? MysqlVersions::label($major) : (string) $major;
    }

    /**
     * @return array{text: string, mono: bool}
     */
    private function text(string $text): array
    {
        return ['text' => $text, 'mono' => false];
    }

    /**
     * @return array{text: string, mono: bool}
     */
    private function mono(?string $text): array
    {
        return ['text' => (string) $text, 'mono' => true];
    }
}
