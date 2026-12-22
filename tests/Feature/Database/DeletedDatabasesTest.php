<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\CoresmithDatabase;
use App\Services\Database\DeletedDatabases;
use App\Services\SSH\SSHConnectionManager;
use Carbon\CarbonImmutable;
use Tests\Support\FakeSSHTransport;

function deletedDbSetup(DatabaseType $type = DatabaseType::Postgresql, TeamRole $role = TeamRole::Owner, array $attributes = [], array $server = []): array
{
    $team = Team::factory()->create();
    $host = Server::factory()->for($team)->active()->create(['name' => 'forge-01', 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', ...$server]);
    $database = ManagedDatabase::factory()->for($team)->for($host)->create([
        'type' => $type,
        'name' => 'shop',
        'db_user' => 'shop',
        'port' => match ($type) {
            DatabaseType::Redis => 6380,
            DatabaseType::Postgresql => 5432,
            default => 3306,
        },
        'status' => ManagedDatabase::READY,
        ...$attributes,
    ]);
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return [$host, $database, $user->fresh()];
}

function deletedDbThrough(FakeSSHTransport $transport, callable $work): mixed
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        return $work();
    } finally {
        SSHConnectionManager::createTransportUsing(null);
    }
}

function deletedDbRow(ManagedDatabase $database): ManagedDatabase
{
    return ManagedDatabase::withTrashed()->findOrFail($database->id);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-22 14:02:37'));
});

test('deleting a database keeps its backups for a week', function (DatabaseType $type) {
    [$server, $database, $owner] = deletedDbSetup($type);
    $transport = (new FakeSSHTransport)->onCommand('DROP DATABASE', fn() => $this->travel(5)->seconds());

    deletedDbThrough($transport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'shop'])->assertSessionHas('success'));
    $deleted = deletedDbRow($database);

    expect($deleted->trashed())->toBeTrue()
        ->and($deleted->dropped_at?->toDateTimeString())->toBe('2026-12-22 14:02:37')
        ->and($deleted->deleted_at?->toDateTimeString())->toBe('2026-12-22 14:02:42')
        ->and($deleted->backups_kept_until?->toDateTimeString())->toBe('2026-12-29 14:02:42')
        ->and(app(DeletedDatabases::class)->open($deleted))->toBeTrue();
})->with(['PostgreSQL' => [DatabaseType::Postgresql], 'MySQL' => [DatabaseType::Mysql]]);

test('a drop the server refuses keeps nothing, because the database is still there', function () {
    [$server, $database, $owner] = deletedDbSetup();
    $transport = (new FakeSSHTransport)->respondTo('DROP DATABASE', 'ERROR: database "shop" is being accessed by other users', 1);

    deletedDbThrough($transport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'shop'])->assertSessionHas('error'));
    $kept = deletedDbRow($database);

    expect($kept->trashed())->toBeFalse()
        ->and($kept->dropped_at)->toBeNull()
        ->and($kept->backups_kept_until)->toBeNull();
});

test('a Redis database has no backups to keep', function () {
    [$server, $database, $owner] = deletedDbSetup(DatabaseType::Redis);

    deletedDbThrough(new FakeSSHTransport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'shop'])->assertSessionHas('success'));
    $deleted = deletedDbRow($database);

    expect($deleted->trashed())->toBeTrue()
        ->and($deleted->dropped_at)->toBeNull()
        ->and($deleted->backups_kept_until)->toBeNull()
        ->and(app(DeletedDatabases::class)->open($deleted))->toBeFalse();
});

test("Coresmith's own database stays on its server, so nothing is kept for it", function () {
    app()->instance(CoresmithDatabase::class, new CoresmithDatabase(['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'coresmith', 'username' => 'coresmith']));
    [$server, $database, $owner] = deletedDbSetup(attributes: ['name' => 'coresmith', 'db_user' => 'coresmith'], server: ['status' => ServerStatus::Active, 'runs_coresmith' => true, 'ip_address' => '127.0.0.1']);
    $transport = new FakeSSHTransport;

    deletedDbThrough($transport, fn() => $this->actingAs($owner)->delete(route('servers.databases.destroy', [$server, $database]), ['confirm' => 'coresmith'])->assertSessionHas('success'));
    $deleted = deletedDbRow($database);

    expect($deleted->trashed())->toBeTrue()
        ->and(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'DROP')))->toBe([])
        ->and($deleted->dropped_at)->toBeNull()
        ->and($deleted->backups_kept_until)->toBeNull();
});

test("databases deleted before this, or past their week, aren't open", function () {
    [, $old] = deletedDbSetup();
    $old->delete();
    [, $past] = deletedDbSetup(attributes: ['name' => 'shop_past', 'db_user' => 'shop_past', 'dropped_at' => now()->subDays(8), 'backups_kept_until' => now()->subDay()]);
    $past->delete();
    [, $live] = deletedDbSetup(attributes: ['name' => 'shop_live', 'db_user' => 'shop_live', 'backups_kept_until' => now()->addDay()]);
    $deleted = app(DeletedDatabases::class);

    expect($deleted->open(deletedDbRow($old)))->toBeFalse()
        ->and($deleted->open(deletedDbRow($past)))->toBeFalse()
        ->and($deleted->open($live))->toBeFalse();
});
