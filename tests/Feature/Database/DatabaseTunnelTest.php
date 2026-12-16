<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\Team;
use App\Models\User;
use App\Services\Database\DatabaseTunnel;
use App\Services\Server\SecurityHardening;

function tunnelDatabase(array $server = [], array $database = []): ManagedDatabase
{
    $team = Team::factory()->create();
    $host = Server::factory()->for($team)->active()->create(['name' => 'forge-01', 'ip_address' => '203.0.113.40', 'ssh_port' => 2222, 'ssh_user' => 'deploy', 'meta' => ['ssh_hardening' => 'verified', 'ssh_forwarding' => SecurityHardening::FORWARDING], ...$server]);

    return ManagedDatabase::factory()->for($team)->for($host)->create(['name' => 'shop', 'type' => 'postgresql', 'port' => 5432, 'status' => ManagedDatabase::READY, ...$database]);
}

function tunnelPerson(ManagedDatabase $database, TeamRole $role = TeamRole::Owner, bool $key = true): User
{
    $user = User::factory()->create();
    $database->team->members()->attach($user, ['role' => $role->value]);

    if ($key) {
        SshKey::factory()->for($user)->create();
    }

    return $user->fresh();
}

function tunnelShown(ManagedDatabase $database, User $user): ?array
{
    return test()->actingAs($user)->get(route('servers.databases.show', [$database->server, $database]))->assertOk()->viewData('page')['props']['tunnel'];
}

test('whoever can see the password gets what an SSH tunnel needs', function () {
    $database = tunnelDatabase();

    expect(tunnelShown($database, tunnelPerson($database)))->toBe(['user' => 'deploy', 'host' => '203.0.113.40', 'port' => 2222, 'local_port' => 15432, 'own_machine' => false, 'signs_in' => true, 'allowed' => true])
        ->and(tunnelShown($database, tunnelPerson($database, key: false))['signs_in'])->toBeFalse()
        ->and(tunnelShown($database, tunnelPerson($database, TeamRole::Member)))->toBeNull();
});

test("Coresmith's own machine leaves the sign-in to its owner", function () {
    $database = tunnelDatabase(['name' => 'beelink', 'runs_coresmith' => true, 'ip_address' => '127.0.0.1', 'meta' => []]);

    expect(tunnelShown($database, tunnelPerson($database, key: false)))->toBe(['user' => 'you', 'host' => 'beelink', 'port' => 22, 'local_port' => 15432, 'own_machine' => true, 'signs_in' => true, 'allowed' => true]);
});

test('a server that still refuses tunnels says so, and a database that is not ready offers none', function () {
    $waiting = tunnelDatabase(['meta' => ['ssh_hardening' => 'verified']]);
    $creating = tunnelDatabase(database: ['status' => ManagedDatabase::CREATING]);

    expect(tunnelShown($waiting, tunnelPerson($waiting))['allowed'])->toBeFalse()
        ->and(tunnelShown($creating, tunnelPerson($creating)))->toBeNull();
});

test('the port on your own computer never lands on a local database', function () {
    expect(DatabaseTunnel::localPort(5432))->toBe(15432)
        ->and(DatabaseTunnel::localPort(3306))->toBe(13306)
        ->and(DatabaseTunnel::localPort(60000))->toBe(50000);
});
