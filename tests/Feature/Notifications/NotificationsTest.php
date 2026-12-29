<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\MonitorKind;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Events\DeploymentFailed;
use App\Jobs\DetectStaleDeployments;
use App\Listeners\NotifyDeploymentFailed;
use App\Models\Application;
use App\Models\CloudProvider;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\ApplicationToggledNotification;
use App\Notifications\CertificateExpiringNotification;
use App\Notifications\CloudTaskFailedNotification;
use App\Notifications\CronJobNotification;
use App\Notifications\DatabaseRestoreNotification;
use App\Notifications\DeploymentFailedNotification;
use App\Notifications\DiskPressureNotification;
use App\Notifications\Mail\Step;
use App\Notifications\MonitorRecoveredNotification;
use App\Notifications\PaymentFailedNotification;
use App\Notifications\PlanStartedNotification;
use App\Notifications\Preferences;
use App\Notifications\ServerReachableNotification;
use App\Notifications\TeamInvitationNotification;
use App\Notifications\TeamNotifier;
use App\Notifications\WeeklyDigestNotification;
use App\Services\Cloud\Tasks\CloudTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

function notifyMember(Team $team, array $preferences = [], TeamRole $role = TeamRole::Member): User
{
    $user = User::factory()->create(['notification_preferences' => $preferences === [] ? null : $preferences]);
    $team->members()->attach($user, ['role' => $role->value]);

    return $user;
}

function notifyFailedDeployment(Team $team, string $log): Deployment
{
    $server = Server::factory()->for($team)->create(['name' => 'web-1']);
    $application = Application::factory()->for($team)->for($server)->create(['name' => 'Shop']);

    return Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Failed, 'log' => $log]);
}

test('the failure listener is registered for failed deployments', function () {
    Event::fake();

    Event::assertListening(DeploymentFailed::class, NotifyDeploymentFailed::class);
});

test('a failed deployment emails every member of its team, even one who tried to opt out', function () {
    Notification::fake();
    $team = Team::factory()->create();
    $member = notifyMember($team);
    $optedOut = notifyMember($team, ['deploy_failed' => false]);
    $outsider = notifyMember(Team::factory()->create());
    $deployment = notifyFailedDeployment($team, '[10:00:00] clone: fetching over https');

    DeploymentFailed::dispatch($deployment);

    Notification::assertSentTo([$member, $optedOut], DeploymentFailedNotification::class, fn(DeploymentFailedNotification $notification): bool => $notification->deployment->is($deployment));
    Notification::assertNotSentTo($outsider, DeploymentFailedNotification::class);
});

test('a deployment that timed out on the server notifies the team too', function () {
    Notification::fake();
    $team = Team::factory()->create();
    $member = notifyMember($team);
    $deployment = notifyFailedDeployment($team, '');
    $deployment->forceFill(['status' => DeploymentStatus::Running, 'started_at' => now()->subHour()])->save();

    (new DetectStaleDeployments)->handle();

    Notification::assertSentTo($member, DeploymentFailedNotification::class);
});

test('a failed deployment of an application whose team is gone emails nobody', function () {
    Notification::fake();
    $team = Team::factory()->create();
    notifyMember($team);
    $deployment = notifyFailedDeployment($team, '');
    $team->delete();

    DeploymentFailed::dispatch($deployment->fresh());

    Notification::assertNothingSent();
});

test('the team notifier only reaches members who want that kind of email', function () {
    Notification::fake();
    $team = Team::factory()->create();
    $wanting = notifyMember($team);
    $optedOut = notifyMember($team, ['toggle_changes' => false]);
    $digestOnly = notifyMember($team, ['weekly_digest' => true]);
    $notification = new ApplicationToggledNotification(Application::factory()->for($team)->create(), 'The app was stopped', 'Ada');

    app(TeamNotifier::class)->send($team, Preferences::TOGGLE_CHANGES, $notification);

    Notification::assertSentTo([$wanting, $digestOnly], ApplicationToggledNotification::class);
    Notification::assertNotSentTo($optedOut, ApplicationToggledNotification::class);
});

test('the team notifier leaves out the person who caused the change', function () {
    Notification::fake();
    $team = Team::factory()->create();
    $actor = notifyMember($team, role: TeamRole::Owner);
    $teammate = notifyMember($team);
    $notification = new ApplicationToggledNotification(Application::factory()->for($team)->create(), 'The app was started', $actor->name);

    app(TeamNotifier::class)->send($team, Preferences::TOGGLE_CHANGES, $notification, User::find($actor->id));

    Notification::assertSentTo($teammate, ApplicationToggledNotification::class);
    Notification::assertNotSentTo($actor, ApplicationToggledNotification::class);
});

test('the team notifier sends nothing without a team or without anyone to tell', function () {
    Notification::fake();
    $team = Team::factory()->create();
    $only = notifyMember($team, ['disk_pressure' => false]);
    $notification = new DiskPressureNotification(Server::factory()->for($team)->create(), 90);

    app(TeamNotifier::class)->send(null, Preferences::DISK_PRESSURE, $notification);
    app(TeamNotifier::class)->send($team, Preferences::DISK_PRESSURE, $notification);
    app(TeamNotifier::class)->send(Team::factory()->create(), Preferences::DISK_PRESSURE, $notification);

    Notification::assertNothingSent();
    Notification::assertNotSentTo($only, DiskPressureNotification::class);
});

test('every panel notification is a queued email', function (object $notification) {
    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->and($notification->via(new User))->toBe(['mail']);
})->with([
    'deploy failed' => fn() => new DeploymentFailedNotification(new Deployment),
    'disk pressure' => fn() => new DiskPressureNotification(new Server, 90),
    'toggle changed' => fn() => new ApplicationToggledNotification(new Application, 'The app was stopped', null),
    'weekly digest' => fn() => new WeeklyDigestNotification(['deployed' => 0, 'failed' => 0, 'rollbacks' => 0, 'warnings' => 0]),
]);

test('a failure before the swap is emailed as having changed nothing', function () {
    $team = Team::factory()->create();
    $deployment = notifyFailedDeployment($team, implode("\n", [
        '[10:00:00] clone: fetching over https',
        '[10:00:04] migrate: running migrations against release 20260913100000',
        '[10:00:09] deploy failed. the current release is untouched.',
    ]));

    $mail = (new DeploymentFailedNotification($deployment))->toMail(new User);

    expect($mail->subject)->toBe('Shop failed to deploy, nothing changed')
        ->and($mail->greeting)->toBe('Shop failed to deploy')
        ->and($mail->introLines)->toBe(['It failed while running migrations on web-1. The current release kept serving the whole time, so no one saw an error page.'])
        ->and($mail->actionText)->toBe('Read the log')
        ->and($mail->actionUrl)->toBe('http://localhost/' . $team->slug . '/servers/web-1/applications/shop/deployments/' . $deployment->getRouteKey());
});

test('a script that prints its own times is still named as what failed', function () {
    $deployment = notifyFailedDeployment(Team::factory()->create(), "[10:00:00] clone: fetching over https\n[10:00:04] script: running your deploy script\n[10:00:06] building: assets\n[10:00:09] deploy failed. the current release is untouched.");

    expect((new DeploymentFailedNotification($deployment))->toMail(new User)->introLines[0])->toStartWith('It failed while running your deploy script on web-1.');
});

test('a failure after the swap that was not about processes sends the reader to the log', function () {
    $deployment = notifyFailedDeployment(Team::factory()->create(), "[10:00:06] swap: current → releases/20260913100000\n[10:00:07] watch: starting coresmith-app-shop-web\n[10:00:09] deploy failed after the symlink swap. releases/20260913100000 is live, check its processes.");

    expect((new DeploymentFailedNotification($deployment))->toMail(new User)->introLines)->toBe(['It failed on web-1 after the switch, so the new release is the one serving now. The log shows what stopped it.']);
});

test('a failure after the swap is emailed as live and needing a look', function () {
    $team = Team::factory()->create();
    $deployment = notifyFailedDeployment($team, implode("\n", [
        '[10:00:00] clone: fetching over https',
        '[10:00:06] swap: current → releases/20260913100000',
        '[10:00:09] deploy failed after the symlink swap. releases/20260913100000 is live, check its processes.',
    ]));
    $deployment->forceFill(['start_failed' => true])->save();

    $mail = (new DeploymentFailedNotification($deployment))->toMail(new User);

    expect($mail->subject)->toBe('Shop failed to deploy after going live')
        ->and($mail->greeting)->toBe('Shop failed after going live')
        ->and($mail->introLines)->toBe(["It failed on web-1 after the switch, so the new release is the one serving now. Check its processes on the app's page."]);
});

test('a failure with no phase recorded is emailed as a failed deploy', function () {
    $deployment = notifyFailedDeployment(Team::factory()->create(), 'Deployment timed out with no response for 15 minutes.');
    $deployment->forceFill(['started_at' => now()->subMinutes(15), 'finished_at' => now()])->save();

    expect((new DeploymentFailedNotification($deployment))->toMail(new User)->introLines[0])->toStartWith('It failed during the deploy on web-1.');
});

test('a deploy that never started says so, and shows when it was queued', function () {
    $deployment = notifyFailedDeployment(Team::factory()->create(), 'This deploy was queued 30 minutes ago and never started.');
    $deployment->forceFill(['started_at' => null, 'finished_at' => '2026-12-10 14:32:01', 'created_at' => '2026-12-10 14:02:01'])->save();

    $mail = (new DeploymentFailedNotification($deployment->fresh()))->toMail(new User);

    expect($mail->introLines)->toBe(['It never started on web-1. The current release kept serving the whole time, so no one saw an error page.'])
        ->and(array_column($mail->viewData['facts'], 'value', 'label'))->toBe(['Queued' => 'Dec 10, 14:02 UTC']);
});

test('a deploy that stopped before its first step shows when it started and how long it ran', function () {
    $deployment = notifyFailedDeployment(Team::factory()->create(), "Coresmith couldn't reach the server.");
    $deployment->forceFill(['started_at' => '2026-12-10 14:02:01', 'finished_at' => '2026-12-10 14:02:33'])->save();

    $mail = (new DeploymentFailedNotification($deployment->fresh()))->toMail(new User);

    expect($mail->viewData)->not->toHaveKey('steps')
        ->and(array_column($mail->viewData['facts'], 'value', 'label'))->toBe(['Started' => 'Dec 10, 14:02 UTC', 'Stopped after' => '32s']);
});

test('a disk pressure email names the server, the level and what pruning keeps', function () {
    $server = Server::factory()->create(['name' => 'web-1']);

    $mail = (new DiskPressureNotification($server, 86))->toMail(new User);

    expect($mail->subject)->toBe("web-1's disk is 86% full")
        ->and($mail->introLines)->toBe([
            "Deploys stop at 95%, so there's still room, but not much.",
            'Coresmith already prunes each app to its last 5 releases, plus the live one.',
        ])
        ->and($mail->actionText)->toBe('Open web-1')
        ->and($mail->actionUrl)->toBe('http://localhost/' . $server->team->slug . '/servers/web-1');
});

test('an app change shows the switches as they are after it', function () {
    $application = Application::factory()->create(['name' => 'Shop', 'framework' => 'laravel', 'quick_deploy' => true, 'domain' => 'shop.example.com']);

    $mail = (new ApplicationToggledNotification($application, 'Auto deploy turned on', 'Ada Lovelace'))->toMail(new User);

    expect(array_column(array_map(fn(Step $step): array => [$step->label, $step->status], $mail->viewData['steps']), 1, 0))->toBe(['App' => 'On', 'Queue worker' => 'Off', 'Scheduler' => 'Off', 'Sleep when idle' => 'Off', 'Maintenance page' => 'Off', 'Auto deploy' => 'On']);
});

test('a toggle email says what changed, who changed it and links to the application', function (?string $actor, string $line) {
    $application = Application::factory()->create(['name' => 'Shop']);

    $mail = (new ApplicationToggledNotification($application, 'The app was stopped', $actor))->toMail(new User);

    expect($mail->subject)->toBe('The app was stopped · Shop')
        ->and($mail->introLines)->toBe([$line])
        ->and($mail->actionText)->toBe('Open Shop')
        ->and($mail->actionUrl)->toBe('http://localhost/' . $application->team->slug . '/servers/' . $application->server->handle . '/applications/shop');
})->with([
    'a named person' => ['Ada Lovelace', 'Ada Lovelace made the change in Coresmith. No deploy was needed.'],
    'nobody named' => [null, 'Someone made the change in Coresmith. No deploy was needed.'],
]);

test('the weekly digest counts in words that match the numbers', function (array $summary, string $headline, string $preview) {
    $mail = (new WeeklyDigestNotification($summary))->toMail(new User);

    expect($mail->subject)->toBe('Your week on Coresmith')
        ->and($mail->greeting)->toBe($headline)
        ->and($mail->viewData['preview'])->toBe($preview)
        ->and(array_column($mail->viewData['facts'], 'value', 'label'))->toBe(['Went live' => (string) $summary['deployed'], 'Failed' => (string) $summary['failed'], 'Rollbacks' => (string) $summary['rollbacks'], 'Warnings' => (string) $summary['warnings']])
        ->and($mail->actionText)->toBe('Open the fleet')
        ->and($mail->actionUrl)->toBe(route('dashboard'));
})->with([
    'singular' => [
        ['deployed' => 1, 'failed' => 1, 'rollbacks' => 1, 'warnings' => 1],
        '1 deploy went live this week',
        '1 went live, 1 failed, 1 rollback, 1 warning.',
    ],
    'plural' => [
        ['deployed' => 12, 'failed' => 2, 'rollbacks' => 3, 'warnings' => 0],
        '12 deploys went live this week',
        '12 went live, 2 failed, 3 rollbacks, 0 warnings.',
    ],
]);

test('a week with nothing in it says so instead of listing zeros', function () {
    $mail = (new WeeklyDigestNotification(['deployed' => 0, 'failed' => 0, 'rollbacks' => 0, 'warnings' => 0, 'servers' => 2, 'apps' => 5]))->toMail(new User);

    expect($mail->greeting)->toBe('A quiet week')
        ->and($mail->introLines)->toBe(['No deploys, rollbacks or warnings since last Monday.'])
        ->and(array_column($mail->viewData['facts'], 'value', 'label'))->toBe(['Servers' => '2', 'Apps' => '5']);
});

test('a failed provider task mail says what failed and why, and links to the server', function (string $type, string $subject) {
    $server = Server::factory()->fromProvider(CloudProvider::factory()->create())->create(['name' => 'outpost-02']);
    $notice = new CloudTaskFailedNotification($server, $type, 'Hetzner Cloud refused the request.');
    $mail = $notice->toMail(new User);

    expect($notice)->toBeInstanceOf(ShouldQueue::class)
        ->and($notice->via(new User))->toBe(['mail'])
        ->and($mail->subject)->toBe($subject)
        ->and($mail->introLines)->toBe(['Hetzner Cloud refused the request.'])
        ->and($mail->actionText)->toBe('Open outpost-02')
        ->and($mail->actionUrl)->toBe('http://localhost/' . $server->team->slug . '/servers/outpost-02');
})->with([
    'a creation' => [CloudTask::CREATE, 'Creating outpost-02 at Hetzner Cloud failed'],
    'a destroy' => [CloudTask::DESTROY, 'Destroying outpost-02 at Hetzner Cloud failed'],
    'a resize' => [CloudTask::RESIZE, 'Resizing outpost-02 at Hetzner Cloud failed'],
]);

test('a failed provider task shows the step it stopped at', function () {
    $server = Server::factory()->fromProvider(CloudProvider::factory()->create())->create(['provider_task' => ['type' => CloudTask::RESIZE, 'state' => CloudTask::FAILED, 'step' => 'wait_change', 'data' => ['power_cycle' => false]]]);

    $steps = (new CloudTaskFailedNotification($server, CloudTask::RESIZE, 'Refused.', 'wait_change'))->toMail(new User)->viewData['steps'];

    expect(array_map(fn(Step $step): string => "{$step->label}: {$step->status}", $steps))->toBe(['Change the size: Failed', 'Sign in: Not run']);
});

test('a resize that fell back shows the step that made it fall back', function () {
    $server = Server::factory()->fromProvider(CloudProvider::factory()->create())->create(['provider_task' => ['type' => CloudTask::RESIZE, 'state' => CloudTask::FAILED, 'step' => 'recover', 'data' => ['power_cycle' => true, 'failed_step' => 'change', 'restarted' => true]]]);

    $steps = (new CloudTaskFailedNotification($server, CloudTask::RESIZE, 'Refused.', 'recover'))->toMail(new User)->viewData['steps'];

    expect(array_map(fn(Step $step): string => "{$step->label}: {$step->status}", $steps))->toBe(['Shut down: Done', 'Change the size: Failed', 'Start it up: Done', 'Sign in: Not run']);
});

test('a server that could not be destroyed shows what may still be billed', function () {
    $server = Server::factory()->fromProvider(CloudProvider::factory()->create())->create(['name' => 'outpost-02']);

    $mail = (new CloudTaskFailedNotification($server, CloudTask::DESTROY, 'Refused.', 'delete'))->toMail(new User);

    expect(array_column($mail->viewData['facts'], 'value', 'label'))->toBe(['Provider' => 'Hetzner Cloud', 'Size' => 'cx22', 'Cost' => '€4.35/mo']);
});

test('a server whose provider account is gone names no provider', function () {
    $server = Server::factory()->create(['provider_size' => 'cx22']);

    $mail = (new CloudTaskFailedNotification($server, CloudTask::DESTROY, 'Refused.', 'delete'))->toMail(new User);

    expect(array_column($mail->viewData['facts'], 'value', 'label'))->toBe(['Size' => 'cx22']);
});

test('an email queued before an update still renders after it', function (Closure $make, array $added) {
    $notification = $make();
    $queued = array_diff_key($notification->__serialize(), array_flip($added));
    $restored = (new ReflectionClass($notification))->newInstanceWithoutConstructor();
    $restored->__unserialize($queued);

    expect((string) $restored->toMail(new User)->render())->toContain('header-cell');
})->with([
    'a recovery' => [fn() => new MonitorRecoveredNotification(Server::factory()->create(), MonitorKind::Cpu, 12), ['latest', 'limit']],
    'a server answering again' => [fn() => new ServerReachableNotification(Server::factory()->create(), '47m 00s'), ['since']],
    'a certificate' => [fn() => new CertificateExpiringNotification(Application::factory()->create(), 'a.example.com', 5), ['expires']],
    'a cloud task' => [fn() => new CloudTaskFailedNotification(Server::factory()->create(), CloudTask::CREATE, 'Refused.'), ['step']],
    'a failed cron job' => [fn() => new CronJobNotification(Application::factory()->create(), 'Send invoices', 'failed', 1797338789, 1, 'UTC'), ['seconds', 'lastRan', 'schedule', 'sentence']],
    'a missed cron job' => [fn() => new CronJobNotification(Application::factory()->create(), 'Send invoices', 'missed', 1797338789, null, 'UTC'), ['seconds', 'lastRan', 'schedule', 'sentence']],
    'a restore' => [fn() => new DatabaseRestoreNotification(ManagedDatabase::factory()->create(), false, 'Nov 29, 02:30', 'It stopped.'), ['steps']],
    'a failed payment' => [fn() => new PaymentFailedNotification(Team::factory()->create(), null, null), ['amount']],
    'a started plan' => [fn() => new PlanStartedNotification(Team::factory()->create(), Plan::Pro), ['price', 'renewsAt']],
    'an invitation' => [fn() => new TeamInvitationNotification('Northwind', 'Ada', 'http://localhost/join/a/b'), ['role', 'expires']],
]);
