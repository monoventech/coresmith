<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Models\DatabaseReplica;
use App\Models\Server;
use App\Models\ServerLink;
use App\Models\Team;
use App\Models\User;
use App\Services\SSH\SSHConnectionManager;
use Tests\Support\FakeSSHTransport;

/**
 * @return array{0: Server, 1: Server}
 */
function replicaServers(array $other = []): array
{
    $team = Team::factory()->create();
    $make = fn(string $name, string $address, array $more = []): Server => Server::factory()->for($team)->active()->create(['name' => $name, 'host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'os_version' => '24.04', 'public_addresses' => ['ipv4' => $address, 'ipv6' => []], 'link_address' => null, ...$more]);

    return [$make('db-01', '203.0.113.1'), $make('db-02', '203.0.113.2', $other)];
}

function replicaOwner(Server $server, TeamRole $role = TeamRole::Owner): User
{
    $user = User::factory()->create();
    $server->team->members()->attach($user, ['role' => $role->value]);
    $user->forceFill(['current_team_id' => $server->team_id])->save();

    return $user->fresh();
}

function replicaOf(Server $server, Server $other, array $attributes = []): DatabaseReplica
{
    foreach ([[$server, '10.206.0.1'], [$other, '10.206.0.2']] as [$each, $address]) {
        $each->forceFill(['link_address' => $address, 'link_key' => base64_encode(str_pad($each->name, 32, '='))])->save();
    }

    foreach ([[$server, $other], [$other, $server]] as [$databases, $apps]) {
        ServerLink::query()->updateOrCreate(['database_server_id' => $databases->id, 'app_server_id' => $apps->id], ['state' => ServerLink::LINKED, 'linked_at' => now()]);
    }

    return DatabaseReplica::factory()->create(['server_id' => $server->id, 'replica_server_id' => $other->id, ...$attributes]);
}

/**
 * @param  array<string, FakeSSHTransport>  $transports
 */
function replicaReach(array $transports): void
{
    $key = fn(string $name): string => base64_encode(str_pad($name, 32, '='));

    foreach ($transports as $name => $transport) {
        $transport->respondTo('wg pubkey', $key($name) . "\n")->respondTo('latest-handshakes', implode('', array_map(fn(string $other): string => "{$key($other)}\t" . now()->getTimestamp() . "\n", array_keys($transports))));
    }

    SSHConnectionManager::createTransportUsing(fn(Server $server): FakeSSHTransport => $transports[$server->name] ?? new FakeSSHTransport);
}

function replicaSaid(FakeSSHTransport $transport, string $needle): bool
{
    return str_contains(implode("\n", $transport->commands()), $needle);
}
