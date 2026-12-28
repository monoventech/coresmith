<?php

use App\Http\Controllers\AddApplicationController;
use App\Http\Controllers\AddServiceController;
use App\Http\Controllers\AiRequestController;
use App\Http\Controllers\ApplicationAddressController;
use App\Http\Controllers\ApplicationBucketController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\ApplicationCronJobController;
use App\Http\Controllers\ApplicationDatabaseController;
use App\Http\Controllers\ApplicationDeployScriptController;
use App\Http\Controllers\ApplicationDomainCheckController;
use App\Http\Controllers\ApplicationDomainController;
use App\Http\Controllers\ApplicationErrorsAiController;
use App\Http\Controllers\ApplicationLogController;
use App\Http\Controllers\ApplicationLogsController;
use App\Http\Controllers\ApplicationMoveController;
use App\Http\Controllers\ApplicationPhpLimitsController;
use App\Http\Controllers\ApplicationPowerController;
use App\Http\Controllers\ApplicationProcessController;
use App\Http\Controllers\ApplicationRepositoryLinkController;
use App\Http\Controllers\ApplicationRuntimeController;
use App\Http\Controllers\ApplicationSchedulerLogController;
use App\Http\Controllers\ApplicationSetupController;
use App\Http\Controllers\ApplicationTagsController;
use App\Http\Controllers\ApplicationToggleController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\ConfirmEmailController;
use App\Http\Controllers\CloudServerController;
use App\Http\Controllers\CronAiController;
use App\Http\Controllers\CurrentTeamController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseAppsController;
use App\Http\Controllers\DatabaseBackupDownloadController;
use App\Http\Controllers\DatabaseController;
use App\Http\Controllers\DatabaseCopyController;
use App\Http\Controllers\DatabaseDataController;
use App\Http\Controllers\DatabaseEngineController;
use App\Http\Controllers\DatabaseExtensionsController;
use App\Http\Controllers\DatabaseHandOverController;
use App\Http\Controllers\DatabaseHistoryController;
use App\Http\Controllers\DatabaseImportController;
use App\Http\Controllers\DatabasePasswordController;
use App\Http\Controllers\DatabasePoolController;
use App\Http\Controllers\DatabaseQueriesController;
use App\Http\Controllers\DatabaseReplicaController;
use App\Http\Controllers\DatabaseRestoreController;
use App\Http\Controllers\DatabaseTablesController;
use App\Http\Controllers\DatabaseUsersController;
use App\Http\Controllers\DeletedDatabaseController;
use App\Http\Controllers\DeploymentAiController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\DeploymentsController;
use App\Http\Controllers\DeployScriptAiController;
use App\Http\Controllers\DomainTwinController;
use App\Http\Controllers\EngineVersionController;
use App\Http\Controllers\EnvController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InstallationController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\NoTeamController;
use App\Http\Controllers\ProjectContentsController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\QueryAiController;
use App\Http\Controllers\RedisKeysController;
use App\Http\Controllers\RedisSettingsController;
use App\Http\Controllers\ReleasesController;
use App\Http\Controllers\RepositoryCheckController;
use App\Http\Controllers\SavedQueriesController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\ServerFirewallController;
use App\Http\Controllers\ServerFrontDoorController;
use App\Http\Controllers\ServerHostKeyController;
use App\Http\Controllers\ServerLinkController;
use App\Http\Controllers\ServerLogsController;
use App\Http\Controllers\ServerProtectionController;
use App\Http\Controllers\ServerRuntimeController;
use App\Http\Controllers\ServerTabsController;
use App\Http\Controllers\ServerTagsController;
use App\Http\Controllers\ServerTakeoverController;
use App\Http\Controllers\ServerTunnelController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\ServiceLogsController;
use App\Http\Controllers\ServicePowerController;
use App\Http\Controllers\ServiceTerminalController;
use App\Http\Controllers\SetupAiController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\SharedRedisController;
use App\Http\Controllers\SshKeyController;
use App\Http\Controllers\StackDetectionController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TeamInvitationController;
use App\Http\Controllers\TeamMemberAccessController;
use App\Http\Controllers\TeamMemberController;
use App\Http\Controllers\TeamMemberPasswordLinkController;
use App\Http\Controllers\TerminalController;
use App\Http\Controllers\TerminalSessionController;
use App\Http\Controllers\TestCopyController;
use App\Http\Controllers\ThisMachineController;
use App\Http\Controllers\ThisMachineSshController;
use App\Http\Controllers\WriteQueryAiController;
use App\Jobs\RestoreProtection;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('deployments', [DeploymentsController::class, 'index'])->name('deployments.index');
    Route::get('releases', [ReleasesController::class, 'overview'])->name('releases.index');
    Route::get('releases/apps', [ReleasesController::class, 'apps'])->name('releases.apps');
    Route::get('audit-log', [AuditLogController::class, 'index'])->name('audit-log.index');
    Route::get('audit-log/export', [AuditLogController::class, 'export'])
        ->middleware('throttle:6,1,audit-export')
        ->name('audit-log.export');

    Route::get('applications/new', AddApplicationController::class)->name('applications.new');
    Route::get('services/new', AddServiceController::class)->name('services.new');
    Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::put('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
    Route::post('projects/{project}/contents', [ProjectContentsController::class, 'store'])->name('projects.contents.store');
    Route::scopeBindings()->group(function () {
        Route::delete('projects/{project}/applications/{application}', [ProjectContentsController::class, 'destroyApplication'])->name('projects.applications.destroy');
        Route::delete('projects/{project}/databases/{database}', [ProjectContentsController::class, 'destroyDatabase'])->name('projects.databases.destroy');
    });
    Route::get('setup', [SetupController::class, 'show'])->name('setup.show');
    Route::get('start', [NoTeamController::class, 'show'])->middleware('cloud')->name('start.show');
    Route::post('start', [NoTeamController::class, 'store'])
        ->middleware(['cloud', 'throttle:6,1,team-start'])
        ->name('start.store');

    Route::get('servers', fn() => to_route('dashboard'))->name('servers.index');
    Route::post('servers/this-machine', [ThisMachineController::class, 'store'])
        ->middleware('throttle:6,1,this-machine')
        ->name('servers.this-machine.store');
    Route::post('servers/{server}/this-machine/retry', [ThisMachineController::class, 'retry'])
        ->middleware('throttle:6,1,this-machine-retry')
        ->name('servers.this-machine.retry');
    Route::post('servers/cloud', [CloudServerController::class, 'store'])
        ->middleware('throttle:10,1,cloud-server-create')
        ->name('servers.cloud.store');
    Route::post('servers/{server}/cloud/retry', [CloudServerController::class, 'retry'])
        ->name('servers.cloud.retry');
    Route::delete('servers/{server}/cloud', [CloudServerController::class, 'destroy'])
        ->middleware('throttle:10,1,cloud-server-destroy')
        ->name('servers.cloud.destroy');
    Route::get('servers/{server}/cloud/sizes', [CloudServerController::class, 'sizes'])
        ->middleware('throttle:30,1,cloud-server-sizes')
        ->name('servers.cloud.sizes');
    Route::post('servers/{server}/cloud/resize', [CloudServerController::class, 'resize'])
        ->middleware('throttle:10,1,cloud-server-resize')
        ->name('servers.cloud.resize');
    Route::delete('servers/{server}/cloud/task', [CloudServerController::class, 'dismiss'])
        ->name('servers.cloud.dismiss');
    Route::resource('servers', ServerController::class)->except(['index', 'edit'])->withTrashed(['show'])
        ->middlewareFor('store', 'throttle:server-password');
    Route::post('servers/{server}/test-connection', [ServerController::class, 'testConnection'])
        ->middleware('throttle:10,1,server-test')
        ->name('servers.test-connection');
    Route::put('servers/{server}/tags', [ServerTagsController::class, 'update'])
        ->name('servers.tags.update');
    Route::post('servers/{server}/provision', [ServerController::class, 'provision'])
        ->name('servers.provision');
    Route::post('servers/{server}/provisioning/retry', [ServerController::class, 'retryProvisioning'])
        ->name('servers.provisioning.retry');
    Route::post('servers/{server}/takeover', [ServerTakeoverController::class, 'store'])
        ->middleware('throttle:10,1,server-takeover')
        ->name('servers.takeover.store');
    Route::post('servers/{server}/provisioning/restart', [ServerController::class, 'restartProvisioning'])
        ->name('servers.provisioning.restart');
    Route::post('servers/{server}/audit', [ServerController::class, 'audit'])
        ->name('servers.audit');
    Route::post('servers/{server}/audit/fixes/{fix}', [ServerController::class, 'fixAudit'])
        ->where('fix', 'stop-[a-z0-9]+')
        ->name('servers.audit.fix');
    Route::post('servers/{server}/reboot', [ServerController::class, 'reboot'])
        ->name('servers.reboot');
    Route::post('servers/{server}/prune-releases', [ServerController::class, 'prune'])
        ->name('servers.prune-releases');
    Route::delete('servers/{server}/runtimes/{runtime}/{version}', [ServerRuntimeController::class, 'destroy'])
        ->where(['runtime' => '[a-z]+', 'version' => '[0-9A-Za-z._-]+'])
        ->middleware('throttle:10,1,runtime-update')
        ->name('servers.runtimes.destroy');
    Route::post('servers/{server}/runtimes/{runtime}/{version}/update', [ServerRuntimeController::class, 'update'])
        ->where(['runtime' => '[a-z]+', 'version' => '[0-9A-Za-z._-]+'])
        ->middleware('throttle:10,1,runtime-update')
        ->name('servers.runtimes.update');

    Route::get('servers/{server}/terminal', [TerminalController::class, 'create'])
        ->name('servers.terminal');
    Route::post('servers/{server}/terminal', [TerminalController::class, 'store'])
        ->middleware('throttle:6,1,terminal-open')
        ->name('servers.terminal.store');
    Route::scopeBindings()->group(function () {
        Route::get('servers/{server}/terminal/{terminal}', [TerminalController::class, 'show'])
            ->name('servers.terminal.show');
        Route::post('servers/{server}/terminal/{terminal}/input', [TerminalSessionController::class, 'input'])
            ->middleware('throttle:1200,1,terminal-input')
            ->name('servers.terminal.input');
        Route::post('servers/{server}/terminal/{terminal}/resize', [TerminalSessionController::class, 'resize'])
            ->middleware('throttle:120,1,terminal-resize')
            ->name('servers.terminal.resize');
        Route::post('servers/{server}/terminal/{terminal}/check-in', [TerminalSessionController::class, 'checkIn'])
            ->middleware('throttle:60,1,terminal-check-in')
            ->name('servers.terminal.check-in');
        Route::get('servers/{server}/terminal/{terminal}/screen', [TerminalSessionController::class, 'screen'])
            ->middleware('throttle:60,1,terminal-screen')
            ->name('servers.terminal.screen');
        Route::delete('servers/{server}/terminal/{terminal}', [TerminalSessionController::class, 'destroy'])
            ->name('servers.terminal.destroy');
    });

    Route::get('servers/{server}/hardening', [ServerTabsController::class, 'hardening'])
        ->withTrashed()
        ->name('servers.hardening');
    Route::get('servers/{server}/network', [ServerTabsController::class, 'network'])
        ->withTrashed()
        ->name('servers.network');
    Route::get('servers/{server}/activity', [ServerTabsController::class, 'activity'])
        ->withTrashed()
        ->name('servers.activity');
    Route::post('servers/{server}/firewall', [ServerFirewallController::class, 'store'])
        ->name('servers.firewall.store');
    Route::post('servers/{server}/tunnel', [ServerTunnelController::class, 'store'])
        ->middleware('throttle:6,1,server-tunnel')
        ->name('servers.tunnel.store');
    Route::delete('servers/{server}/tunnel', [ServerTunnelController::class, 'destroy'])
        ->middleware('throttle:6,1,server-tunnel')
        ->name('servers.tunnel.destroy');
    Route::post('servers/{server}/links/{serverLink}/retry', [ServerLinkController::class, 'retry'])
        ->middleware('throttle:6,1,server-links')
        ->name('servers.links.retry');
    Route::post('servers/{server}/front-door', [ServerFrontDoorController::class, 'store'])
        ->middleware('throttle:6,1,server-front-door')
        ->name('servers.front-door.store');
    Route::delete('servers/{server}/front-door', [ServerFrontDoorController::class, 'destroy'])
        ->middleware('throttle:6,1,server-front-door')
        ->name('servers.front-door.destroy');
    Route::post('servers/{server}/ssh-check', [ThisMachineSshController::class, 'store'])
        ->middleware('throttle:6,1,ssh-check')
        ->name('servers.ssh-check');
    Route::post('servers/{server}/protections/{protection}', [ServerProtectionController::class, 'store'])
        ->whereIn('protection', RestoreProtection::PROTECTIONS)
        ->middleware('throttle:6,1,protections')
        ->name('servers.protections.restore');

    Route::post('servers/{server}/host-key/accept', [ServerHostKeyController::class, 'accept'])
        ->name('servers.host-key.accept');
    Route::post('servers/{server}/host-key/reject', [ServerHostKeyController::class, 'reject'])
        ->name('servers.host-key.reject');

    Route::get('servers/{server}/repository-stack', [StackDetectionController::class, 'show'])
        ->middleware('throttle:20,1,repository-stack')
        ->name('servers.repository-stack');
    Route::post('servers/{server}/repository-stack/ai', [SetupAiController::class, 'create'])
        ->middleware('throttle:ai')
        ->name('servers.repository-stack.ai.store');
    Route::resource('servers.applications', ApplicationController::class)->except(['index', 'edit']);
    Route::get('servers/{server}/applications/{application}/releases', [ReleasesController::class, 'index'])
        ->name('servers.applications.releases.index');
    Route::get('servers/{server}/applications/{application}/deployments', [DeploymentsController::class, 'application'])
        ->name('servers.applications.deployments.index');
    Route::get('servers/{server}/applications/{application}/deployments/{deployment}', [DeploymentController::class, 'show'])
        ->name('servers.applications.deployments.show');
    Route::get('servers/{server}/applications/{application}/deployments/{deployment}/log', [DeploymentController::class, 'log'])
        ->middleware('throttle:120,1,deploy-log')
        ->name('servers.applications.deployments.log');
    Route::post('servers/{server}/applications/{application}/deployments/{deployment}/ai', [DeploymentAiController::class, 'store'])
        ->middleware('throttle:ai')
        ->name('servers.applications.deployments.ai.store');
    Route::post('servers/{server}/applications/{application}/deployments/{deployment}/cancel', [DeploymentController::class, 'cancel'])
        ->middleware('throttle:10,1,deploy-cancel')
        ->name('servers.applications.deployments.cancel');
    Route::post('servers/{server}/applications/{application}/stop', [ApplicationPowerController::class, 'stop'])
        ->name('servers.applications.stop');
    Route::post('servers/{server}/applications/{application}/start', [ApplicationPowerController::class, 'start'])
        ->name('servers.applications.start');
    Route::put('servers/{server}/applications/{application}/maintenance', [ApplicationPowerController::class, 'maintenance'])
        ->name('servers.applications.maintenance');
    Route::put('servers/{server}/applications/{application}/runtime', [ApplicationRuntimeController::class, 'update'])
        ->name('servers.applications.runtime');
    Route::post('servers/{server}/applications/{application}/runtime/update', [ApplicationRuntimeController::class, 'patch'])
        ->middleware('throttle:10,1,runtime-update')
        ->name('servers.applications.runtime.patch');
    Route::post('servers/{server}/applications/{application}/processes/restart', [ApplicationProcessController::class, 'restartAll'])
        ->middleware('throttle:20,1,process-restart')
        ->name('servers.applications.processes.restart-all');
    Route::post('servers/{server}/applications/{application}/processes/{process}/restart', [ApplicationProcessController::class, 'restart'])
        ->where('process', '[a-z0-9-]+')
        ->middleware('throttle:20,1,process-restart')
        ->name('servers.applications.processes.restart');
    Route::post('servers/{server}/applications/{application}/domains/check', ApplicationDomainCheckController::class)
        ->middleware('throttle:6,1,domain-check')
        ->name('servers.applications.domains.check');
    Route::delete('servers/{server}/applications/{application}/domains', [ApplicationDomainController::class, 'destroy'])
        ->name('servers.applications.domains.destroy');
    Route::post('servers/{server}/applications/{application}/redirects', [ApplicationDomainController::class, 'redirect'])
        ->middleware('throttle:10,1,app-redirects')
        ->name('servers.applications.redirects.store');
    Route::delete('servers/{server}/applications/{application}/redirects', [ApplicationDomainController::class, 'unredirect'])
        ->middleware('throttle:10,1,app-redirects')
        ->name('servers.applications.redirects.destroy');
    Route::get('servers/{server}/domain-twin', DomainTwinController::class)
        ->middleware('throttle:60,1,domain-twin')
        ->name('servers.domain-twin');
    Route::post('servers/{server}/applications/{application}/default-domain', [ApplicationDomainController::class, 'restore'])
        ->middleware('throttle:10,1,default-domain')
        ->name('servers.applications.default-domain.restore');
    Route::put('servers/{server}/applications/{application}/default-domain', [ApplicationDomainController::class, 'update'])
        ->middleware('throttle:10,1,default-domain')
        ->name('servers.applications.default-domain.update');
    Route::get('servers/{server}/applications/{application}/move', [ApplicationMoveController::class, 'check'])
        ->middleware('throttle:20,1,app-move-check')
        ->name('servers.applications.move.check');
    Route::post('servers/{server}/applications/{application}/move', [ApplicationMoveController::class, 'store'])
        ->middleware('throttle:6,1,app-move')
        ->name('servers.applications.move.store');
    Route::delete('servers/{server}/applications/{application}/move', [ApplicationMoveController::class, 'destroy'])
        ->name('servers.applications.move.destroy');
    Route::post('servers/{server}/applications/{application}/move/finish', [ApplicationMoveController::class, 'finish'])
        ->name('servers.applications.move.finish');
    Route::post('servers/{server}/applications/{application}/repository-check', [RepositoryCheckController::class, 'store'])
        ->middleware('throttle:10,1,repository-check')
        ->name('servers.applications.repository-check');
    Route::put('servers/{server}/applications/{application}/repository-check', [RepositoryCheckController::class, 'apply'])
        ->name('servers.applications.repository-check.apply');
    Route::post('servers/{server}/applications/{application}/deploy', [DeploymentController::class, 'deploy'])
        ->name('servers.applications.deploy');
    Route::post('servers/{server}/applications/{application}/rollback', [DeploymentController::class, 'rollback'])
        ->name('servers.applications.rollback');
    Route::put('servers/{server}/applications/{application}/env', [EnvController::class, 'update'])
        ->name('servers.applications.env.update');
    Route::post('servers/{server}/applications/{application}/env/restart', [EnvController::class, 'restart'])
        ->middleware('throttle:20,1,process-restart')
        ->name('servers.applications.env.restart');
    Route::post('servers/{server}/applications/{application}/databases', [ApplicationDatabaseController::class, 'store'])
        ->name('servers.applications.databases.store');
    Route::put('servers/{server}/applications/{application}/addresses', [ApplicationAddressController::class, 'update'])
        ->name('servers.applications.addresses.update');
    Route::put('servers/{server}/applications/{application}/php-limits', [ApplicationPhpLimitsController::class, 'update'])
        ->name('servers.applications.php-limits.update');
    Route::put('servers/{server}/applications/{application}/tags', [ApplicationTagsController::class, 'update'])
        ->name('servers.applications.tags.update');
    Route::post('servers/{server}/applications/{application}/repository-link', [ApplicationRepositoryLinkController::class, 'store'])
        ->middleware('throttle:6,1,repository-link')
        ->name('servers.applications.repository-link.store');
    Route::get('servers/{server}/applications/{application}/setup', [ApplicationSetupController::class, 'edit'])
        ->name('servers.applications.setup.edit');
    Route::put('servers/{server}/applications/{application}/setup', [ApplicationSetupController::class, 'update'])
        ->name('servers.applications.setup.update');
    Route::post('servers/{server}/applications/{application}/setup/ai', [SetupAiController::class, 'edit'])
        ->middleware('throttle:ai')
        ->name('servers.applications.setup.ai.store');
    Route::put('servers/{server}/applications/{application}/deploy-script', [ApplicationDeployScriptController::class, 'update'])
        ->name('servers.applications.deploy-script.update');
    Route::delete('servers/{server}/applications/{application}/deploy-script', [ApplicationDeployScriptController::class, 'destroy'])
        ->name('servers.applications.deploy-script.destroy');
    Route::post('servers/{server}/applications/{application}/deploy-script/check', [ApplicationDeployScriptController::class, 'check'])
        ->middleware('throttle:60,1,deploy-script-check')
        ->name('servers.applications.deploy-script.check');
    Route::post('servers/{server}/applications/{application}/deploy-script/ai', [DeployScriptAiController::class, 'store'])
        ->middleware('throttle:ai')
        ->name('servers.applications.deploy-script.ai.store');
    Route::put('servers/{server}/applications/{application}/toggles/{toggle}', [ApplicationToggleController::class, 'update'])
        ->where('toggle', '[a-z_]+')
        ->name('servers.applications.toggles.update');
    Route::put('servers/{server}/applications/{application}/bucket', [ApplicationBucketController::class, 'update'])
        ->name('servers.applications.bucket.update');
    Route::delete('servers/{server}/applications/{application}/bucket', [ApplicationBucketController::class, 'destroy'])
        ->name('servers.applications.bucket.destroy');
    Route::post('servers/{server}/applications/{application}/cron-jobs', [ApplicationCronJobController::class, 'store'])
        ->name('servers.applications.cron-jobs.store');
    Route::post('servers/{server}/applications/{application}/cron-jobs/sync', [ApplicationCronJobController::class, 'sync'])
        ->name('servers.applications.cron-jobs.sync');
    Route::post('servers/{server}/applications/{application}/cron-jobs/ai', [CronAiController::class, 'store'])
        ->middleware('throttle:ai')
        ->name('servers.applications.cron-jobs.ai.store');
    Route::put('servers/{server}/applications/{application}/cron-jobs/{cronJob}', [ApplicationCronJobController::class, 'update'])
        ->where('cronJob', '[0-9a-f]{16}')
        ->name('servers.applications.cron-jobs.update');
    Route::delete('servers/{server}/applications/{application}/cron-jobs/{cronJob}', [ApplicationCronJobController::class, 'destroy'])
        ->where('cronJob', '[0-9a-f]{16}')
        ->name('servers.applications.cron-jobs.destroy');
    Route::get('servers/{server}/logs', [ServerLogsController::class, 'show'])
        ->name('servers.logs');
    Route::get('servers/{server}/logs/lines', [ServerLogsController::class, 'lines'])
        ->middleware('throttle:90,1,server-log-lines')
        ->name('servers.logs.lines');
    Route::get('servers/{server}/applications/{application}/logs', [ApplicationLogsController::class, 'show'])
        ->name('servers.applications.logs');
    Route::get('servers/{server}/applications/{application}/logs/lines', [ApplicationLogsController::class, 'lines'])
        ->middleware('throttle:90,1,app-log-lines')
        ->name('servers.applications.logs.lines');
    Route::post('servers/{server}/applications/{application}/logs/ai', [ApplicationErrorsAiController::class, 'store'])
        ->middleware('throttle:ai')
        ->name('servers.applications.logs.ai.store');
    Route::get('ai/{aiRequest}', [AiRequestController::class, 'show'])
        ->middleware('throttle:240,1,ai-poll')
        ->name('ai.show');
    Route::put('ai/{aiRequest}/rating', [AiRequestController::class, 'rating'])
        ->middleware('throttle:30,1,ai-rating')
        ->name('ai.rating');
    Route::get('servers/{server}/applications/{application}/logs/recent', [ApplicationLogController::class, 'index'])
        ->middleware('throttle:30,1,app-logs')
        ->name('servers.applications.logs.recent');
    Route::get('servers/{server}/applications/{application}/cron-jobs/log', [ApplicationSchedulerLogController::class, 'index'])
        ->middleware('throttle:30,1,scheduler-log')
        ->name('servers.applications.cron-jobs.log');

    Route::resource('servers.databases', DatabaseController::class)->except(['edit', 'update'])->withTrashed(['index']);
    Route::post('servers/{server}/databases/{database}/backup', [DatabaseController::class, 'backup'])
        ->middleware('throttle:10,1,database-backup')
        ->name('servers.databases.backup');
    Route::post('servers/{server}/databases/{database}/retry', [DatabaseController::class, 'retry'])
        ->name('servers.databases.retry');
    Route::post('servers/{server}/databases/{database}/restore', [DatabaseRestoreController::class, 'store'])
        ->middleware('throttle:6,1,database-restore')
        ->name('servers.databases.restore');
    Route::post('servers/{server}/databases/{database}/import', DatabaseImportController::class)
        ->middleware('throttle:6,1,database-import')
        ->name('servers.databases.import');
    Route::get('servers/{server}/databases/{database}/backups/{stamp}', DatabaseBackupDownloadController::class)
        ->where('stamp', '[0-9]{14}')
        ->middleware('throttle:10,1,database-download')
        ->name('servers.databases.backups.download');
    Route::delete('servers/{server}/databases/{database}/backups', [DeletedDatabaseController::class, 'destroy'])
        ->middleware('throttle:6,1,database-backups-delete')
        ->name('servers.databases.backups.destroy');
    Route::post('servers/{server}/databases/{database}/copy', DatabaseCopyController::class)
        ->middleware('throttle:6,1,database-copy')
        ->name('servers.databases.copy');
    Route::get('servers/{server}/databases/{database}/test-copies/columns', [TestCopyController::class, 'columns'])
        ->middleware('throttle:20,1,database-test-copy-columns')
        ->name('servers.databases.test-copies.columns');
    Route::post('servers/{server}/databases/{database}/test-copies', [TestCopyController::class, 'store'])
        ->middleware('throttle:6,1,database-test-copy')
        ->name('servers.databases.test-copies.store');
    Route::post('servers/{server}/databases/{database}/refresh', [TestCopyController::class, 'refresh'])
        ->middleware('throttle:6,1,database-test-copy')
        ->name('servers.databases.test-copies.refresh');
    Route::post('servers/{server}/databases/{database}/take-over', DatabaseHandOverController::class)
        ->middleware('throttle:6,1,database-take-over')
        ->name('servers.databases.take-over');
    Route::post('servers/{server}/databases/{database}/history', [DatabaseHistoryController::class, 'store'])
        ->middleware('throttle:6,1,database-history')
        ->name('servers.databases.history.store');
    Route::delete('servers/{server}/databases/{database}/history', [DatabaseHistoryController::class, 'destroy'])
        ->middleware('throttle:6,1,database-history')
        ->name('servers.databases.history.destroy');
    Route::post('servers/{server}/databases/{database}/replica', [DatabaseReplicaController::class, 'store'])
        ->middleware('throttle:6,1,database-replica')
        ->name('servers.databases.replica.store');
    Route::delete('servers/{server}/databases/{database}/replica', [DatabaseReplicaController::class, 'destroy'])
        ->middleware('throttle:6,1,database-replica')
        ->name('servers.databases.replica.destroy');
    Route::post('servers/{server}/databases/{database}/replica/again', [DatabaseReplicaController::class, 'again'])
        ->middleware('throttle:6,1,database-replica')
        ->name('servers.databases.replica.again');
    Route::post('servers/{server}/databases/{database}/replica/switch', [DatabaseReplicaController::class, 'switch'])
        ->middleware('throttle:6,1,database-replica')
        ->name('servers.databases.replica.switch');
    Route::post('servers/{server}/databases/{database}/replica/apps', [DatabaseReplicaController::class, 'renew'])
        ->middleware('throttle:6,1,database-replica')
        ->name('servers.databases.replica.apps');
    Route::post('servers/{server}/databases/{database}/back', [DatabaseHistoryController::class, 'back'])
        ->middleware('throttle:6,1,database-back')
        ->name('servers.databases.back');
    Route::post('servers/{server}/databases/{database}/password', [DatabasePasswordController::class, 'show'])
        ->middleware('throttle:30,1,database-password')
        ->name('servers.databases.password.show');
    Route::get('servers/{server}/databases/{database}/tables', DatabaseTablesController::class)
        ->middleware('throttle:30,1,database-tables')
        ->name('servers.databases.tables');
    Route::get('servers/{server}/databases/{database}/apps', [DatabaseAppsController::class, 'index'])
        ->middleware('throttle:120,1,database-apps')
        ->name('servers.databases.apps.index');
    Route::post('servers/{server}/databases/{database}/apps', [DatabaseAppsController::class, 'store'])
        ->middleware('throttle:20,1,database-connect')
        ->name('servers.databases.apps.store');
    Route::delete('servers/{server}/databases/{database}/apps/{application}', [DatabaseAppsController::class, 'destroy'])
        ->middleware('throttle:20,1,database-connect')
        ->name('servers.databases.apps.destroy');
    Route::post('servers/{server}/databases/{database}/apps/restart', [DatabaseAppsController::class, 'restart'])
        ->middleware('throttle:20,1,process-restart')
        ->name('servers.databases.apps.restart');
    Route::put('servers/{server}/databases/{database}/password', [DatabasePasswordController::class, 'update'])
        ->middleware('throttle:10,1,database-password-rotation')
        ->name('servers.databases.password.update');
    Route::put('servers/{server}/databases/{database}/redis', [RedisSettingsController::class, 'update'])
        ->middleware('throttle:10,1,redis-settings')
        ->name('servers.databases.redis.update');
    Route::get('servers/{server}/databases/{database}/data', [DatabaseDataController::class, 'index'])
        ->name('servers.databases.data.index');
    Route::get('servers/{server}/databases/{database}/data/tables', [DatabaseDataController::class, 'tables'])
        ->middleware('throttle:60,1,database-data-tables')
        ->name('servers.databases.data.tables');
    Route::post('servers/{server}/databases/{database}/data/rows', [DatabaseDataController::class, 'rows'])
        ->middleware('throttle:120,1,database-data-rows')
        ->name('servers.databases.data.rows');
    Route::post('servers/{server}/databases/{database}/data/row', [DatabaseDataController::class, 'row'])
        ->middleware('throttle:120,1,database-data-row')
        ->name('servers.databases.data.row');
    Route::post('servers/{server}/databases/{database}/data/change', [DatabaseDataController::class, 'change'])
        ->middleware('throttle:60,1,database-data-change')
        ->name('servers.databases.data.change');
    Route::post('servers/{server}/databases/{database}/data/remove', [DatabaseDataController::class, 'remove'])
        ->middleware('throttle:60,1,database-data-remove')
        ->name('servers.databases.data.remove');
    Route::post('servers/{server}/databases/{database}/data/export', [DatabaseDataController::class, 'export'])
        ->middleware('throttle:10,1,database-data-export')
        ->name('servers.databases.data.export');
    Route::get('servers/{server}/databases/{database}/data/queries', [SavedQueriesController::class, 'index'])
        ->name('servers.databases.data.queries.index');
    Route::post('servers/{server}/databases/{database}/data/queries', [SavedQueriesController::class, 'store'])
        ->middleware('throttle:60,1,saved-queries')
        ->name('servers.databases.data.queries.store');
    Route::put('servers/{server}/databases/{database}/data/queries/{savedQuery}', [SavedQueriesController::class, 'update'])
        ->middleware('throttle:60,1,saved-queries')
        ->name('servers.databases.data.queries.update');
    Route::delete('servers/{server}/databases/{database}/data/queries/{savedQuery}', [SavedQueriesController::class, 'destroy'])
        ->middleware('throttle:60,1,saved-queries')
        ->name('servers.databases.data.queries.destroy');
    Route::post('servers/{server}/databases/{database}/data/ai', [WriteQueryAiController::class, 'store'])
        ->middleware('throttle:ai')
        ->name('servers.databases.data.ai');
    Route::post('servers/{server}/databases/{database}/data/sql', [DatabaseDataController::class, 'run'])
        ->middleware('throttle:60,1,database-data-sql')
        ->name('servers.databases.data.sql');
    Route::get('servers/{server}/databases/{database}/keys', [RedisKeysController::class, 'index'])
        ->name('servers.databases.keys.index');
    Route::post('servers/{server}/databases/{database}/keys/find', [RedisKeysController::class, 'find'])
        ->middleware('throttle:120,1,redis-keys-find')
        ->name('servers.databases.keys.find');
    Route::post('servers/{server}/databases/{database}/keys/read', [RedisKeysController::class, 'read'])
        ->middleware('throttle:120,1,redis-keys-read')
        ->name('servers.databases.keys.read');
    Route::post('servers/{server}/databases/{database}/keys/delete', [RedisKeysController::class, 'delete'])
        ->middleware('throttle:60,1,redis-keys-delete')
        ->name('servers.databases.keys.delete');
    Route::post('servers/{server}/databases/{database}/keys/empty', [RedisKeysController::class, 'empty'])
        ->middleware('throttle:6,1,redis-keys-empty')
        ->name('servers.databases.keys.empty');
    Route::post('servers/{server}/databases/{database}/pool', [DatabasePoolController::class, 'store'])
        ->middleware('throttle:10,1,database-pool')
        ->name('servers.databases.pool.store');
    Route::delete('servers/{server}/databases/{database}/pool', [DatabasePoolController::class, 'destroy'])
        ->middleware('throttle:10,1,database-pool')
        ->name('servers.databases.pool.destroy');
    Route::get('servers/{server}/databases/{database}/pool', [DatabasePoolController::class, 'numbers'])
        ->middleware('throttle:60,1,database-pool-numbers')
        ->name('servers.databases.pool.numbers');
    Route::get('servers/{server}/databases/{database}/queries', [DatabaseQueriesController::class, 'index'])
        ->name('servers.databases.queries.index');
    Route::post('servers/{server}/databases/{database}/queries/on', [DatabaseQueriesController::class, 'turnOn'])
        ->middleware('throttle:6,1,query-stats-on')
        ->name('servers.databases.queries.on');
    Route::post('servers/{server}/databases/{database}/queries/again', [DatabaseQueriesController::class, 'startAgain'])
        ->middleware('throttle:6,1,query-stats-again')
        ->name('servers.databases.queries.again');
    Route::post('servers/{server}/databases/{database}/queries/ai', [QueryAiController::class, 'store'])
        ->middleware('throttle:ai')
        ->name('servers.databases.queries.ai.store');
    Route::post('servers/{server}/databases/{database}/extensions', [DatabaseExtensionsController::class, 'store'])
        ->middleware('throttle:10,1,database-extensions')
        ->name('servers.databases.extensions.store');
    Route::delete('servers/{server}/databases/{database}/extensions/{extension}', [DatabaseExtensionsController::class, 'destroy'])
        ->middleware('throttle:10,1,database-extensions')
        ->name('servers.databases.extensions.destroy');
    Route::post('servers/{server}/databases/{database}/users', [DatabaseUsersController::class, 'store'])
        ->middleware('throttle:10,1,database-users')
        ->name('servers.databases.users.store');
    Route::put('servers/{server}/databases/{database}/users/{databaseUser}', [DatabaseUsersController::class, 'update'])
        ->middleware('throttle:10,1,database-users')
        ->name('servers.databases.users.update');
    Route::delete('servers/{server}/databases/{database}/users/{databaseUser}', [DatabaseUsersController::class, 'destroy'])
        ->middleware('throttle:10,1,database-users')
        ->name('servers.databases.users.destroy');
    Route::put('servers/{server}/databases/{database}/engine', [DatabaseEngineController::class, 'update'])
        ->middleware('throttle:10,1,engine-settings')
        ->name('servers.databases.engine.update');
    Route::put('servers/{server}/databases/{database}/engine/version', [EngineVersionController::class, 'update'])
        ->middleware('throttle:6,1,engine-version')
        ->name('servers.databases.engine.version.update');
    Route::post('servers/{server}/databases/{database}/engine/version/back', [EngineVersionController::class, 'back'])
        ->middleware('throttle:6,1,engine-version')
        ->name('servers.databases.engine.version.back');
    Route::post('servers/{server}/databases/{database}/engine/start', [DatabaseEngineController::class, 'start'])
        ->middleware('throttle:6,1,engine-start')
        ->name('servers.databases.engine.start');
    Route::post('servers/{server}/databases/{database}/own-redis', [SharedRedisController::class, 'move'])
        ->middleware('throttle:10,1,shared-redis-move')
        ->name('servers.databases.own-redis');
    Route::post('servers/{server}/shared-redis/off', [SharedRedisController::class, 'turnOff'])
        ->middleware('throttle:6,1,shared-redis-off')
        ->name('servers.shared-redis.off');

    Route::resource('servers.services', ServiceController::class)->except(['edit'])->withTrashed(['index']);
    Route::post('servers/{server}/services/{service}/retry', [ServiceController::class, 'retry'])
        ->middleware('throttle:10,1,service-retry')
        ->name('servers.services.retry');
    Route::post('servers/{server}/services/{service}/power/{action}', ServicePowerController::class)
        ->middleware('throttle:20,1,service-power')
        ->name('servers.services.power');
    Route::post('servers/{server}/services/{service}/terminal', ServiceTerminalController::class)
        ->middleware('throttle:6,1,terminal-open')
        ->name('servers.services.terminal');
    Route::get('servers/{server}/services/{service}/logs', [ServiceLogsController::class, 'show'])
        ->name('servers.services.logs');
    Route::get('servers/{server}/services/{service}/logs/lines', [ServiceLogsController::class, 'lines'])
        ->middleware('throttle:90,1,service-log-lines')
        ->name('servers.services.logs.lines');

    Route::resource('ssh-keys', SshKeyController::class)->only(['store', 'destroy']);

    Route::put('current-team', [CurrentTeamController::class, 'update'])->name('current-team.update');
    Route::get('teams/{team:slug}', [TeamController::class, 'show'])->name('teams.show');
    Route::post('teams/{team}/members', [TeamMemberController::class, 'store'])->name('teams.members.store');
    Route::put('teams/{team}/members/{user}', [TeamMemberController::class, 'update'])->name('teams.members.update');
    Route::delete('teams/{team}/members/{user}', [TeamMemberController::class, 'destroy'])->name('teams.members.destroy');
    Route::put('teams/{team}/members/{user}/access', [TeamMemberAccessController::class, 'update'])->name('teams.members.access.update');
    Route::post('teams/{team}/members/{user}/password-link', TeamMemberPasswordLinkController::class)
        ->middleware('throttle:20,1,member-password-link')
        ->name('teams.members.password-link');
    Route::delete('teams/{team}/invitations/{invitation}', [TeamInvitationController::class, 'destroy'])->name('teams.invitations.destroy');
});

Route::get('email/verify/{hash}', ConfirmEmailController::class)->middleware(['auth', 'signed', 'throttle:6,1,verification-confirm'])->name('verification.confirm');
Route::get('invitations/{token}', [InvitationController::class, 'legacy'])->name('invitations.legacy');
Route::get('join/{slug}/{token}', [InvitationController::class, 'show'])->name('invitations.show');
Route::post('join/{slug}/{token}', [InvitationController::class, 'register'])
    ->middleware(['guest', 'throttle:10,1,invitation-register'])
    ->name('invitations.register');
Route::post('join/{slug}/{token}/accept', [InvitationController::class, 'accept'])
    ->middleware(['auth', 'throttle:10,1,invitation-accept'])
    ->name('invitations.accept');

require __DIR__ . '/settings.php';
require __DIR__ . '/sso.php';

Route::middleware('setup.token')->group(function () {
    Route::get('install', [InstallationController::class, 'show'])->name('install.show');
    Route::post('install', [InstallationController::class, 'store'])
        ->middleware('throttle:10,1,install')
        ->name('install.store');
});
