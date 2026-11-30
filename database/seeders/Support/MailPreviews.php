<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace Database\Seeders\Support;

use App\Enums\DeploymentStatus;
use App\Enums\MonitorKind;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\CloudProvider;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\AppAnsweringNotification;
use App\Notifications\ApplicationOomKilledNotification;
use App\Notifications\ApplicationToggledNotification;
use App\Notifications\AppNotAnsweringNotification;
use App\Notifications\CertificateExpiringNotification;
use App\Notifications\CloudTaskFailedNotification;
use App\Notifications\CronJobNotification;
use App\Notifications\CronJobRecoveredNotification;
use App\Notifications\DatabaseRestoreNotification;
use App\Notifications\DeploymentFailedNotification;
use App\Notifications\DiskPressureNotification;
use App\Notifications\MonitorAlertNotification;
use App\Notifications\MonitorRecoveredNotification;
use App\Notifications\PanelUpdateFailedNotification;
use App\Notifications\PaymentFailedNotification;
use App\Notifications\PlanEndedNotification;
use App\Notifications\PlanStartedNotification;
use App\Notifications\ProvisioningFailedNotification;
use App\Notifications\ServerProvisionedNotification;
use App\Notifications\ServerReachableNotification;
use App\Notifications\ServerUnreachableNotification;
use App\Notifications\TeamInvitationNotification;
use App\Notifications\TrialEndingNotification;
use App\Notifications\WeeklyDigestNotification;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Monitors\MonitorLimit;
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
        $team = Team::factory()->for($owner, 'owner')->create(['name' => 'Northwind']);
        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
        $provider = CloudProvider::factory()->for($team)->create(['name' => 'Northwind Hetzner']);
        $server = Server::factory()->for($team)->fromProvider($provider)->create(['name' => 'web-1', 'ip_address' => '203.0.113.10', 'last_connected_at' => now()->subMinutes(12)]);
        $application = Application::factory()->for($team)->for($server)->create(['name' => 'shop', 'domain' => 'shop.northwind.example']);
        $database = ManagedDatabase::factory()->for($team)->for($server)->create(['name' => 'shop']);
        $now = CarbonImmutable::now();
        $limit = fn(MonitorKind $kind, float $threshold): MonitorLimit => new MonitorLimit($kind, $threshold, 10, true, 'default');
        $update = ['from' => ['version' => '0.8.45'], 'to' => ['version' => '0.8.46'], 'failed_step' => 'migrate', 'message' => 'A migration stopped with: SQLSTATE[42S01] table already exists.'];

        return [
            'deploy-failed' => [new DeploymentFailedNotification(self::failedDeployment($application, reached: false)), $owner],
            'deploy-failed-live' => [new DeploymentFailedNotification(self::failedDeployment($application, reached: true)), $owner],
            'server-unreachable' => [new ServerUnreachableNotification($server, 'The connection timed out after 10 seconds.'), $owner],
            'server-unreachable-again' => [new ServerUnreachableNotification($server, 'The connection timed out after 10 seconds.', 3, $now->subHours(5)), $owner],
            'server-reachable' => [new ServerReachableNotification($server, '14 minutes'), $owner],
            'app-not-answering' => [new AppNotAnsweringNotification($application, 'shop.northwind.example', 502, 3), $owner],
            'app-silent' => [new AppNotAnsweringNotification($application, 'shop.northwind.example', null, 3), $owner],
            'app-answering' => [new AppAnsweringNotification($application, 25), $owner],
            'app-out-of-memory' => [new ApplicationOomKilledNotification($application, 'web', 512, $now->subMinutes(3)), $owner],
            'app-toggled' => [new ApplicationToggledNotification($application, 'Queue worker turned on', 'Ada Lovelace'), $owner],
            'app-stopped' => [new ApplicationToggledNotification($application, 'The app was stopped', 'Ada Lovelace'), $owner],
            'certificate-expiring' => [new CertificateExpiringNotification($application, 'shop.northwind.example', 7), $owner],
            'cloud-task-failed' => [new CloudTaskFailedNotification($server, CloudTask::CREATE, 'Hetzner Cloud said the server type cx22 is sold out in fsn1.'), $owner],
            'cron-failed' => [new CronJobNotification($application, 'Send invoices', 'failed', $now->subMinutes(5)->getTimestamp(), 1, 'UTC'), $owner],
            'cron-missed' => [new CronJobNotification($application, 'Send invoices', 'missed', $now->subMinutes(5)->getTimestamp(), null, 'UTC'), $owner],
            'cron-recovered' => [new CronJobRecoveredNotification($application, 'Send invoices', $now->subMinutes(1)->getTimestamp(), 12, 'UTC'), $owner],
            'database-restored' => [new DatabaseRestoreNotification($database, true, 'Nov 29 at 02:30 UTC'), $owner],
            'database-restore-failed' => [new DatabaseRestoreNotification($database, false, 'Nov 29 at 02:30 UTC', 'The backup file was empty, so nothing was restored.'), $owner],
            'disk-pressure' => [new DiskPressureNotification($server, 88), $owner],
            'disk-full' => [new DiskPressureNotification($server, 96, critical: true), $owner],
            'memory-alert' => [new MonitorAlertNotification($server, MonitorKind::Memory, 91.4, $limit(MonitorKind::Memory, 90), 93.2), $owner],
            'cpu-alert' => [new MonitorAlertNotification($server, MonitorKind::Cpu, 100, $limit(MonitorKind::Cpu, 90), 100), $owner],
            'load-alert' => [new MonitorAlertNotification($server, MonitorKind::Load, 2.4, $limit(MonitorKind::Load, 2), 2.71), $owner],
            'monitor-recovered' => [new MonitorRecoveredNotification($server, MonitorKind::Memory, 14), $owner],
            'update-rolled-back' => [new PanelUpdateFailedNotification([...$update, 'state' => UpdateStatus::ROLLED_BACK]), $owner],
            'update-failed' => [new PanelUpdateFailedNotification([...$update, 'state' => UpdateStatus::FAILED]), $owner],
            'update-skipped' => [new PanelUpdateFailedNotification(['to' => ['version' => '0.8.46'], 'state' => 'aborted', 'message' => 'A deploy was running, so the update waits for tomorrow night.']), $owner],
            'payment-failed' => [new PaymentFailedNotification($team, Plan::Pro, $now->addDays(3)), $owner],
            'plan-ended' => [new PlanEndedNotification($team), $owner],
            'plan-started' => [new PlanStartedNotification($team, Plan::Pro), $owner],
            'provisioning-failed' => [new ProvisioningFailedNotification($server, 3, 'Installing PHP'), $owner],
            'server-ready' => [new ServerProvisionedNotification($server, 372), $owner],
            'team-invitation' => [new TeamInvitationNotification('Northwind', 'Ada Lovelace', app(TeamUrls::class)->canonical(route('invitations.show', ['slug' => (string) $team->slug, 'token' => 'preview-token'], false))), $owner],
            'trial-ending' => [new TrialEndingNotification($team, 3, $now->addDays(3)), $owner],
            'weekly-digest' => [new WeeklyDigestNotification(['deployed' => 12, 'failed' => 1, 'rollbacks' => 0, 'warnings' => 3]), $owner],
            'weekly-digest-quiet' => [new WeeklyDigestNotification(['deployed' => 0, 'failed' => 0, 'rollbacks' => 0, 'warnings' => 0]), $owner],
            'verify-email' => [new VerifyEmail, $owner],
            'reset-password' => [new ResetPassword('preview-token'), $owner],
        ];
    }

    private static function failedDeployment(Application $application, bool $reached): Deployment
    {
        $log = $reached
            ? "[14:02:01] clone: fetching main\n[14:02:09] deps: composer install\n[14:02:40] build: npm run build\n[14:03:02] migrate: php artisan migrate\n[14:03:10] health: checking the new release\n[14:03:12] swap: going live\nweb exited with status 1"
            : "[14:02:01] clone: fetching main\n[14:02:09] deps: composer install\n[14:02:40] build: npm run build\nERR_PNPM_OUTDATED_LOCKFILE";

        return Deployment::factory()->for($application)->create([
            'status' => DeploymentStatus::Failed,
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
