<?php

use App\Enums\Edition;
use App\Enums\ServerStatus;
use App\Jobs\ApplyPhpLimits;
use App\Jobs\ApplyRedisSettings;
use App\Jobs\CheckAppsAnswering;
use App\Jobs\CheckCertificates;
use App\Jobs\CheckGitHubWebhooks;
use App\Jobs\CheckProtections;
use App\Jobs\CheckThisMachineSsh;
use App\Jobs\ClearDeletedDatabaseBackups;
use App\Jobs\ClearHistory;
use App\Jobs\CloseUnknownHosts;
use App\Jobs\CollectServerMetrics;
use App\Jobs\DetectStaleDeployments;
use App\Jobs\EndHistory;
use App\Jobs\FindSqliteDatabases;
use App\Jobs\HardenSsh;
use App\Jobs\IdleAppSleeper;
use App\Jobs\KeepHistory;
use App\Jobs\KeepPhpSockets;
use App\Jobs\KeepReplica;
use App\Jobs\MoveCaddyAdminToSocket;
use App\Jobs\OpenCaddyTimeouts;
use App\Jobs\PollRepositories;
use App\Jobs\PruneRemovedApplications;
use App\Jobs\ReadServerAddresses;
use App\Jobs\RefreshRuntimeReleases;
use App\Jobs\RemoveOldEngine;
use App\Jobs\RestartCaddyAfterCrash;
use App\Jobs\ResumeCloudTasks;
use App\Jobs\StartPostgresAtBoot;
use App\Jobs\SweepApplicationMoves;
use App\Jobs\SyncServerFrontDoor;
use App\Jobs\SyncServerTunnel;
use App\Models\AiRequest;
use App\Models\Application;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseReplica;
use App\Models\InstanceSetting;
use App\Models\ManagedDatabase;
use App\Models\MoveCode;
use App\Models\Server;
use App\Models\ServerFrontDoor;
use App\Models\ServerTunnel;
use App\Models\StripeEvent;
use App\Services\Address\AddressChange;
use App\Services\Address\AddressReading;
use App\Services\Address\CertificateSource;
use App\Services\Address\CloudflareConnection;
use App\Services\Address\DefaultAddress;
use App\Services\Address\InstallationAddress;
use App\Services\Address\PointAddress;
use App\Services\Address\Reachability;
use App\Services\Address\WaitingDomains;
use App\Services\Caddy\CaddyInstaller;
use App\Services\Database\DatabaseNumbers;
use App\Services\Deployment\RemovedApplicationFolders;
use App\Services\Links\ServerLinks;
use App\Services\Panel\NightlyRun;
use App\Services\Updates\UpdateChecker;
use App\Services\Updates\UpdateState;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('pending_host_key_fingerprint')
        ->each(fn(Server $server) => CollectServerMetrics::dispatch($server));
})->everyMinute()->name('coresmith:collect-metrics')->withoutOverlapping();

Schedule::call(function (): void {
    DatabaseEngine::query()
        ->whereNotNull('upgrade->kept')
        ->where('upgrade->kept_until', '<=', now()->toIso8601String())
        ->each(fn(DatabaseEngine $engine) => RemoveOldEngine::dispatch($engine));
})->dailyAt('05:20')->name('coresmith:remove-old-engines')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereHas('applications')
        ->each(fn(Server $server) => CheckAppsAnswering::dispatch($server));
})->everyFiveMinutes()->name('coresmith:check-apps')->withoutOverlapping();

Schedule::call(fn() => ApplyPhpLimits::catchUp())->everyFiveMinutes()->name('coresmith:write-php-limits')->withoutOverlapping();

Schedule::call(fn() => KeepPhpSockets::catchUp())->everyFiveMinutes()->name('coresmith:keep-php-sockets')->withoutOverlapping();

Schedule::call(fn() => StartPostgresAtBoot::catchUp())->everyFiveMinutes()->name('coresmith:start-postgres-at-boot')->withoutOverlapping();

Schedule::call(fn() => ApplyRedisSettings::catchUp())->everyFiveMinutes()->name('coresmith:write-redis-settings')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('pending_host_key_fingerprint')
        ->each(fn(Server $server) => CheckCertificates::dispatch($server));
})->dailyAt('05:30')->name('coresmith:check-certificates')->withoutOverlapping();

Schedule::call(fn() => app(WaitingDomains::class)->sweep())->everyFiveMinutes()->name('coresmith:secure-waiting-domains')->withoutOverlapping();

Schedule::call(function (): void {
    Application::onlyTrashed()
        ->whereNotNull('default_domain')
        ->where('deleted_at', '<', now()->subDays(DefaultAddress::HOLD_DAYS))
        ->update(['default_domain' => null]);
})->dailyAt('05:40')->name('coresmith:release-held-addresses')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->each(function (Server $server): void {
            if (app(RemovedApplicationFolders::class)->due($server)->isNotEmpty()) {
                PruneRemovedApplications::dispatch($server);
            }
        });
})->dailyAt('03:45')->name('coresmith:prune-removed-apps')->withoutOverlapping();

Schedule::call(function (): void {
    $due = ManagedDatabase::onlyTrashed()->whereNotNull('backups_kept_until')->where('backups_kept_until', '<=', now())->distinct()->pluck('server_id');

    Server::query()
        ->whereIn('id', $due)
        ->where('status', ServerStatus::Active->value)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->each(fn(Server $server) => ClearDeletedDatabaseBackups::dispatch($server));
})->dailyAt('03:50')->name('coresmith:clear-deleted-databases')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->each(function (Server $server): void {
            if (!$server->caddyAdminOnSocket()) {
                MoveCaddyAdminToSocket::dispatch($server);
            }
        });
})->hourly()->name('coresmith:move-caddy-admin')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->where('runs_coresmith', false)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->each(function (Server $server): void {
            if (!$server->unknownHostsClosed()) {
                CloseUnknownHosts::dispatch($server);
            }
        });
})->hourly()->name('coresmith:close-unknown-hosts')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->each(function (Server $server): void {
            if ((((array) $server->meta)['caddy_timeouts'] ?? null) !== OpenCaddyTimeouts::OPEN) {
                OpenCaddyTimeouts::dispatch($server);
            }
        });
})->hourly()->name('coresmith:open-caddy-timeouts')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->each(function (Server $server): void {
            if ((((array) $server->meta)[CaddyInstaller::RESTARTS] ?? null) !== true) {
                RestartCaddyAfterCrash::dispatch($server);
            }
        });
})->hourly()->name('coresmith:restart-caddy-after-crash')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->each(function (Server $server): void {
            if (!$server->sshSettled() || !$server->sshForwards()) {
                HardenSsh::dispatch($server);
            } elseif ($server->sshLeftToOwner()) {
                CheckThisMachineSsh::dispatch($server);
            }
        });
})->hourly()->name('coresmith:harden-ssh')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->each(fn(Server $server) => CheckProtections::dispatch($server));
})->hourlyAt(30)->name('coresmith:check-protections')->withoutOverlapping();

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->each(function (Server $server): void {
            $checked = $server->public_addresses['checked_at'] ?? null;

            if (!is_string($checked) || !array_key_exists('private', (array) $server->public_addresses) || now()->subWeek()->gt($checked)) {
                ReadServerAddresses::dispatch($server);
            }
        });
})->hourlyAt(40)->name('coresmith:read-server-addresses')->withoutOverlapping();

Schedule::call(function (): void {
    DatabaseHistory::query()->where('state', DatabaseHistory::ON)->whereHas('server', fn($server) => $server->where('status', ServerStatus::Active)->withoutTrashed())->each(fn(DatabaseHistory $history) => KeepHistory::dispatch($history));
})->everyMinute()->name('coresmith:keep-database-histories')->withoutOverlapping();

Schedule::call(function (): void {
    DatabaseReplica::query()->each(fn(DatabaseReplica $replica) => KeepReplica::dispatch($replica));
})->everyMinute()->name('coresmith:keep-database-replicas')->withoutOverlapping();

Schedule::call(fn() => DatabaseHistory::query()->each(fn(DatabaseHistory $history) => $history->state === DatabaseHistory::STOPPING ? EndHistory::dispatch($history) : ClearHistory::dispatch($history)))
    ->dailyAt('05:20')->name('coresmith:clear-database-histories')->withoutOverlapping();

Schedule::call(fn() => app(DatabaseNumbers::class)->prune())->dailyAt('03:25')->name('coresmith:prune-database-readings')->withoutOverlapping();

Schedule::call(fn() => app(ServerLinks::class)->sweep())->hourlyAt(45)->name('coresmith:sync-server-links')->withoutOverlapping();

Schedule::call(function (): void {
    $host = app(InstallationAddress::class)->host();

    if (Edition::current()->isCloud() || CloudflareConnection::token() === null || InstallationAddress::certificate($host) !== CertificateSource::Public || ServerTunnel::thisMachineOpen()) {
        return;
    }

    app(PointAddress::class)->point($host);
})->everyTenMinutes()->name('coresmith:point-address')->withoutOverlapping();

Schedule::call(function (): void {
    ServerTunnel::query()
        ->where('state', ServerTunnel::OPEN)
        ->with('server')
        ->each(fn(ServerTunnel $tunnel) => $tunnel->server === null ? null : SyncServerTunnel::dispatch($tunnel->server));
})->hourlyAt(25)->name('coresmith:sync-server-tunnels')->withoutOverlapping();

Schedule::call(function (): void {
    ServerFrontDoor::query()
        ->where('state', ServerFrontDoor::OPEN)
        ->with('home')
        ->each(fn(ServerFrontDoor $frontDoor) => $frontDoor->home === null ? null : SyncServerFrontDoor::dispatch($frontDoor->home));
})->hourlyAt(35)->name('coresmith:sync-front-doors')->withoutOverlapping();

Schedule::call(function (): void {
    $host = app(InstallationAddress::class)->host();

    if (Edition::current()->isCloud() || AddressChange::running() || InstallationAddress::certificate($host) !== CertificateSource::Public) {
        return;
    }

    AddressReading::record($host, app(Reachability::class)->check($host));
})->dailyAt('05:50')->name('coresmith:read-own-address')->withoutOverlapping();

Schedule::job(new IdleAppSleeper)->everyFiveMinutes()->name('coresmith:sleep-idle-apps');

Schedule::job(new DetectStaleDeployments)->everyFiveMinutes()->name('coresmith:detect-stale-deployments');

Schedule::job(new SweepApplicationMoves)->everyMinute()->name('coresmith:sweep-app-moves')->withoutOverlapping();

Schedule::job(new CheckGitHubWebhooks)->everyFifteenMinutes()->name('coresmith:check-github-webhooks')->withoutOverlapping();

Schedule::job(new PollRepositories)->everyMinute()->name('coresmith:poll-repositories')->withoutOverlapping();

Schedule::job(new ResumeCloudTasks)->everyMinute()->name('coresmith:resume-cloud-tasks')->withoutOverlapping();

Schedule::job(new RefreshRuntimeReleases)->hourlyAt(50)->name('coresmith:refresh-runtime-releases')->withoutOverlapping()->when(fn(): bool => RefreshRuntimeReleases::due());

Schedule::command('coresmith:sweep-terminals')->everyMinute()->name('coresmith:sweep-terminals')->withoutOverlapping();

Schedule::command('coresmith:watch-backups')->cron('10,40 * * * *')->name('coresmith:watch-backups')->withoutOverlapping();

Schedule::command('coresmith:watch-check-ins')->everyMinute()->name('coresmith:watch-check-ins')->withoutOverlapping();

Schedule::command('coresmith:prune-metrics')->weeklyOn(0, '03:15')->name('coresmith:prune-metrics')->withoutOverlapping();
Schedule::command('coresmith:prune-activity')->dailyAt('03:30')->name('coresmith:prune-activity')->withoutOverlapping();

Schedule::command('queue:prune-failed', ['--hours' => 168])->dailyAt('03:35')->name('coresmith:prune-failed-jobs')->withoutOverlapping();

Schedule::command('model:prune', ['--model' => [StripeEvent::class]])->dailyAt('05:00')->name('coresmith:prune-stripe-events');

Schedule::command('model:prune', ['--model' => [MoveCode::class]])->dailyAt('05:10')->name('coresmith:prune-move-codes');

Schedule::command('model:prune', ['--model' => [AiRequest::class]])->dailyAt('05:20')->name('coresmith:prune-ai-requests');

Schedule::command('coresmith:trial-reminders')->dailyAt('09:00')->name('coresmith:trial-reminders')->withoutOverlapping();

Schedule::command('coresmith:backup --nightly')
    ->everyMinute()
    ->name('coresmith:backup')
    ->withoutOverlapping()
    ->when(fn(): bool => app(NightlyRun::class)->due('backup'));

Schedule::call(function (): void {
    Server::query()
        ->where('status', ServerStatus::Active->value)
        ->whereNull('unreachable_since')
        ->whereNull('pending_host_key_fingerprint')
        ->whereHas('applications', fn($applications) => FindSqliteDatabases::deployed($applications))
        ->each(fn(Server $server) => FindSqliteDatabases::dispatch($server));
})->dailyAt('02:10')->name('coresmith:find-sqlite')->withoutOverlapping();

Schedule::command('coresmith:backup-databases')->dailyAt('02:30')->name('coresmith:backup-databases')->withoutOverlapping();

Schedule::command('coresmith:backup-databases --hourly')->hourlyAt(30)->name('coresmith:backup-databases-hourly')->withoutOverlapping();

Schedule::command('coresmith:weekly-digest')->weeklyOn(1, '08:00')->name('coresmith:weekly-digest')->withoutOverlapping();

Schedule::command('coresmith:check-update')
    ->dailyAt(UpdateChecker::dailyAt())
    ->name('coresmith:check-update')
    ->withoutOverlapping()
    ->when(fn(): bool => app(UpdateChecker::class)->enabled());

Schedule::command('coresmith:update --auto')
    ->everyMinute()
    ->name('coresmith:auto-update')
    ->withoutOverlapping()
    ->when(fn(): bool => (bool) config('coresmith.updates.enabled') && InstanceSetting::get('auto_update') === '1' && app(NightlyRun::class)->due('update'));

Schedule::command('coresmith:update --recover')
    ->everyMinute()
    ->evenInMaintenanceMode()
    ->name('coresmith:recover-update')
    ->withoutOverlapping(5)
    ->when(fn(): bool => (bool) config('coresmith.updates.enabled') && app(UpdateState::class)->interrupted());
