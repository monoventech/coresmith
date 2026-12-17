<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\TeamRole;
use App\Jobs\KeepPool;
use App\Models\DatabasePool;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Notifications\PoolTroubleNotification;
use App\Services\Database\Pool\PoolWatch;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

beforeEach(function () {
    Notification::fake();
    Queue::fake();
});

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function watchedPool(array $attributes = []): DatabasePool
{
    $server = Server::factory()->for(Team::factory())->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null]);
    $database = ManagedDatabase::factory()->for($server)->for($server->team)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'status' => ManagedDatabase::READY]);

    return DatabasePool::factory()->for($database, 'database')->create($attributes);
}

function watchedPoolOwner(DatabasePool $pool): User
{
    $owner = User::factory()->create();
    $pool->database->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    return $owner;
}

function watchedPoolCheck(DatabasePool $pool, string $says): FakeSSHTransport
{
    $transport = (new FakeSSHTransport)->respondTo('pg_isready', $says);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    app(PoolWatch::class)->check(app(SSHConnectionManager::class)->for($pool->database->server));
    app(SSHConnectionManager::class)->disconnect($pool->database->server);

    return $transport;
}

const POOL_UP = "coresmith-pool: up\n";

const POOL_STOPPED = "coresmith-pool: stopped\n";

test('a pool that stops is started again at once, and people hear about it only when that did not help', function () {
    $pool = watchedPool();
    $owner = watchedPoolOwner($pool);

    watchedPoolCheck($pool, POOL_STOPPED);
    expect($pool->fresh()->down_since)->not->toBeNull()->and($pool->fresh()->told)->toBeFalse();
    Queue::assertPushed(KeepPool::class, fn(KeepPool $job): bool => $job->server->is($pool->database->server) && $job->starting === null);
    Notification::assertNothingSent();

    $pool->fresh()->update(['error' => 'Something else already uses port 6432.']);
    watchedPoolCheck($pool, POOL_STOPPED);
    watchedPoolCheck($pool, POOL_STOPPED);
    Queue::assertPushed(KeepPool::class, 1);
    Notification::assertSentToTimes($owner, PoolTroubleNotification::class, 1);
    Notification::assertSentTo($owner, PoolTroubleNotification::class, fn(PoolTroubleNotification $mail): bool => !$mail->working && $mail->problem === 'Something else already uses port 6432.' && $mail->since !== null);

    $this->travel(6)->minutes();
    watchedPoolCheck($pool, POOL_STOPPED);
    Queue::assertPushed(KeepPool::class, 2);

    watchedPoolCheck($pool, POOL_UP);
    expect($pool->fresh()->only(['down_since', 'told', 'error']))->toBe(['down_since' => null, 'told' => false, 'error' => null])
        ->and(Activity::query()->whereIn('description', ['pool_not_running', 'pool_running_again'])->orderBy('id')->pluck('description')->all())->toBe(['pool_not_running', 'pool_running_again']);
    Notification::assertSentToTimes($owner, PoolTroubleNotification::class, 2);
});

test('a pool that is back by the next check is nothing to write home about', function () {
    $pool = watchedPool();
    watchedPoolOwner($pool);

    watchedPoolCheck($pool, POOL_STOPPED);
    watchedPoolCheck($pool, POOL_UP);

    expect($pool->fresh()->down_since)->toBeNull()->and(Activity::query()->where('description', 'pool_running_again')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('a running pool is looked after once a day', function () {
    $pool = watchedPool();

    watchedPoolCheck($pool, POOL_UP);
    watchedPoolCheck($pool, POOL_UP);
    Queue::assertPushed(KeepPool::class, 1);

    $this->travel(25)->hours();
    watchedPoolCheck($pool, POOL_UP);
    Queue::assertPushed(KeepPool::class, 2);
});

test('it looks only where a pool runs, and not while one is being changed', function (array $attributes) {
    $pool = watchedPool($attributes);

    expect(watchedPoolCheck($pool, POOL_STOPPED)->commands())->toBe([])
        ->and($pool->fresh()->down_since)->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'starting' => [['state' => 'starting', 'changing' => true]],
    'changing' => [['state' => 'on', 'changing' => true]],
    'failed' => [['state' => 'failed']],
]);

test('a server that says nothing about its pool changes nothing', function () {
    $pool = watchedPool();

    watchedPoolCheck($pool, "sudo: a password is required\n");

    expect($pool->fresh()->down_since)->toBeNull();
    Queue::assertNothingPushed();
});

test('a repair that fails says why on the pools that stopped', function () {
    $pool = watchedPool(['down_since' => now()]);
    $transport = (new FakeSSHTransport)->respondTo('password_of(wanted text)', "coresmith-pool: port\n", 3);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    app()->call([new KeepPool($pool->database->server), 'handle']);

    expect($pool->fresh()->only(['state', 'error']))->toBe(['state' => 'on', 'error' => 'Something else on forge-01 already uses port 6432. Stop it, or move it to another port, then try again.'])
        ->and(collect($transport->commands())->first(fn(string $command): bool => str_contains($command, 'password_of')))->toContain("'6432' '1' ");
});

test('the email names the databases someone may see, and says when it stopped', function () {
    $pool = watchedPool();
    $owner = watchedPoolOwner($pool);
    $server = $pool->database->server;

    $down = (string) (new PoolTroubleNotification($server, false, now(), 'Something else already uses port 6432.'))->toMail($owner)->render();
    $unknown = (string) (new PoolTroubleNotification($server, false, now()))->toMail($owner)->render();
    $up = (new PoolTroubleNotification($server, true, now()))->toMail($owner);

    expect($down)->toContain('Something else already uses port 6432.')->toContain('shop')->not->toContain('keeps trying')
        ->and($unknown)->toContain('Coresmith keeps trying to start it.')
        ->and($up->subject)->toBe('Connection pooling on forge-01 is running again');
});
