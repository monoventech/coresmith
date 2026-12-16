<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Jobs\ManageFirewallRule;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Server\FirewallConfigurator;
use App\Services\Server\SecurityHardening;
use App\Services\Server\SshPort;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

function sshPortServer(array $attributes = []): Server
{
    return Server::factory()->active()->create(['ssh_port' => 2222, 'ssh_user' => 'root', 'os_name' => 'ubuntu', 'host_key_fingerprint' => null, 'meta' => ['cpu_cores' => 2], ...$attributes]);
}

function sshPortTransport(string $connection): FakeSSHTransport
{
    return (new FakeSSHTransport)
        ->respondTo('SSH_CONNECTION', $connection)
        ->respondTo('sshd -T', "permitrootlogin without-password\npasswordauthentication no\nkbdinteractiveauthentication no\n");
}

test('behind a router that forwards another port, the server keeps listening where it does and its firewall lets that port in', function () {
    $server = sshPortServer();
    $transport = sshPortTransport('198.51.100.9 50122 192.168.1.20 22');
    $connection = (new SSHConnection($server, $transport))->connect();

    app(FirewallConfigurator::class)->configure($connection);
    app(SecurityHardening::class)->harden($connection);

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain('ufw allow 22/tcp')
        ->not->toContain('ufw allow 2222/tcp')
        ->and($transport->uploads()[SecurityHardening::SSHD_CONFIG])->toStartWith("Port 22\n")
        ->and($transport->uploads()[SecurityHardening::FAIL2BAN_JAIL])->toContain("port = 22\n")
        ->and($server->fresh()->meta)->toMatchArray([SshPort::META => 22, 'cpu_cores' => 2, 'ssh_hardening' => 'verified'])
        ->and((new FirewallConfigurator)->openedPorts($server->fresh()))->toBe([22, 80, 443]);
});

test('a server reached on the port it listens on is set up as before, and forgets a port it no longer needs', function () {
    $server = sshPortServer(['meta' => [SshPort::META => 22]]);
    $transport = sshPortTransport('198.51.100.9 50122 2001:db8::20 2222');

    app(FirewallConfigurator::class)->configure((new SSHConnection($server, $transport))->connect());

    expect(implode("\n", $transport->commands()))->toContain('ufw allow 2222/tcp')
        ->and($server->fresh()->meta)->not->toHaveKey(SshPort::META);
});

test('when the connection cannot say, SSH keeps the port it is set to listen on', function (string $settings, int $port) {
    $transport = (new FakeSSHTransport)->respondTo('SSH_CONNECTION', 'UNKNOWN 65535 UNKNOWN 65535')->respondTo('sshd -T', $settings);
    $server = sshPortServer();

    expect(SshPort::read((new SSHConnection($server, $transport))->connect()))->toBe($port)
        ->and(SshPort::of($server->fresh()))->toBe($port);
})->with([
    'another port than the one dialled' => ["port 22\naddressfamily any\n", 22],
    'the one dialled' => ["port 2222\n", 2222],
    'both' => ["port 22\nport 2222\n", 2222],
    'nothing readable' => ["sshd: no hostkeys available -- exiting.\n", 2222],
]);

test('an answer that is no port falls back to the one Coresmith connects to', function (string $answer) {
    $server = sshPortServer();

    expect(SshPort::read((new SSHConnection($server, sshPortTransport($answer)))->connect()))->toBe(2222)
        ->and($server->fresh()->meta)->not->toHaveKey(SshPort::META);
})->with([
    'nothing' => [''],
    'words' => ['bash: oops'],
    'a virtual socket, which has no address' => ['UNKNOWN 65535 UNKNOWN 65535'],
    'a port too high' => ['198.51.100.9 50122 192.168.1.20 70000'],
    'no port' => ['198.51.100.9 50122 192.168.1.20'],
]);

test('neither the port Coresmith connects to nor the one the server listens on can be denied', function (int $port, bool $refused) {
    Queue::fake();
    $team = Team::factory()->create();
    $owner = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $server = sshPortServer(['team_id' => $team->id, 'meta' => [SshPort::META => 22]]);

    $this->actingAs($owner->fresh())->post(route('servers.firewall.store', $server), ['action' => 'deny', 'port' => $port])
        ->assertSessionHas($refused ? 'error' : 'success');

    $refused ? Queue::assertNothingPushed() : Queue::assertPushed(ManageFirewallRule::class);
})->with([[22, true], [2222, true], [8080, false]]);
