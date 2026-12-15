<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\MonitorKind;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Events\ServerProvisioned;
use App\Events\ServerProvisioningFailed;
use App\Jobs\CollectServerMetrics;
use App\Listeners\NotifyProvisioning;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Monitor;
use App\Models\MonitorAlert;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Team;
use App\Models\User;
use App\Notifications\ApplicationOomKilledNotification;
use App\Notifications\DiskPressureNotification;
use App\Notifications\Mail\Step;
use App\Notifications\MonitorAlertNotification;
use App\Notifications\MonitorRecoveredNotification;
use App\Notifications\Preferences;
use App\Notifications\ProvisioningFailedNotification;
use App\Notifications\ServerProvisionedNotification;
use App\Notifications\TeamNotifier;
use App\Services\Monitors\MonitorLimit;
use App\Services\Monitors\ReadingMonitor;
use App\Services\Panel\ActivityFeed;
use App\Services\Panel\FleetSnapshot;
use App\Services\Server\MetricsCollector;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function alertsMember(Team $team, array $preferences = []): User
{
    $user = User::factory()->create(['notification_preferences' => $preferences === [] ? null : $preferences]);
    $team->members()->attach($user, ['role' => TeamRole::Member->value]);

    return $user;
}

function alertsProbe(int $memory = 40, int $disk = 40): string
{
    return "cpu=12.5\nmemory={$memory}\ndisk={$disk}\nload=0.42,0.51,0.60\nnet=1000,2000\nuptime=93630\n";
}

function alertsConnection(Server $server, string $probe): SSHConnection
{
    return (new SSHConnection($server, (new FakeSSHTransport)->respondTo('top -bn1', $probe)))->connect();
}

function alertsServer(): Server
{
    return Server::factory()->create(['name' => 'web-1', 'status' => ServerStatus::Active, 'host_key_fingerprint' => null]);
}

function alertsCollect(Server $server, int $memory = 40, int $disk = 40): ServerMetric
{
    return (new MetricsCollector)->collect(alertsConnection($server, alertsProbe($memory, $disk)));
}

function alertsReading(Server $server, int|float $memory, int $minutesAgo): ServerMetric
{
    return ServerMetric::factory()->for($server)->create(['memory_percent' => $memory, 'disk_percent' => 40, 'recorded_at' => now()->subMinutes($minutesAgo)]);
}

function alertsHighMemory(Server $server, int|float $memory = 96): void
{
    foreach ([4, 3, 2, 1] as $minutesAgo) {
        alertsReading($server, $memory, $minutesAgo);
    }
}

function alertsRow(Model $subject, string $description, array $properties, CarbonInterface $at): void
{
    activity()->performedOn($subject)->withProperties($properties)->log($description);

    Activity::query()->latest('id')->firstOrFail()->forceFill(['created_at' => $at])->save();
}

function alertsKill(string $unit, int $secondsAgo): string
{
    return json_encode([
        'UNIT' => $unit . '.service',
        'MESSAGE' => $unit . '.service: A process of this unit has been killed by the OOM killer.',
        '__REALTIME_TIMESTAMP' => (string) (now()->subSeconds($secondsAgo)->getTimestamp() * 1000000),
    ], JSON_THROW_ON_ERROR);
}

function alertsRead(Server $server, string ...$lines): void
{
    $transport = (new FakeSSHTransport)->respondTo('journalctl --since', implode("\n", $lines));

    app(MetricsCollector::class)->recordOomKills((new SSHConnection($server, $transport))->connect());
}

function alertsApplication(Server $server, string $slug, array $attributes = []): Application
{
    return Application::factory()->for($server->team)->for($server)->create(array_merge(['name' => ucfirst($slug), 'slug' => $slug], $attributes));
}

function alertsRun(Server $server, FakeSSHTransport $transport): void
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app()->call([new CollectServerMetrics($server), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

function alertsSent(User $user, string $class): array
{
    return Notification::sent($user, $class)->values()->all();
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 14:05:09'));
});

test('the provisioning listener hears both a finished and a stopped provision', function () {
    Event::fake();

    Event::assertListening(ServerProvisioned::class, NotifyProvisioning::class);
    Event::assertListening(ServerProvisioningFailed::class, NotifyProvisioning::class);
});

test('a finished provision emails the team', function () {
    Notification::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);
    $outsider = alertsMember(Team::factory()->create());

    (new NotifyProvisioning(app(TeamNotifier::class)))->handle(new ServerProvisioned($server, 372));

    Notification::assertSentTo($member, ServerProvisionedNotification::class, fn(ServerProvisionedNotification $notification): bool => $notification->server->is($server) && $notification->durationSeconds === 372);
    Notification::assertNotSentTo($outsider, ServerProvisionedNotification::class);

    $mail = alertsSent($member, ServerProvisionedNotification::class)[0]->toMail($member);

    expect($mail->subject)->toBe('web-1 is ready')
        ->and($mail->introLines)->toBe(['Provisioned and hardened in 6m 12s. Add an app to deploy to it.'])
        ->and($mail->actionText)->toBe('Open web-1')
        ->and($mail->actionUrl)->toBe('http://localhost/' . $server->team->slug . '/servers/web-1');
});

test('a provision that stopped emails the team', function () {
    Notification::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);

    ServerProvisioningFailed::dispatch($server, 2, 'Base system');

    Notification::assertSentTo($member, ProvisioningFailedNotification::class, fn(ProvisioningFailedNotification $notification): bool => $notification->server->is($server) && $notification->phase === 2 && $notification->phaseName === 'Base system');
});

test('people who turned provisioning off are not emailed', function () {
    Notification::fake();
    $server = alertsServer();
    $wanting = alertsMember($server->team);
    $others = alertsMember($server->team, ['server_alerts' => false, 'disk_pressure' => false]);
    $optedOut = alertsMember($server->team, ['provisioning' => false]);

    ServerProvisioned::dispatch($server, 372);
    ServerProvisioningFailed::dispatch($server, 2, 'Base system');

    Notification::assertSentTo([$wanting, $others], ServerProvisionedNotification::class);
    Notification::assertSentTo([$wanting, $others], ProvisioningFailedNotification::class);
    Notification::assertNotSentTo($optedOut, ServerProvisionedNotification::class);
    Notification::assertNotSentTo($optedOut, ProvisioningFailedNotification::class);
});

test('a provision on a server whose team is gone emails nobody', function () {
    Notification::fake();
    $server = alertsServer();
    alertsMember($server->team);
    $server->team->delete();

    ServerProvisioned::dispatch($server->fresh(), 372);
    ServerProvisioningFailed::dispatch($server->fresh(), 2, 'Base system');

    Notification::assertNothingSent();
});

test('a mail that cannot be queued is reported and never thrown at the provision', function (string $stage) {
    Exceptions::fake();
    $server = alertsServer();
    alertsMember($server->team);
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Queue is down'));

    app(NotifyProvisioning::class)->handle($stage === 'finished' ? new ServerProvisioned($server, 372) : new ServerProvisioningFailed($server, 2, 'Base system'));

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn(RuntimeException $e): bool => $e->getMessage() === 'Queue is down');
})->with([
    'a finished provision' => ['finished'],
    'a provision that stopped' => ['stopped'],
]);

test('disk at 95% sends the critical mail once while a warning is open', function () {
    Notification::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);

    alertsCollect($server, disk: 85);
    $this->travel(1)->minutes();
    alertsCollect($server, disk: 96);

    Notification::assertSentTo($member, DiskPressureNotification::class, fn(DiskPressureNotification $notification): bool => $notification->critical && $notification->percent === 96 && $notification->server->is($server));

    $this->travel(1)->minutes();
    alertsCollect($server, disk: 96);

    Notification::assertSentTimes(DiskPressureNotification::class, 2);

    $rows = Activity::query()->where('description', 'disk_pressure')->oldest('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[1]->properties->toArray())->toBeInAnyKeyOrder(['percent' => 96, 'level' => 'critical'])
        ->and(MonitorAlert::query()->sole()->level)->toBe('critical');
});

test('an open disk alert sends nothing more while the disk stays full, even a day later', function () {
    Notification::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);

    alertsCollect($server, disk: 85);
    alertsCollect($server, disk: 96);
    alertsCollect($server, disk: 86);
    alertsCollect($server, disk: 97);
    $this->travel(25)->hours();
    alertsCollect($server, disk: 96);

    expect(array_map(fn(DiskPressureNotification $notification): bool => $notification->critical, alertsSent($member, DiskPressureNotification::class)))->toBe([false, true])
        ->and(Activity::query()->where('description', 'disk_pressure')->oldest('id')->get()->map(fn(Activity $row): string => $row->properties['level'])->all())->toBe(['warning', 'critical']);
});

test('a disk under the line for five minutes closes its alert, and the next rise warns again', function () {
    Notification::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);

    alertsCollect($server, disk: 85);

    foreach (range(1, 6) as $minute) {
        $this->travel(1)->minutes();
        alertsCollect($server, disk: 70);
    }

    $recovered = alertsSent($member, MonitorRecoveredNotification::class);

    expect($recovered)->toHaveCount(1)
        ->and($recovered[0]->kind)->toBe(MonitorKind::Disk)
        ->and($recovered[0]->minutes)->toBe(1)
        ->and(MonitorAlert::query()->sole()->closed_at)->not->toBeNull()
        ->and(Activity::query()->where('description', 'monitor_recovered')->sole()->properties->toArray())->toBeInAnyKeyOrder(['kind' => 'disk', 'minutes' => 1]);

    $this->travel(1)->minutes();
    alertsCollect($server, disk: 88);

    Notification::assertSentToTimes($member, DiskPressureNotification::class, 2);
});

test('both disk mails follow Disk warnings, not Server problems', function () {
    Notification::fake();
    $server = alertsServer();
    $wanting = alertsMember($server->team);
    $noServerAlerts = alertsMember($server->team, ['server_alerts' => false]);
    $noDisk = alertsMember($server->team, ['disk_pressure' => false]);

    alertsCollect($server, disk: 85);
    alertsCollect($server, disk: 96);

    Notification::assertSentToTimes($wanting, DiskPressureNotification::class, 2);
    Notification::assertSentToTimes($noServerAlerts, DiskPressureNotification::class, 2);
    Notification::assertNotSentTo($noDisk, DiskPressureNotification::class);
});

test('a disk alert that cannot be sent is reported, leaves no row and is retried the next minute', function () {
    Exceptions::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Queue is down'));

    $metric = alertsCollect($server, disk: 96);

    expect($metric->exists)->toBeTrue()
        ->and(Activity::query()->where('description', 'disk_pressure')->exists())->toBeFalse()
        ->and(MonitorAlert::query()->exists())->toBeFalse();
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn(RuntimeException $e): bool => $e->getMessage() === 'Queue is down');

    Notification::fake();
    $this->travel(1)->minutes();
    alertsCollect($server, disk: 96);

    Notification::assertSentTo($member, DiskPressureNotification::class, fn(DiskPressureNotification $notification): bool => $notification->critical && $notification->percent === 96);
    expect(Activity::query()->where('description', 'disk_pressure')->count())->toBe(1);
});

test('memory at 95% for four minutes emails once, holds quietly and warns again only after it recovers', function () {
    Notification::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);
    alertsHighMemory($server, 95);

    alertsCollect($server, memory: 98);

    Notification::assertSentTo($member, MonitorAlertNotification::class, fn(MonitorAlertNotification $notification): bool => $notification->server->is($server) && $notification->kind === MonitorKind::Memory && $notification->value === 95.0);
    expect(Activity::query()->where('description', 'memory_pressure')->sole()->properties->toArray())->toBeInAnyKeyOrder(['percent' => 95, 'minutes' => 4]);

    $this->travel(1)->minutes();
    alertsCollect($server, memory: 99);
    $this->travel(25)->hours();

    foreach (range(1, 3) as $reading) {
        alertsCollect($server, memory: 99);
        $this->travel(1)->minutes();
    }

    Notification::assertSentTimes(MonitorAlertNotification::class, 1);

    foreach (range(1, 6) as $reading) {
        alertsCollect($server, memory: 40);
        $this->travel(1)->minutes();
    }

    Notification::assertSentTimes(MonitorRecoveredNotification::class, 1);

    foreach (range(1, 5) as $reading) {
        alertsCollect($server, memory: 99);
        $this->travel(1)->minutes();
    }

    Notification::assertSentTimes(MonitorAlertNotification::class, 2);
    expect(Activity::query()->where('description', 'memory_pressure')->count())->toBe(2);
});

test('the memory mail names the latest reading, and the lowest of the four minutes as the level it stayed at, rounded down', function (array $earlier, int $latest, int $named) {
    Notification::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);

    foreach ($earlier as [$memory, $minutesAgo]) {
        alertsReading($server, $memory, $minutesAgo);
    }

    alertsCollect($server, memory: $latest);

    $mail = alertsSent($member, MonitorAlertNotification::class)[0]->toMail($member);

    expect($mail->subject)->toBe("web-1's memory is at {$latest}%")
        ->and($mail->introLines[0])->toBe("Memory has stayed at {$named}% or more for 4 minutes. An app that asks for more is stopped and started again.")
        ->and(Activity::query()->where('description', 'memory_pressure')->sole()->properties->toArray())->toBeInAnyKeyOrder(['percent' => $named, 'minutes' => 4]);
})->with([
    'the first is the lowest' => [[[95, 4], [97, 3], [97, 2], [96, 1]], 98, 95],
    'the middle is the lowest' => [[[98, 4], [97, 3], [96, 2], [97, 1]], 97, 96],
    'the latest is the lowest' => [[[98, 4], [98, 3], [98, 2], [97, 1]], 96, 96],
    'a fraction is rounded down, never up' => [[[97, 4], [97, 3], [95.6, 2], [97, 1]], 98, 95],
]);

test('a memory alert that cannot be sent is reported, leaves no row and is retried the next minute', function () {
    Exceptions::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);
    alertsHighMemory($server);
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Queue is down'));

    $metric = alertsCollect($server, memory: 98);

    expect($metric->exists)->toBeTrue()
        ->and(Activity::query()->where('description', 'memory_pressure')->exists())->toBeFalse()
        ->and(MonitorAlert::query()->exists())->toBeFalse();
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn(RuntimeException $e): bool => $e->getMessage() === 'Queue is down');

    Notification::fake();
    $this->travel(1)->minutes();
    alertsCollect($server, memory: 99);

    Notification::assertSentTo($member, MonitorAlertNotification::class, fn(MonitorAlertNotification $notification): bool => $notification->value === 96.0);
    expect(Activity::query()->where('description', 'memory_pressure')->count())->toBe(1);
});

test('a memory spike does not email', function (array $readings) {
    Notification::fake();
    $server = alertsServer();
    alertsMember($server->team);

    foreach ($readings as [$memory, $minutesAgo]) {
        alertsReading($server, $memory, $minutesAgo);
    }

    alertsCollect($server, memory: 98);

    Notification::assertNothingSent();
    expect(Activity::query()->where('description', 'memory_pressure')->exists())->toBeFalse();
})->with([
    'a low reading in between' => [[[96, 4], [96, 3], [40, 2], [96, 1]]],
    'high readings for three of the four minutes' => [[[97, 3], [97, 2], [97, 1]]],
    'high readings too long ago' => [[[96, 7], [97, 6]]],
    'only one earlier reading' => [[[97, 1]]],
    'no earlier readings' => [[]],
]);

test('the memory line is 95%: at it counts, under it does not', function (int $first, int $second, int $latest, bool $emailed) {
    Notification::fake();
    $server = alertsServer();
    alertsMember($server->team);
    alertsReading($server, $first, minutesAgo: 4);
    alertsReading($server, $first, minutesAgo: 3);
    alertsReading($server, $second, minutesAgo: 2);
    alertsReading($server, $second, minutesAgo: 1);

    alertsCollect($server, memory: $latest);

    expect(Activity::query()->where('description', 'memory_pressure')->exists())->toBe($emailed);

    if ($emailed) {
        Notification::assertSentTimes(MonitorAlertNotification::class, 1);
    } else {
        Notification::assertNothingSent();
    }
})->with([
    'every reading at the line' => [95, 95, 95, true],
    'the first under it' => [94, 96, 96, false],
    'the second under it' => [96, 94, 96, false],
    'the latest under it' => [97, 97, 94, false],
]);

test('another server\'s readings do not count towards this one', function () {
    Notification::fake();
    $server = alertsServer();
    $other = alertsServer();
    alertsMember($server->team);
    alertsMember($other->team);
    alertsReading($other, 97, minutesAgo: 4);
    alertsReading($other, 97, minutesAgo: 3);
    alertsReading($other, 97, minutesAgo: 2);
    alertsReading($server, 97, minutesAgo: 1);

    alertsCollect($server, memory: 98);

    Notification::assertNothingSent();
});

test('memory and memory kill mails follow Server problems, not the disk or provisioning rows', function () {
    Notification::fake();
    $server = alertsServer();
    alertsApplication($server, 'shop');
    $wanting = alertsMember($server->team);
    $quiet = alertsMember($server->team, ['server_alerts' => false]);
    $noDisk = alertsMember($server->team, ['disk_pressure' => false, 'provisioning' => false]);
    alertsHighMemory($server);

    alertsCollect($server, memory: 98);
    alertsRead($server, alertsKill('coresmith-app-shop-web', 20));

    Notification::assertSentTo([$wanting, $noDisk], MonitorAlertNotification::class);
    Notification::assertSentTo([$wanting, $noDisk], ApplicationOomKilledNotification::class);
    Notification::assertNotSentTo($quiet, MonitorAlertNotification::class);
    Notification::assertNotSentTo($quiet, ApplicationOomKilledNotification::class);
});

test('the first memory kill of the day emails, the rest are only logged', function () {
    Notification::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);
    $shop = alertsApplication($server, 'shop', ['app_size' => 'medium']);
    $blog = alertsApplication($server, 'blog');

    alertsRead(
        $server,
        alertsKill('coresmith-app-shop-web', 50),
        alertsKill('coresmith-app-shop-queue-worker', 30),
        alertsKill('coresmith-app-blog-web', 20),
    );

    $kills = Activity::query()->where('description', 'app_oom_killed')->get();

    expect($kills->where('subject_id', $shop->id))->toHaveCount(2)
        ->and($kills->where('subject_id', $blog->id))->toHaveCount(1);

    Notification::assertSentTimes(ApplicationOomKilledNotification::class, 2);
    Notification::assertSentTo($member, ApplicationOomKilledNotification::class, fn(ApplicationOomKilledNotification $notification): bool => $notification->application->is($shop) && $notification->process === 'web' && $notification->limitMb === 512 && $notification->at->toIso8601String() === '2026-09-14T14:04:19+00:00');
    Notification::assertSentTo($member, ApplicationOomKilledNotification::class, fn(ApplicationOomKilledNotification $notification): bool => $notification->application->is($blog) && $notification->process === 'web' && $notification->limitMb === 256 && $notification->at->toIso8601String() === '2026-09-14T14:04:49+00:00');

    $this->travel(2)->minutes();
    alertsRead($server, alertsKill('coresmith-app-shop-web', 5));

    Notification::assertSentTimes(ApplicationOomKilledNotification::class, 2);
    expect(Activity::query()->where('description', 'app_oom_killed')->where('subject_id', $shop->id)->count())->toBe(3);

    $this->travel(10)->hours();
    alertsRead($server, alertsKill('coresmith-app-shop-web', 5));

    Notification::assertSentTimes(ApplicationOomKilledNotification::class, 2);

    $this->travel(25)->hours();
    alertsRead($server, alertsKill('coresmith-app-shop-web', 5));

    Notification::assertSentTimes(ApplicationOomKilledNotification::class, 3);
});

test('a kill that was already logged sends nothing again', function () {
    Notification::fake();
    $server = alertsServer();
    alertsMember($server->team);
    alertsApplication($server, 'shop');
    $line = alertsKill('coresmith-app-shop-web', 50);

    alertsRead($server, $line);
    alertsRead($server, $line);

    Notification::assertSentTimes(ApplicationOomKilledNotification::class, 1);
    expect(Activity::query()->where('description', 'app_oom_killed')->count())->toBe(1);
});

test('a memory kill alert that cannot be sent is reported, leaves no row and is retried the next minute', function () {
    Exceptions::fake();
    $server = alertsServer();
    $member = alertsMember($server->team);
    $shop = alertsApplication($server, 'shop');
    $line = alertsKill('coresmith-app-shop-web', 20);
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Queue is down'));

    alertsRead($server, $line);

    expect(Activity::query()->where('description', 'app_oom_killed')->exists())->toBeFalse();
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn(RuntimeException $e): bool => $e->getMessage() === 'Queue is down');

    Notification::fake();
    $this->travel(1)->minutes();
    alertsRead($server, $line);

    Notification::assertSentTo($member, ApplicationOomKilledNotification::class, fn(ApplicationOomKilledNotification $notification): bool => $notification->application->is($shop));
    expect(Activity::query()->where('description', 'app_oom_killed')->count())->toBe(1);
});

test('one app\'s failed kill alert does not drop another app\'s kill', function () {
    Exceptions::fake();
    $server = alertsServer();
    alertsMember($server->team);
    alertsApplication($server, 'shop');
    $blog = alertsApplication($server, 'blog');
    $sends = 0;
    Notification::shouldReceive('send')->twice()->andReturnUsing(function () use (&$sends): void {
        if (++$sends === 1) {
            throw new RuntimeException('Queue is down');
        }
    });

    alertsRead($server, alertsKill('coresmith-app-shop-web', 30), alertsKill('coresmith-app-blog-web', 20));

    expect(Activity::query()->where('description', 'app_oom_killed')->pluck('subject_id')->all())->toBe([$blog->id]);
    Exceptions::assertReportedCount(1);
});

test('a failed alert never stops the rest of the collection', function () {
    Exceptions::fake();
    $server = alertsServer();
    alertsMember($server->team);
    $shop = alertsApplication($server, 'shop');
    alertsRow($shop, 'app_oom_killed', ['process' => 'web', 'at' => '2026-09-14T11:59:00+00:00', 'limit_mb' => 256], now()->subHours(2));
    $server->forceFill(['connection_failures' => 2, 'last_connection_error' => 'The server took the connection but stopped answering. It may be overloaded or rebooting.'])->save();
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Queue is down'));

    alertsRun($server, (new FakeSSHTransport)
        ->respondTo('top -bn1', alertsProbe(disk: 96))
        ->respondTo('journalctl --since', alertsKill('coresmith-app-shop-web', 20)));

    expect(ServerMetric::query()->where('server_id', $server->id)->count())->toBe(1)
        ->and($server->fresh()->connection_failures)->toBe(0)
        ->and(Activity::query()->where('description', 'disk_pressure')->exists())->toBeFalse()
        ->and(Activity::query()->where('description', 'app_oom_killed')->count())->toBe(2);
    Exceptions::assertReportedCount(1);
});

test('monitors that fail are reported and never stop the rest of the collection', function () {
    Exceptions::fake();
    Notification::fake();
    $server = alertsServer();
    alertsMember($server->team);
    alertsApplication($server, 'shop');
    $server->forceFill(['connection_failures' => 2, 'last_connection_error' => 'The server took the connection but stopped answering. It may be overloaded or rebooting.'])->save();
    app()->bind(ReadingMonitor::class, fn() => throw new RuntimeException('Monitors are down'));

    alertsRun($server, (new FakeSSHTransport)
        ->respondTo('top -bn1', alertsProbe(disk: 96))
        ->respondTo('journalctl --since', alertsKill('coresmith-app-shop-web', 20)));

    expect(ServerMetric::query()->where('server_id', $server->id)->count())->toBe(1)
        ->and($server->fresh()->connection_failures)->toBe(0)
        ->and(Activity::query()->where('description', 'app_oom_killed')->count())->toBe(1);
    Exceptions::assertReported(fn(RuntimeException $e): bool => $e->getMessage() === 'Monitors are down');
});

test('a server whose team is gone still logs its memory alerts without emailing anyone', function () {
    Notification::fake();
    $server = alertsServer();
    alertsMember($server->team);
    alertsApplication($server, 'shop');
    alertsHighMemory($server);
    $server->team->delete();
    $server = $server->fresh();

    alertsCollect($server, memory: 98);
    alertsRead($server, alertsKill('coresmith-app-shop-web', 20));

    Notification::assertNothingSent();
    expect(Activity::query()->where('description', 'memory_pressure')->count())->toBe(1)
        ->and(Activity::query()->where('description', 'app_oom_killed')->count())->toBe(1);
});

test('the memory lines of the fleet and of the email are the same 95%', function () {
    expect(MonitorKind::Memory->defaultThreshold())->toBe(95.0)
        ->and(MonitorKind::Memory->defaultDuration())->toBe(4)
        ->and((float) FleetSnapshot::MEMORY_WARNING)->toBe(MonitorKind::Memory->defaultThreshold());
});

test('each alert says what happened and what to do', function (string $alert, string $subject, array $lines, string $action) {
    $team = Team::factory()->create();
    $server = Server::factory()->for($team)->create(['name' => 'web-1']);
    $application = Application::factory()->for($team)->for($server)->create(['name' => 'Shop', 'app_size' => 'medium']);

    $notification = match ($alert) {
        'provisioning stopped' => new ProvisioningFailedNotification($server, 2, 'Base system'),
        'killed for memory' => new ApplicationOomKilledNotification($application, 'web', 512, CarbonImmutable::parse('2026-09-14 09:59:10')),
        'memory' => new MonitorAlertNotification($server, MonitorKind::Memory, 98.4, new MonitorLimit(MonitorKind::Memory, 95, 4, true, 'default'), latest: 99.1),
        'processor' => new MonitorAlertNotification($server, MonitorKind::Cpu, 93.7, new MonitorLimit(MonitorKind::Cpu, 90, 10, true, 'team'), latest: 97.2),
        'processor fully busy' => new MonitorAlertNotification($server, MonitorKind::Cpu, 100.0, new MonitorLimit(MonitorKind::Cpu, 90, 10, true, 'default'), latest: 100.0),
        'load' => new MonitorAlertNotification($server, MonitorKind::Load, 1.625, new MonitorLimit(MonitorKind::Load, 1.5, 1, true, 'server'), latest: 1.8),
        'recovered' => new MonitorRecoveredNotification($server, MonitorKind::Memory, 12),
        'recovered after hours' => new MonitorRecoveredNotification($server, MonitorKind::Disk, 125),
        'disk' => new DiskPressureNotification($server, 96, critical: true),
    };

    $mail = $notification->toMail(new User);

    expect($mail->subject)->toBe($subject)
        ->and($mail->introLines)->toBe($lines)
        ->and($mail->actionText)->toBe($action)
        ->and($mail->actionUrl)->toBe('http://localhost/' . $server->team->slug . '/servers/web-1' . ($alert === 'killed for memory' ? '/applications/shop' : ''));
})->with([
    'provisioning stopped' => [
        'provisioning stopped',
        'Provisioning stopped on web-1',
        ["Phase 2 of 8, Base system, failed, so web-1 isn't ready yet.", 'Fix what the log shows, then retry from that phase on the server page.'],
        'Open web-1',
    ],
    'killed for memory' => [
        'killed for memory',
        'Shop ran out of memory',
        ['One process went over its memory limit, so it was started again.', 'If it keeps happening, the app needs more memory than the Medium size gives it.'],
        'Open Shop',
    ],
    'memory' => [
        'memory',
        "web-1's memory is at 99%",
        ['Memory has stayed at 98% or more for 4 minutes. An app that asks for more is stopped and started again.', "Check which process is using it on the server. You'll get one more email when it's back to normal."],
        'Open web-1',
    ],
    'processor' => [
        'processor',
        "web-1's processor is 97% busy",
        ['The processor has stayed 93% busy or more for 10 minutes, so apps on it may answer slowly.', "Check which process is using it on the server. You'll get one more email when it's back to normal."],
        'Open web-1',
    ],
    'processor fully busy' => [
        'processor fully busy',
        "web-1's processor is 100% busy",
        ['The processor has been 100% busy for 10 minutes, so apps on it may answer slowly.', "Check which process is using it on the server. You'll get one more email when it's back to normal."],
        'Open web-1',
    ],
    'load' => [
        'load',
        "web-1's load is at 1.80 per core",
        ['The load has stayed at 1.63 per core or more for a minute, so work is waiting its turn for the processor.', "Check which process is using it on the server. You'll get one more email when it's back to normal."],
        'Open web-1',
    ],
    'recovered' => [
        'recovered',
        "web-1's memory is back to normal",
        ['It was over its limit for 12 minutes.'],
        'Open web-1',
    ],
    'recovered after hours' => [
        'recovered after hours',
        "web-1's disk space is back to normal",
        ['It was over its limit for 2 hours 5 minutes.'],
        'Open web-1',
    ],
    'disk' => [
        'disk',
        "web-1's disk is 96% full, so deploys are paused",
        ["Coresmith won't deploy to a server once its disk is 95% full, so deploys to web-1 fail until you free some space.", 'Coresmith already prunes each app to its last 5 releases, plus the live one.'],
        'Open web-1',
    ],
]);

test('the emails about a server show its phases or the reading that raised the alert', function (string $alert, string $row) {
    $server = Server::factory()->create(['name' => 'web-1', 'provisioning_log' => "[11:00:00] phase 1 of 8, Operating system: started\n[11:00:04] phase 1 of 8, Operating system: done"]);
    $limit = new MonitorLimit(MonitorKind::Memory, 90, 4, true, 'team');

    $mail = (match ($alert) {
        'ready' => new ServerProvisionedNotification($server, 372),
        'stopped' => new ProvisioningFailedNotification($server, 2, 'Base system'),
        'memory' => new MonitorAlertNotification($server, MonitorKind::Memory, 91, $limit, latest: 93.2),
        'recovered' => new MonitorRecoveredNotification($server, MonitorKind::Memory, 12, latest: 61.0, limit: $limit),
        'disk' => new DiskPressureNotification($server, 88),
    })->toMail(new User);

    expect(isset($mail->viewData['steps'])
        ? implode(', ', array_map(fn(Step $step): string => "{$step->label} {$step->status}", array_slice($mail->viewData['steps'], 0, 3)))
        : implode(', ', $mail->viewData['bar']->text))->toBe($row);
})->with([
    'ready' => ['ready', 'Operating system Done in 4s, Base system Done, Runtimes Done'],
    'stopped' => ['stopped', 'Operating system Done in 4s, Base system Failed, Runtimes Not run'],
    'memory' => ['memory', '93% used, Alerts start at 90%'],
    'recovered' => ['recovered', '61% used, Alerts start at 90%'],
    'disk' => ['disk', '88% used, Alerts start at 80%, Deploys stop at 95%'],
]);

test('a disk email shows the limit the server has, not the default', function () {
    $server = Server::factory()->create(['name' => 'web-1']);
    Monitor::query()->create(['team_id' => $server->team_id, 'kind' => MonitorKind::Disk, 'threshold' => 70, 'duration' => 0, 'enabled' => true]);

    expect((new DiskPressureNotification($server, 88))->toMail(new User)->viewData['bar']->left)->toBe('Alerts start at 70%');
});

test('a recovery sent before the reading was kept says how long it lasted instead', function () {
    $mail = (new MonitorRecoveredNotification(Server::factory()->create(), MonitorKind::Cpu, 12))->toMail(new User);

    expect($mail->viewData)->not->toHaveKey('bar')
        ->and(array_column($mail->viewData['facts'], 'value', 'label'))->toBe(['Over its limit for' => '12 minutes']);
});

test('the memory email says which process was stopped, at what limit and when', function () {
    $application = Application::factory()->create(['name' => 'Shop']);

    $mail = (new ApplicationOomKilledNotification($application, 'web', 512, CarbonImmutable::parse('2026-09-14 09:59:10')))->toMail(new User);

    expect(array_column($mail->viewData['facts'], 'value', 'label'))->toBe(['Process' => 'web', 'Memory limit' => '512 MB', 'Stopped at' => 'Sep 14, 09:59 UTC'])
        ->and($mail->viewData['preview'])->toBe('The web process went over its 512 MB memory limit on Sep 14, 2026 at 09:59 UTC, so it was started again.');
});

test('the kill mail names the size the app page names', function (string $size, string $named) {
    $application = Application::factory()->create(['name' => 'Shop', 'app_size' => $size]);

    $mail = (new ApplicationOomKilledNotification($application, 'queue-worker', 256, CarbonImmutable::parse('2026-09-14 09:59:10')))->toMail(new User);

    expect($mail->introLines[1])->toBe("If it keeps happening, the app needs more memory than the {$named} size gives it.");
})->with([
    'small' => ['small', 'Small'],
    'medium' => ['medium', 'Medium'],
    'large' => ['large', 'Large'],
    'custom' => ['custom', 'Custom'],
    'a size that is not known' => ['legacy', 'Small'],
]);

test('the warning disk mail says there is still room before deploys stop', function () {
    $server = Server::factory()->create(['name' => 'web-1']);

    $mail = (new DiskPressureNotification($server, 86))->toMail(new User);

    expect($mail->subject)->toBe("web-1's disk is 86% full")
        ->and($mail->introLines)->toBe([
            "Deploys stop at 95%, so there's still room, but not much.",
            'Coresmith already prunes each app to its last 5 releases, plus the live one.',
        ]);
});

test('every new alert is a queued email', function (object $notification) {
    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->and($notification->via(new User))->toBe(['mail']);
})->with([
    'provisioned' => fn() => new ServerProvisionedNotification(new Server, 372),
    'provisioning stopped' => fn() => new ProvisioningFailedNotification(new Server, 2, 'Base system'),
    'memory' => fn() => new MonitorAlertNotification(new Server, MonitorKind::Memory, 98, new MonitorLimit(MonitorKind::Memory, 95, 4, true, 'default'), latest: 98),
    'recovered' => fn() => new MonitorRecoveredNotification(new Server, MonitorKind::Cpu, 12),
    'killed for memory' => fn() => new ApplicationOomKilledNotification(new Application, 'web', 512, CarbonImmutable::now()),
]);

test('provisioning is a preference of its own, on by default', function () {
    expect(Preferences::PROVISIONING)->toBe('provisioning')
        ->and(Preferences::DEFAULTS[Preferences::PROVISIONING])->toBeTrue()
        ->and(Preferences::LABELS[Preferences::PROVISIONING])->toBe('Provisioning')
        ->and(Preferences::DESCRIPTIONS[Preferences::PROVISIONING])->toBe("When a server is ready, provisioning stops partway, or its provider can't create, resize or destroy it")
        ->and(array_keys(Preferences::DEFAULTS))->toBe(['deploy_failed', 'disk_pressure', 'server_alerts', 'provisioning', 'toggle_changes', 'weekly_digest']);
});

test('the fleet shows sustained memory as a warning', function () {
    $team = Team::factory()->create();
    $server = Server::factory()->for($team)->create(['name' => 'web-1', 'status' => ServerStatus::Active]);
    ServerMetric::factory()->for($server)->create(['memory_percent' => 97, 'disk_percent' => 40, 'recorded_at' => now()->subMinute()]);

    $fleet = new FleetSnapshot($team);

    expect($fleet->state($server))->toBe(['key' => 'memory', 'label' => 'Memory 97%', 'tone' => 'warning'])
        ->and($fleet->card($server)['state'])->toBe(['key' => 'memory', 'label' => 'Memory 97%', 'tone' => 'warning'])
        ->and($fleet->attention())->toBe([
            ['severity' => 'warning', 'subject' => 'web-1', 'summary' => 'memory 97%', 'href' => route('servers.show', $server)],
        ]);
});

test('memory wins over the disk warning on the same server', function () {
    $team = Team::factory()->create();
    $server = Server::factory()->for($team)->create(['name' => 'web-1', 'status' => ServerStatus::Active]);
    ServerMetric::factory()->for($server)->create(['memory_percent' => 97, 'disk_percent' => 85, 'recorded_at' => now()->subMinute()]);

    $fleet = new FleetSnapshot($team);

    expect($fleet->state($server)['key'])->toBe('memory')
        ->and($fleet->attention())->toBe([
            ['severity' => 'warning', 'subject' => 'web-1', 'summary' => 'memory 97%', 'href' => route('servers.show', $server)],
        ]);
});

test('memory takes its place in the fleet precedence', function (array $attributes, float $memory, bool $deploying, int $minutesAgo, string $key, string $label) {
    $team = Team::factory()->create();
    $server = Server::factory()->for($team)->create(array_merge(['status' => ServerStatus::Active], $attributes));
    ServerMetric::factory()->for($server)->create(['memory_percent' => $memory, 'disk_percent' => 40, 'recorded_at' => now()->subMinutes($minutesAgo)]);

    if ($deploying) {
        Deployment::factory()->for(Application::factory()->for($team)->for($server))->create(['status' => DeploymentStatus::Running, 'started_at' => now()]);
    }

    expect((new FleetSnapshot($team))->state($server->fresh()))->toMatchArray(['key' => $key, 'label' => $label]);
})->with([
    'at the line' => [[], 95.0, false, 1, 'memory', 'Memory 95%'],
    'rounded in the label' => [[], 96.6, false, 1, 'memory', 'Memory 97%'],
    'just under the line' => [[], 94.9, false, 1, 'healthy', 'Healthy'],
    'a stale reading' => [[], 98.0, false, FleetSnapshot::FRESH_METRIC_MINUTES + 1, 'healthy', 'Healthy'],
    'deploying comes first' => [[], 98.0, true, 1, 'deploying', 'Deploying'],
    'unreachable comes first' => [['unreachable_since' => '2026-09-14 13:50:00'], 98.0, false, 1, 'unreachable', 'Unreachable'],
    'a changed host key comes first' => [['pending_host_key_fingerprint' => 'SHA256:new'], 98.0, false, 1, 'host_key', 'Host key changed'],
]);

test('the feed describes each alert, a recovery and a stopped provision', function (string $description, array $properties, string $sentence) {
    $server = alertsServer();

    activity()->performedOn($server)->withProperties($properties)->log($description);

    $row = (new ActivityFeed)->forServer($server)[0];

    expect(implode('', array_column($row['parts'], 'text')))->toBe($sentence)
        ->and($row['parts'][1])->toBe(['text' => 'web-1', 'mono' => true])
        ->and($row['href'])->toBe(route('servers.show', $server));
})->with([
    'sustained memory from before limits' => ['memory_pressure', ['percent' => 98], 'Memory warning, web-1 at 98% for three minutes'],
    'sustained memory' => ['memory_pressure', ['percent' => 98, 'minutes' => 4], 'Memory warning, web-1 at 98% for 4 minutes'],
    'a busy processor' => ['cpu_pressure', ['percent' => 93, 'minutes' => 10], 'Processor warning, web-1 at 93% for 10 minutes'],
    'a heavy load' => ['load_pressure', ['load' => 1.62, 'minutes' => 15], 'Load warning, web-1 at 1.62 per core for 15 minutes'],
    'a recovery' => ['monitor_recovered', ['kind' => 'memory', 'minutes' => 12], 'Memory back to normal on web-1 after 12 minutes'],
    'a recovery after hours' => ['monitor_recovered', ['kind' => 'disk', 'minutes' => 125], 'Disk space back to normal on web-1 after 2 hours 5 minutes'],
    'a one-minute processor recovery' => ['monitor_recovered', ['kind' => 'cpu', 'minutes' => 1], 'Processor back to normal on web-1 after a minute'],
    'critical disk' => ['disk_pressure', ['percent' => 96, 'level' => 'critical'], 'Disk at 96% on web-1, deploys are paused until space is freed'],
    'a disk warning with its level' => ['disk_pressure', ['percent' => 86, 'level' => 'warning'], 'Disk warning, web-1 at 86%, consider pruning old releases'],
    'a disk warning from before levels' => ['disk_pressure', ['percent' => 86], 'Disk warning, web-1 at 86%, consider pruning old releases'],
    'a stopped provision' => ['provisioning_failed', ['phase' => 2, 'name' => 'Base system'], 'Provisioning stopped on web-1 at phase 2, Base system'],
]);

test('the team feed carries the new rows too', function () {
    $server = alertsServer();

    activity()->performedOn($server)->withProperties(['percent' => 98])->log('memory_pressure');

    $rows = (new ActivityFeed)->forTeam($server->team);

    expect($rows)->toHaveCount(1)
        ->and(implode('', array_column($rows[0]['parts'], 'text')))->toBe('Memory warning, web-1 at 98% for three minutes');
});
