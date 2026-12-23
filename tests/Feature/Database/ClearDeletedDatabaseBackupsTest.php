<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Jobs\ClearDeletedDatabaseBackups;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

function clearDeletedServer(array $attributes = []): Server
{
    return Server::factory()->for(Team::factory()->create())->create(['name' => 'forge-01', 'status' => ServerStatus::Active, 'host_key_fingerprint' => null, ...$attributes]);
}

function clearDeletedDatabase(Server $server, string $name, array $attributes = []): ManagedDatabase
{
    return ManagedDatabase::factory()->for($server->team)->for($server)->create([
        'type' => DatabaseType::Postgresql,
        'name' => $name,
        'db_user' => $name,
        'port' => 5432,
        'status' => ManagedDatabase::READY,
        'dropped_at' => now()->subDays(8),
        'backups_kept_until' => now()->subDay(),
        'deleted_at' => now()->subDays(8),
        ...$attributes,
    ]);
}

function clearDeletedRun(Server $server): FakeSSHTransport
{
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app()->call([new ClearDeletedDatabaseBackups($server), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }

    return $transport;
}

function clearDeletedKept(ManagedDatabase $database): ?string
{
    return ManagedDatabase::withTrashed()->findOrFail($database->id)->backups_kept_until?->toDateTimeString();
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-22 03:50:00'));
});

test("the sweep deletes a deleted database's server backups after its week", function () {
    $server = clearDeletedServer();
    $orders = clearDeletedDatabase($server, 'orders');

    $transport = clearDeletedRun($server);

    expect($transport->commands())->toContain("rm -rf '/var/coresmith/backups/orders'")
        ->and(clearDeletedKept($orders))->toBeNull()
        ->and(Activity::query()->where('description', 'deleted_databases_cleared')->sole()->properties['databases'])->toBe(1);
});

test('it leaves rows inside their week, old rows, and rows a copy is filling from', function () {
    $server = clearDeletedServer();
    $recent = clearDeletedDatabase($server, 'recent', ['backups_kept_until' => now()->addDay()]);
    clearDeletedDatabase($server, 'ancient', ['dropped_at' => null, 'backups_kept_until' => null]);
    $filling = clearDeletedDatabase($server, 'filling');
    ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'filling_copy', 'db_user' => 'filling_copy', 'port' => 5432, 'status' => ManagedDatabase::CREATING, 'restore' => ['state' => 'running', 'of' => $filling->id, 'copy_of' => 'filling', 'stamp' => '20261221023000']]);

    $transport = clearDeletedRun($server);

    expect(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'rm -rf')))->toBe([])
        ->and(clearDeletedKept($recent))->toBe('2026-12-23 03:50:00')
        ->and(clearDeletedKept($filling))->toBe('2026-12-21 03:50:00')
        ->and(Activity::query()->where('description', 'deleted_databases_cleared')->count())->toBe(0);
});

test("it stops tracking a name Coresmith doesn't give, or one another database holds, without deleting anything", function () {
    $server = clearDeletedServer();
    $odd = clearDeletedDatabase($server, 'Orders-Old');
    $shared = clearDeletedDatabase($server, 'shop');
    ManagedDatabase::factory()->for($server->team)->for($server)->create(['type' => DatabaseType::Postgresql, 'name' => 'shop', 'db_user' => 'shop_two', 'port' => 5432, 'status' => ManagedDatabase::READY]);

    $transport = clearDeletedRun($server);

    expect(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'rm -rf')))->toBe([])
        ->and(clearDeletedKept($odd))->toBeNull()
        ->and(clearDeletedKept($shared))->toBeNull();
});

test('the sweep is scheduled at 03:50 for reachable servers with something due', function () {
    Queue::fake();
    $due = clearDeletedServer();
    clearDeletedDatabase($due, 'orders');
    clearDeletedDatabase(clearDeletedServer(['name' => 'forge-02', 'unreachable_since' => now()]), 'orders_two');
    clearDeletedDatabase(clearDeletedServer(['name' => 'forge-03', 'pending_host_key_fingerprint' => 'SHA256:changed']), 'orders_three');
    clearDeletedDatabase(clearDeletedServer(['name' => 'forge-04']), 'recent', ['backups_kept_until' => now()->addDay()]);

    $event = collect(app(Schedule::class)->events())->first(fn($event): bool => $event->description === 'coresmith:clear-deleted-databases');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('50 3 * * *');

    $event->run(app());

    Queue::assertPushed(ClearDeletedDatabaseBackups::class, 1);
    Queue::assertPushed(ClearDeletedDatabaseBackups::class, fn(ClearDeletedDatabaseBackups $job): bool => $job->server->is($due) && $job->queue === 'default');
});
