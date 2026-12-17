<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Seeders\Support;

use App\Enums\DatabaseType;
use App\Enums\DeploymentStatus;
use App\Enums\MonitorKind;
use App\Enums\Plan;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Models\AppCheckDay;
use App\Models\Application;
use App\Models\CheckIn;
use App\Models\CloudProvider;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\DatabasePool;
use App\Models\DatabaseReplica;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Notifications\AppAnsweringNotification;
use App\Notifications\ApplicationOomKilledNotification;
use App\Notifications\ApplicationToggledNotification;
use App\Notifications\AppNotAnsweringNotification;
use App\Notifications\BackupsFailedNotification;
use App\Notifications\BackupsWorkingNotification;
use App\Notifications\CertificateExpiringNotification;
use App\Notifications\CheckInCallingAgainNotification;
use App\Notifications\CheckInQuietNotification;
use App\Notifications\CloudTaskFailedNotification;
use App\Notifications\CronJobNotification;
use App\Notifications\CronJobRecoveredNotification;
use App\Notifications\DatabaseRestoreNotification;
use App\Notifications\DeploymentFailedNotification;
use App\Notifications\DiskPressureNotification;
use App\Notifications\EngineRunningAgainNotification;
use App\Notifications\EngineTroubleNotification;
use App\Notifications\EngineUpgradeNotification;
use App\Notifications\HistoryTroubleNotification;
use App\Notifications\MonitorAlertNotification;
use App\Notifications\MonitorRecoveredNotification;
use App\Notifications\PanelUpdateFailedNotification;
use App\Notifications\PaymentFailedNotification;
use App\Notifications\PlanEndedNotification;
use App\Notifications\PlanStartedNotification;
use App\Notifications\PoolTroubleNotification;
use App\Notifications\ProvisioningFailedNotification;
use App\Notifications\ReplicaNotification;
use App\Notifications\ServerProvisionedNotification;
use App\Notifications\ServerReachableNotification;
use App\Notifications\ServerUnreachableNotification;
use App\Notifications\ServiceKeepsStoppingNotification;
use App\Notifications\ServiceOutOfMemoryNotification;
use App\Notifications\ServiceRunningAgainNotification;
use App\Notifications\TeamInvitationNotification;
use App\Notifications\TestEmailNotification;
use App\Notifications\TrialEndingNotification;
use App\Notifications\WeeklyDigestNotification;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Monitors\AppUptime;
use App\Services\Monitors\MonitorLimit;
use App\Services\Panel\Formats;
use App\Services\Panel\ServerPresenter;
use App\Services\Teams\TeamUrls;
use App\Services\Updates\UpdateStatus;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Notification;

final class MailPreviews
{
    /**
     * @return array<string, array{0: Notification, 1: object}>
     */
    public static function all(): array
    {
        $owner = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
        $team = Team::factory()->for($owner, 'owner')->create(['name' => 'Northwind', 'created_at' => now()->subDays(11)]);
        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        $provider = CloudProvider::factory()->for($team)->create(['name' => 'Northwind Hetzner']);
        $server = Server::factory()->for($team)->fromProvider($provider)->create(['name' => 'web-1', 'ip_address' => '203.0.113.10', 'last_connected_at' => now()->subMinutes(12), 'provisioning_log' => self::provisioningLog(8)]);
        $half = Server::factory()->for($team)->create(['name' => 'web-2', 'provisioning_log' => self::provisioningLog(2)]);
        $application = Application::factory()->for($team)->for($server)->create([
            'name' => 'shop',
            'domain' => 'shop.northwind.example',
            'quick_deploy' => true,
            'processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']],
        ]);
        $stopped = Application::factory()->for($team)->for($server)->create(['name' => 'blog', 'power_state' => PowerState::Stopped]);
        $database = ManagedDatabase::factory()->for($team)->for($server)->create(['name' => 'shop']);
        DatabasePool::factory()->for($database, 'database')->create();
        $now = CarbonImmutable::now();
        $engine = DatabaseEngine::factory()->for($server)->create(['type' => DatabaseType::Mysql, 'trouble_since' => $now->subMinutes(2)]);
        $history = DatabaseHistory::query()->create(['server_id' => $server->id, 'type' => DatabaseType::Postgresql, 'state' => DatabaseHistory::ON, 'line' => 'line', 'bucket' => 'bucket', 'folder' => 'folder', 'trouble_since' => $now->subMinutes(12)]);
        $history->copies()->create(['line' => 'line', 'bucket' => 'bucket', 'folder' => 'folder', 'state' => DatabaseHistoryCopy::DONE, 'taken_at' => $now->subDays(5), 'covers_until' => $now->subMinutes(12)]);
        $postgres = DatabaseEngine::factory()->for($server)->create(['type' => DatabaseType::Postgresql, 'version' => '19.0']);
        $replica = DatabaseReplica::factory()->create(['server_id' => $server->id, 'replica_server_id' => Server::factory()->for($team)->create(['name' => 'db-2'])->id, 'current_until' => $now->subMinutes(6)]);
        $service = Service::factory()->for($server)->create(['team_id' => $team->id, 'name' => 'price-bot', 'slug' => 'price-bot', 'started_at' => $now->subSeconds(40), 'trouble_since' => $now->subMinutes(2)]);
        $checkIn = CheckIn::factory()->for($team)->create(['name' => 'office-pi', 'last_at' => $now->subMinutes(16)]);
        self::checks($application, $now);
        $backup = fn(string $name, ?string $problem): array => ['id' => $name === $database->name ? (string) $database->getKey() : '', 'name' => $name, 'server' => $server->name, 'last' => Formats::moment($now->subDay()->setTime(2, 31)), 'problem' => $problem];
        $limit = fn(MonitorKind $kind, float $threshold): MonitorLimit => new MonitorLimit($kind, $threshold, 10, true, 'default');
        $update = ['from' => ['version' => '0.8.45'], 'to' => ['version' => '0.8.46'], 'failed_step' => 'migrate', 'message' => 'Running migrations failed: SQLSTATE[42S01] table already exists.'];

        return [
            'deploy-failed' => [new DeploymentFailedNotification(self::failedDeployment($application, reached: false)), $owner],
            'deploy-failed-live' => [new DeploymentFailedNotification(self::failedDeployment($application, reached: true)), $owner],
            'deploy-failed-early' => [new DeploymentFailedNotification(self::failedDeployment($application, reached: false, log: "Coresmith couldn't reach web-1.")), $owner],
            'server-unreachable' => [new ServerUnreachableNotification($server, 'The connection timed out after 10 seconds.'), $owner],
            'server-unreachable-again' => [new ServerUnreachableNotification($server, 'The connection timed out after 10 seconds.', 3, $now->subHours(5)), $owner],
            'server-reachable' => [new ServerReachableNotification($server, '14m 20s', $now->subSeconds(860)), $owner],
            'app-not-answering' => [new AppNotAnsweringNotification($application, 'shop.northwind.example', 502, 3), $owner],
            'app-silent' => [new AppNotAnsweringNotification($application, 'shop.northwind.example', null, 3), $owner],
            'app-answering' => [new AppAnsweringNotification($application, 25), $owner],
            'app-out-of-memory' => [new ApplicationOomKilledNotification($application, 'web', 512, $now->subMinutes(3)), $owner],
            'app-toggled' => [new ApplicationToggledNotification($application, 'Queue worker turned on', 'Ada Lovelace'), $owner],
            'app-stopped' => [new ApplicationToggledNotification($stopped, 'The app was stopped', 'Ada Lovelace'), $owner],
            'certificate-expiring' => [new CertificateExpiringNotification($application, 'shop.northwind.example', 6, $now->addDays(6)->addHours(5)), $owner],
            'certificate-expired' => [new CertificateExpiringNotification($application, 'shop.northwind.example', -1, $now->subHours(5)), $owner],
            'cloud-create-failed' => [new CloudTaskFailedNotification($server, CloudTask::CREATE, 'Hetzner Cloud said the server type cx22 is sold out in fsn1.', 'create'), $owner],
            'cloud-destroy-failed' => [new CloudTaskFailedNotification($server, CloudTask::DESTROY, "Coresmith couldn't destroy web-1 at Hetzner Cloud within 10 minutes. It may still be running and billed: try again, or delete it in the Hetzner Cloud console and then detach it here.", 'delete'), $owner],
            'cron-failed' => [new CronJobNotification($application, 'Send invoices', 'failed', $now->subMinutes(5)->getTimestamp(), 1, 'UTC', 4, $now->subMinutes(5)->getTimestamp(), '0 3 * * *'), $owner],
            'cron-missed' => [new CronJobNotification($application, 'Send invoices', 'missed', $now->subMinutes(5)->getTimestamp(), null, 'UTC', 12, $now->subMinutes(5)->subDay()->getTimestamp(), '0 3 * * *'), $owner],
            'cron-recovered' => [new CronJobRecoveredNotification($application, 'Send invoices', $now->subMinutes(1)->getTimestamp(), 12, 'UTC'), $owner],
            'database-restored' => [new DatabaseRestoreNotification($database, true, 'Nov 29, 02:30', null, ['backing_up' => 'done', 'copying' => 'done', 'stopping' => 'done', 'restoring' => 'done', 'starting' => 'failed']), $owner],
            'database-restore-failed' => [new DatabaseRestoreNotification($database, false, 'Nov 29, 02:30', "Coresmith couldn't restore the backup from Nov 29, 02:30, so it put back the copy it took first.", ['backing_up' => 'done', 'copying' => 'done', 'stopping' => 'done', 'restoring' => 'failed', 'starting' => 'done']), $owner],
            'backup-failed' => [new BackupsFailedNotification($team, [$backup($database->name, "The last backup of {$database->name} failed: pg_dump: error: connection to server failed")]), $owner],
            'backups-failed' => [new BackupsFailedNotification($team, array_map(fn(string $name): array => $backup($name, 'It stopped.'), ['northwind', 'northwind_staging', 'reports'])), $owner],
            'backup-working' => [new BackupsWorkingNotification($team, [$backup($database->name, null)]), $owner],
            'engine-not-running' => [new EngineTroubleNotification($engine, DatabaseEngine::DOWN), $owner],
            'engine-crowded' => [new EngineTroubleNotification($engine, DatabaseEngine::CROWDED, 94, 100), $owner],
            'engine-running-again' => [new EngineRunningAgainNotification($engine, $now->subMinutes(7)), $owner],
            'engine-upgraded' => [new EngineUpgradeNotification($postgres, ['state' => 'done', 'back' => false, 'from' => 16, 'to' => 19, 'steps' => ['installing' => 'done', 'backing_up' => 'done', 'stopping' => 'done', 'switching' => 'done', 'starting' => 'done'], 'kept_until' => $now->addWeek()->toIso8601String()]), $owner],
            'engine-upgrade-failed' => [new EngineUpgradeNotification($postgres, ['state' => 'failed', 'back' => false, 'from' => 16, 'to' => 19, 'steps' => ['installing' => 'failed'], 'error' => "PostgreSQL 19 doesn't have timescaledb, which databases here use. Nothing changed."]), $owner],
            'pool-not-running' => [new PoolTroubleNotification($postgres->server, false, $now->subMinutes(2), 'Something else on ' . $postgres->server->name . ' already uses port 6432. Stop it, or move it to another port, then try again.'), $owner],
            'pool-running-again' => [new PoolTroubleNotification($postgres->server, true, $now->subMinutes(7)), $owner],
            'replica-stopped' => [new ReplicaNotification($replica, ReplicaNotification::STOPPED, 'The replica on db-2 stopped following. It said: could not connect to the primary server: Connection refused'), $owner],
            'replica-follows' => [new ReplicaNotification($replica, ReplicaNotification::FOLLOWS), $owner],
            'replica-switched' => [new ReplicaNotification($replica, ReplicaNotification::SWITCHED), $owner],
            'replica-not-switched' => [new ReplicaNotification($replica, ReplicaNotification::NOT_SWITCHED, "The replica on db-2 didn't get the last changes within a minute, so nothing changed."), $owner],
            'history-trouble' => [new HistoryTroubleNotification($history, false, "The bucket refused PostgreSQL's changes with 403. Check its keys and permissions in Settings, Team."), $owner],
            'history-working' => [new HistoryTroubleNotification($history, true), $owner],
            'database-went-back' => [new DatabaseRestoreNotification($database, true, 'Dec 16, 14:20', null, ['rebuilding' => 'done', 'restoring' => 'done'], null, 'northwind_production'), $owner],
            'engine-went-back' => [new EngineUpgradeNotification($postgres, ['state' => 'done', 'back' => true, 'from' => 19, 'to' => 16, 'steps' => ['stopping' => 'done', 'switching' => 'done', 'starting' => 'done']]), $owner],
            'disk-pressure' => [new DiskPressureNotification($server, 88), $owner],
            'disk-full' => [new DiskPressureNotification($server, 96, critical: true), $owner],
            'memory-alert' => [new MonitorAlertNotification($server, MonitorKind::Memory, 91.4, $limit(MonitorKind::Memory, 90), 93.2), $owner],
            'cpu-alert' => [new MonitorAlertNotification($server, MonitorKind::Cpu, 100, $limit(MonitorKind::Cpu, 90), 100), $owner],
            'load-alert' => [new MonitorAlertNotification($server, MonitorKind::Load, 2.4, $limit(MonitorKind::Load, 2), 2.71), $owner],
            'monitor-recovered' => [new MonitorRecoveredNotification($server, MonitorKind::Memory, 14, 61.4, $limit(MonitorKind::Memory, 90)), $owner],
            'update-rolled-back' => [new PanelUpdateFailedNotification([...$update, 'state' => UpdateStatus::ROLLED_BACK]), $owner],
            'update-failed' => [new PanelUpdateFailedNotification([...$update, 'state' => UpdateStatus::FAILED]), $owner],
            'update-skipped' => [new PanelUpdateFailedNotification([...$update, 'state' => UpdateStatus::ABORTED, 'failed_step' => 'preflight', 'message' => 'A deploy of shop is running. Wait for it to finish, then update.']), $owner],
            'payment-failed' => [new PaymentFailedNotification($team, Plan::Pro, $now->addDays(3), '$19'), $owner],
            'plan-ended' => [new PlanEndedNotification($team), $owner],
            'plan-started' => [new PlanStartedNotification($team, Plan::Pro, '$19 per month', $now->addMonth()), $owner],
            'provisioning-failed' => [new ProvisioningFailedNotification($half, 3, 'Runtimes'), $owner],
            'service-keeps-stopping' => [new ServiceKeepsStoppingNotification($service, false, 6), $owner],
            'service-not-running' => [new ServiceKeepsStoppingNotification($service, true, 0), $owner],
            'service-running-again' => [new ServiceRunningAgainNotification($service, $now->subMinutes(34), $now->subMinutes(11)), $owner],
            'service-out-of-memory' => [new ServiceOutOfMemoryNotification($service, 2048, $now->subMinutes(3)), $owner],
            'check-in-quiet' => [new CheckInQuietNotification($checkIn, $now->subMinutes(16)), $owner],
            'check-in-calling-again' => [new CheckInCallingAgainNotification($checkIn, $now->subMinutes(42), '42m 08s'), $owner],
            'server-ready' => [new ServerProvisionedNotification($server, 372), $owner],
            'team-invitation' => [new TeamInvitationNotification('Northwind', 'Ada Lovelace', app(TeamUrls::class)->canonical(route('invitations.show', ['slug' => (string) $team->slug, 'token' => 'preview-token'], false)), TeamRole::Developer, $now->addDays(7)), $owner],
            'test-email' => [new TestEmailNotification('smtp.example.com:587', 'coresmith@example.com'), $owner],
            'trial-ending' => [new TrialEndingNotification($team, 3, $now->addDays(3)), $owner],
            'weekly-digest' => [new WeeklyDigestNotification(['deployed' => 12, 'failed' => 1, 'rollbacks' => 0, 'warnings' => 3, 'servers' => 2, 'apps' => 5]), $owner],
            'weekly-digest-quiet' => [new WeeklyDigestNotification(['deployed' => 0, 'failed' => 0, 'rollbacks' => 0, 'warnings' => 0, 'servers' => 2, 'apps' => 5]), $owner],
            'verify-email' => [new VerifyEmail, $owner],
            'reset-password' => [new ResetPassword('preview-token'), $owner],
        ];
    }

    private static function provisioningLog(int $finished): string
    {
        $seconds = [4, 71, 124, 2, 18, 5, 26, 9];
        $at = CarbonImmutable::parse('11:00:00');
        $lines = [];

        foreach (array_column(ServerPresenter::PROVISIONING_PHASES, 'name') as $index => $name) {
            if ($index > $finished) {
                break;
            }

            $phase = 'phase ' . ($index + 1) . " of 8, {$name}";
            $lines[] = "[{$at->format('H:i:s')}] {$phase}: started";
            $at = $at->addSeconds($seconds[$index]);
            $lines[] = "[{$at->format('H:i:s')}] {$phase}: " . ($index < $finished ? 'done' : 'failed. The package mirror did not answer.');
        }

        return implode("\n", $lines);
    }

    private static function checks(Application $application, CarbonImmutable $now): void
    {
        AppCheckDay::query()->insert(array_map(fn(int $ago): array => [
            'application_id' => $application->getKey(),
            'day' => $now->subDays($ago)->toDateString(),
            'checks' => $ago === 0 ? 140 : 288,
            'answered' => match ($ago) {
                0 => 137,
                16 => 251,
                default => 288,
            },
            'created_at' => $now,
            'updated_at' => $now,
        ], range(0, AppUptime::DAYS - 1)));
    }

    private static function failedDeployment(Application $application, bool $reached, ?string $log = null): Deployment
    {
        $log ??= $reached
            ? "[14:02:01] clone: fetching main\n[14:02:12] deps: composer install\n[14:02:58] build: npm run build\n[14:03:20] migrate: php artisan migrate\n[14:03:28] health: checking the new release\n[14:03:30] swap: going live\n[14:03:31] watch: keeping an eye on the processes for 20 seconds\nweb exited with status 1\n[14:03:51] deploy failed after the symlink swap. releases/20261210140201 is live, check its processes."
            : "[14:02:01] clone: fetching main\n[14:02:12] deps: composer install\n[14:02:58] build: npm run build\nERR_PNPM_OUTDATED_LOCKFILE\n[14:03:25] deploy failed. the current release is untouched.";

        return Deployment::factory()->for($application)->create([
            'status' => DeploymentStatus::Failed,
            'start_failed' => $reached,
            'branch' => 'main',
            'commit_hash' => '4f9c2a1d8e7b6a5f4e3d2c1b0a9f8e7d6c5b4a39',
            'commit_message' => "Show the delivery date at checkout\n\nCloses #212",
            'commit_author' => 'Grace Hopper',
            'log' => $log,
            'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinute(),
        ]);
    }
}
