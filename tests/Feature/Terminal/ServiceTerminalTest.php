<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Enums\TerminalEndReason;
use App\Enums\TerminalMode;
use App\Enums\TerminalStatus;
use App\Events\TerminalEnded;
use App\Events\TerminalOutput;
use App\Jobs\RunTerminal;
use App\Models\Server;
use App\Models\Service;
use App\Models\TerminalSession;
use App\Models\User;
use App\Services\SSH\SSHConnectionManager;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

/**
 * @return array{server: Server, developer: User, service: Service}
 */
function serviceTerminalSetup(): array
{
    config(['broadcasting.default' => 'reverb', 'coresmith.live.socket.key' => 'local-key']);
    $server = Server::factory()->create(['name' => 'beelink', 'ssh_user' => 'root', 'status' => ServerStatus::Active, 'runs_coresmith' => true, 'meta' => ['systemd' => 255]]);
    $developer = User::factory()->create();
    $server->team->members()->attach($developer, ['role' => TeamRole::Developer->value, 'sees_everything' => false]);
    app(TeamAccess::class)->grant($server->team, $developer, $server);
    $service = Service::factory()->for($server)->amp()->create(['team_id' => $server->team_id, 'name' => 'Amp', 'slug' => 'amp', 'system_user' => 'coresmith-svc-amp', 'created_by' => $developer->id]);

    return ['server' => $server, 'developer' => $developer->fresh(), 'service' => $service];
}

test('a developer opens a shell as their own service, even on the machine Coresmith runs on', function () {
    Queue::fake();
    ['server' => $server, 'developer' => $developer, 'service' => $service] = serviceTerminalSetup();

    $this->actingAs($developer)->get(route('servers.terminal', $server))->assertForbidden();
    $this->actingAs($developer)->post(route('servers.services.terminal', [$server, $service]), ['sign_in' => true])->assertSessionHasErrors(['password' => 'Enter your password to open a terminal.']);
    $this->actingAs($developer)->post(route('servers.services.terminal', [$server, $service]), ['sign_in' => true, 'password' => 'password']);

    $session = TerminalSession::query()->sole();

    expect($session)->mode->toBe(TerminalMode::Service)->service_id->toBe($service->id)->sign_in->toBeTrue()->user_id->toBe($developer->id);
    Queue::assertPushed(RunTerminal::class, 1);

    $this->actingAs($developer)->get(route('servers.terminal.show', [$server, $session]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('terminal.service', ['name' => 'Amp', 'agent' => 'Amp'])
        ->where('terminal.as', 'coresmith-svc-amp')
        ->where('links.again', route('servers.services.show', [$server, $service])));
});

test("nobody opens a service's shell through the server's own terminal form", function () {
    ['server' => $server] = serviceTerminalSetup();
    $owner = User::factory()->create();
    $server->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $this->actingAs($owner->fresh())->post(route('servers.terminal.store', $server), ['mode' => 'service', 'password' => 'password'])->assertSessionHasErrors('mode');
});

test("the shell runs in the service's sandbox, says how to sign in, and no check of the server follows", function () {
    Event::fake([TerminalOutput::class, TerminalEnded::class]);
    ['server' => $server, 'developer' => $developer, 'service' => $service] = serviceTerminalSetup();
    $session = TerminalSession::query()->create(['team_id' => $server->team_id, 'server_id' => $server->id, 'user_id' => $developer->id, 'service_id' => $service->id, 'mode' => TerminalMode::Service, 'status' => TerminalStatus::Starting, 'sign_in' => true, 'cols' => 120, 'rows' => 32]);
    $transport = (new FakeSSHTransport)->shellPrints('https://ampcode.com/auth/cli-login')->shellEndsAfterOutput();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app()->call([new RunTerminal($session), 'handle']);
    } finally {
        SSHConnectionManager::createTransportUsing(null);
        app(SSHConnectionManager::class)->disconnectAll();
    }

    $output = Event::dispatched(TerminalOutput::class)->map(fn(array $call): string => base64_decode($call[0]->broadcastWith()['data']))->implode('');

    expect($transport->shellCommand())
        ->toStartWith('systemd-run --quiet --collect')
        ->toContain("'--property=User=coresmith-svc-amp'")
        ->toContain('InaccessiblePaths=-/opt/coresmith')
        ->toEndWith("amp.shell.sh' sign-in")
        ->and($output)->toContain('Open the link Amp prints')
        ->and($session->fresh())->changes->toBeNull()->end_reason->toBe(TerminalEndReason::Ended)
        ->and(Activity::query()->where('description', 'service_terminal_opened')->count())->toBe(1)
        ->and(Activity::query()->where('description', 'terminal_opened')->count())->toBe(0);
});

test('losing the server ends an open shell', function () {
    ['server' => $server, 'developer' => $developer, 'service' => $service] = serviceTerminalSetup();
    $session = TerminalSession::query()->create(['team_id' => $server->team_id, 'server_id' => $server->id, 'user_id' => $developer->id, 'service_id' => $service->id, 'mode' => TerminalMode::Service, 'status' => TerminalStatus::Open, 'started_at' => now(), 'cols' => 120, 'rows' => 32]);
    app(TeamAccess::class)->sync($server->team, $developer, false, [], []);

    $this->artisan('coresmith:sweep-terminals')->assertSuccessful();

    expect($session->fresh())->status->toBe(TerminalStatus::Closed)->end_reason->toBe(TerminalEndReason::RoleChanged);
});
