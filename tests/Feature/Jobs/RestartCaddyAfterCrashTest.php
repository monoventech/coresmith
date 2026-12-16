<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Jobs\RestartCaddyAfterCrash;
use App\Models\Server;
use App\Services\Caddy\CaddyInstaller;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

const RESTART_CADDY_UNIT = "[Unit]\nStartLimitIntervalSec=0\n\n[Service]\nRestart=always\nRestartSec=2\n";

afterEach(function () {
    SSHConnectionManager::createTransportUsing(null);
});

function restartCaddyServer(array $attributes = []): Server
{
    return Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'meta' => ['caddy_admin' => 'socket'], ...$attributes]);
}

test('a web server Coresmith installs starts again by itself after a crash, however often it fails', function () {
    $server = restartCaddyServer();
    $transport = new FakeSSHTransport;

    app(CaddyInstaller::class)->install((new SSHConnection($server, $transport))->connect());

    $commands = $transport->commands();
    $reload = array_key_first(array_filter($commands, fn(string $command): bool => str_contains($command, CaddyInstaller::RESTART_DROP_IN . ' && systemctl daemon-reload')));
    $restart = array_key_first(array_filter($commands, fn(string $command): bool => str_contains($command, 'systemctl restart caddy')));

    expect($transport->uploads()[CaddyInstaller::RESTART_DROP_IN] ?? null)->toBe(RESTART_CADDY_UNIT)
        ->and($reload)->toBeInt()->toBeLessThan($restart)
        ->and($server->fresh()->meta)->toMatchArray(['caddy_admin' => 'socket', CaddyInstaller::RESTARTS => true]);
});

test('a server set up before gets the same without its web server stopping', function () {
    $server = restartCaddyServer();
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    app()->call([new RestartCaddyAfterCrash($server), 'handle']);

    expect($transport->uploads()[CaddyInstaller::RESTART_DROP_IN] ?? null)->toBe(RESTART_CADDY_UNIT)
        ->and(implode("\n", $transport->commands()))->toContain('systemctl daemon-reload')
        ->not->toContain('restart caddy')
        ->not->toContain('reload caddy')
        ->and($server->fresh()->meta)->toBeInAnyKeyOrder(['caddy_admin' => 'socket', CaddyInstaller::RESTARTS => true]);
});

test('a server that refuses the change is tried again an hour later', function () {
    $server = restartCaddyServer();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->respondTo('systemctl daemon-reload', 'Failed to connect to bus', 1));

    app()->call([new RestartCaddyAfterCrash($server), 'handle']);

    expect($server->fresh()->meta)->toBe(['caddy_admin' => 'socket']);
});

test("every hour, each active and reachable server without it gets it, Coresmith's own machine included", function () {
    Queue::fake();
    $due = restartCaddyServer(['status' => ServerStatus::Active]);
    $own = restartCaddyServer(['status' => ServerStatus::Active, 'runs_coresmith' => true]);
    restartCaddyServer(['status' => ServerStatus::Active, 'meta' => [CaddyInstaller::RESTARTS => true]]);
    restartCaddyServer(['status' => ServerStatus::Active, 'unreachable_since' => now()]);
    restartCaddyServer(['status' => ServerStatus::Active, 'pending_host_key_fingerprint' => 'SHA256:changed']);
    restartCaddyServer(['status' => ServerStatus::Pending]);

    $event = collect(app(Schedule::class)->events())->first(fn($event): bool => $event->description === 'coresmith:restart-caddy-after-crash');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *');

    $event->run(app());

    Queue::assertPushed(RestartCaddyAfterCrash::class, 2);
    Queue::assertPushed(RestartCaddyAfterCrash::class, fn(RestartCaddyAfterCrash $job): bool => $job->server->is($due));
    Queue::assertPushed(RestartCaddyAfterCrash::class, fn(RestartCaddyAfterCrash $job): bool => $job->server->is($own));
});

test('a server never gets it from two jobs at once', function () {
    $server = Server::factory()->make(['id' => '01JC0000000000000000000000']);

    expect(new RestartCaddyAfterCrash($server))->toBeInstanceOf(ShouldBeUnique::class)
        ->and((new RestartCaddyAfterCrash($server))->uniqueId())->toBe('01JC0000000000000000000000');
});
