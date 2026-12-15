<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\ServiceStatus;
use App\Enums\TeamRole;
use App\Jobs\CollectServerMetrics;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Notifications\ServiceKeepsStoppingNotification;
use App\Notifications\ServiceOutOfMemoryNotification;
use App\Notifications\ServiceRunningAgainNotification;
use App\Services\Panel\FleetSnapshot;
use App\Services\Panel\ServicePresenter;
use App\Services\Services\ServiceTrouble;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function serviceStatesService(array $attributes = []): Service
{
    $server = Server::factory()->create(['name' => 'web-1', 'status' => ServerStatus::Active, 'host_key_fingerprint' => null]);
    $owner = User::factory()->create();
    $server->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    return Service::factory()->for($server)->create(['team_id' => $server->team_id, 'name' => 'Price bot', 'slug' => 'price-bot', 'system_user' => 'coresmith-svc-price-bot', ...$attributes]);
}

function serviceStatesBlock(int $restarts, string $active = 'active'): string
{
    return "Id=coresmith-svc-price-bot.service\nLoadState=loaded\nActiveState={$active}\nSubState=running\nNRestarts={$restarts}\nMemoryCurrent=52428800\nActiveEnterTimestamp=@1795212000";
}

function serviceStatesRead(Service $service, string $state): FakeSSHTransport
{
    $transport = (new FakeSSHTransport)
        ->respondTo('coresmith-svc-price-bot.service', $state)
        ->respondTo('/proc/loadavg', "cpu=10\nmemory=20.0\ndisk=30\nload=0.1,0.1,0.1\nnet=1,1\nuptime=100\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app()->call([new CollectServerMetrics($service->server->fresh()), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
        app(SSHConnectionManager::class)->disconnectAll();
    }

    return $transport;
}

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00:00'));
});

test('the minute reading keeps a service\'s state, memory and start', function () {
    $service = serviceStatesService();

    serviceStatesRead($service, serviceStatesBlock(0));

    expect($service->fresh())->active_state->toBe('active')
        ->memory_bytes->toBe(52428800)
        ->and($service->fresh()->started_at?->getTimestamp())->toBe(1795212000)
        ->and(ServicePresenter::state($service->fresh()))->toBe(['key' => 'up', 'label' => 'Running', 'tone' => 'success']);
});

test('a service that keeps stopping sends one email, and one more when it stays up', function () {
    $service = serviceStatesService();

    serviceStatesRead($service, serviceStatesBlock(0));
    $this->travel(1)->minutes();
    serviceStatesRead($service, serviceStatesBlock(4));
    Notification::assertNothingSent();

    $this->travel(1)->minutes();
    serviceStatesRead($service, serviceStatesBlock(9));
    $this->travel(1)->minutes();
    serviceStatesRead($service, serviceStatesBlock(15));

    Notification::assertSentTimes(ServiceKeepsStoppingNotification::class, 1);
    Notification::assertSentTo($service->team->members, ServiceKeepsStoppingNotification::class, fn(ServiceKeepsStoppingNotification $mail): bool => $mail->restarts === 9 && !$mail->down);
    expect($service->fresh()->trouble_since)->not->toBeNull()
        ->and(ServicePresenter::state($service->fresh())['label'])->toBe('Keeps stopping')
        ->and(collect((new FleetSnapshot($service->team))->attention())->pluck('summary')->all())->toBe(['keeps stopping']);

    $this->travel(5)->minutes();
    serviceStatesRead($service, serviceStatesBlock(15));
    Notification::assertSentTimes(ServiceRunningAgainNotification::class, 0);

    $this->travel(6)->minutes();
    serviceStatesRead($service, serviceStatesBlock(15));

    Notification::assertSentTo($service->team->members, ServiceRunningAgainNotification::class, fn(ServiceRunningAgainNotification $mail): bool => $mail->since->toDateTimeString() === '2026-12-16 10:02:00' && $mail->started->getTimestamp() === 1795212000);
    Notification::assertSentTimes(ServiceRunningAgainNotification::class, 1);
    expect($service->fresh()->trouble_since)->toBeNull()
        ->and((new FleetSnapshot($service->team->fresh()))->attention())->toBe([]);
});

test('one found stopped twice in a row while it should run is called not running', function () {
    $service = serviceStatesService();

    serviceStatesRead($service, serviceStatesBlock(0, 'failed'));
    Notification::assertNothingSent();

    $this->travel(1)->minutes();
    serviceStatesRead($service, serviceStatesBlock(0, 'failed'));

    Notification::assertSentTo($service->team->members, ServiceKeepsStoppingNotification::class, fn(ServiceKeepsStoppingNotification $mail): bool => $mail->down);
    Notification::assertSentTimes(ServiceKeepsStoppingNotification::class, 1);
    expect(ServicePresenter::state($service->fresh()))->toBe(['key' => 'down', 'label' => 'Not running', 'tone' => 'destructive'])
        ->and(collect((new FleetSnapshot($service->team))->attention())->pluck('summary')->all())->toBe(['not running'])
        ->and(Activity::query()->where('description', 'service_not_running')->count())->toBe(1);
});

test('starting it again by hand keeps the promised email, and sends no second alarm', function () {
    $service = serviceStatesService();

    serviceStatesRead($service, serviceStatesBlock(0, 'failed'));
    $this->travel(1)->minutes();
    serviceStatesRead($service, serviceStatesBlock(0, 'failed'));
    Notification::assertSentTimes(ServiceKeepsStoppingNotification::class, 1);

    $service->fresh()->forgetTrouble()->forceFill(['active_state' => null])->save();
    $this->travel(1)->minutes();
    $started = now()->getTimestamp();
    $up = fn(): string => str_replace('@1795212000', "@{$started}", serviceStatesBlock(0));

    serviceStatesRead($service, $up());
    expect(ServicePresenter::state($service->fresh())['label'])->toBe('Running');
    Notification::assertSentTimes(ServiceRunningAgainNotification::class, 0);

    serviceStatesRead($service, serviceStatesBlock(5));
    $this->travel(1)->minutes();
    Notification::assertSentTimes(ServiceKeepsStoppingNotification::class, 1);
    expect(ServicePresenter::state($service->fresh())['label'])->toBe('Keeps stopping');

    $this->travel(11)->minutes();
    $started = now()->subMinutes(11)->getTimestamp();
    serviceStatesRead($service, str_replace('NRestarts=0', 'NRestarts=5', $up()));

    Notification::assertSentTo($service->team->members, ServiceRunningAgainNotification::class, fn(ServiceRunningAgainNotification $mail): bool => $mail->since->toDateTimeString() === '2026-12-16 10:01:00');
    Notification::assertSentTimes(ServiceRunningAgainNotification::class, 1);
    expect($service->fresh())->alerted_at->toBeNull()->trouble_since->toBeNull();
});

test('one whose unit is gone from the server is not running, and one waiting for the network is not down', function () {
    $service = serviceStatesService();
    $gone = str_replace('LoadState=loaded', 'LoadState=not-found', serviceStatesBlock(0, 'inactive'));
    $waiting = serviceStatesBlock(0, 'inactive') . "\nJob=412";

    serviceStatesRead($service, $waiting);
    $this->travel(1)->minutes();
    serviceStatesRead($service, $waiting);
    Notification::assertNothingSent();

    serviceStatesRead($service, $gone);
    $this->travel(1)->minutes();
    serviceStatesRead($service, $gone);

    expect(ServicePresenter::state($service->fresh())['label'])->toBe('Not running');
    Notification::assertSentTimes(ServiceKeepsStoppingNotification::class, 1);
});

test('a service someone stopped is never trouble', function () {
    $service = serviceStatesService(['wanted' => false, 'trouble_since' => now()]);

    serviceStatesRead($service, serviceStatesBlock(0, 'inactive'));
    $this->travel(1)->minutes();
    serviceStatesRead($service, serviceStatesBlock(0, 'inactive'));

    Notification::assertNothingSent();
    expect($service->fresh()->trouble_since)->toBeNull();
});

test('only services that are set up are read', function () {
    $service = serviceStatesService(['status' => ServiceStatus::Installing]);

    $transport = serviceStatesRead($service, serviceStatesBlock(0));

    expect(implode("\n", $transport->commands()))->not->toContain('coresmith-svc-price-bot.service');
});

test('running out of memory is recorded each time and emailed once a day', function () {
    $service = serviceStatesService(['memory_mb' => 2048]);
    $trouble = app(ServiceTrouble::class);
    $kill = fn(CarbonImmutable $at): array => ['unit' => 'coresmith-svc-price-bot', 'at' => $at, 'message' => 'A process of this unit has been killed by the OOM killer.'];
    $first = CarbonImmutable::now();

    $trouble->outOfMemory($service->server, [$kill($first)]);
    $trouble->outOfMemory($service->server, [$kill($first), $kill($first->addMinute())]);

    Notification::assertSentTimes(ServiceOutOfMemoryNotification::class, 1);
    expect(Activity::query()->where('description', 'service_oom_killed')->count())->toBe(2);
});
