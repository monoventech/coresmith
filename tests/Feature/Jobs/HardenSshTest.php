<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Jobs\CheckThisMachineSsh;
use App\Jobs\HardenSsh;
use App\Jobs\SyncAuthorizedKeys;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Server\SecurityHardening;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

function hardenSshSettings(string $password = 'no', string $root = 'without-password', string $keyboard = 'no'): string
{
    return "port 22\npermitrootlogin {$root}\npubkeyauthentication yes\npasswordauthentication {$password}\nkbdinteractiveauthentication {$keyboard}\n";
}

function hardenSshRun(Server $server, FakeSSHTransport $transport): FakeSSHTransport
{
    $transport->respondTo('SSH_CONNECTION', "198.51.100.9 50122 192.0.2.20 {$server->ssh_port}");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    app()->call([new HardenSsh($server), 'handle']);

    return $transport;
}

function hardenSshServer(array $meta = ['cpu_cores' => 2]): Server
{
    return Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'ssh_port' => 2222, 'meta' => $meta]);
}

afterEach(function () {
    SSHConnectionManager::createTransportUsing(null);
});

test('the SSH settings go in a file sshd reads before any other, so an earlier file cannot turn passwords back on', function () {
    $server = hardenSshServer();
    $transport = hardenSshRun($server, (new FakeSSHTransport)->respondTo('sshd -T', hardenSshSettings()));

    expect(array_keys($transport->uploads()))->toBe(['/etc/ssh/sshd_config.d/00-coresmith.conf'])
        ->and($transport->uploads()['/etc/ssh/sshd_config.d/00-coresmith.conf'])->toContain("Port 2222\nPasswordAuthentication no\nKbdInteractiveAuthentication no\nChallengeResponseAuthentication no\n")
        ->and(implode("\n", $transport->commands()))->toContain('rm -f /etc/ssh/sshd_config.d/99-coresmith.conf')
        ->and($server->fresh()->meta)->toBeInAnyKeyOrder(['cpu_cores' => 2, 'ssh_hardening' => 'verified', 'ssh_forwarding' => 'local']);
});

test('a server whose sshd never reads the drop-in folder gets the settings at the top of sshd_config instead, checked before they replace it', function () {
    $server = hardenSshServer();
    $transport = hardenSshRun($server, (new FakeSSHTransport)
        ->respondTo(SecurityHardening::READS_DROP_INS, '', 1)
        ->respondTo('sshd -T', hardenSshSettings()));
    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("printf '%s\\n' '# coresmith-sshd begin' 'PasswordAuthentication no' 'KbdInteractiveAuthentication no' 'ChallengeResponseAuthentication no' 'PermitRootLogin prohibit-password'")
        ->and($commands)->toContain('sshd -t -f "$tmp" && cat "$tmp" > /etc/ssh/sshd_config')
        ->and($commands)->not->toContain('sntrup761')
        ->and($server->fresh()->meta['ssh_hardening'] ?? null)->toBe('verified');
});

test('when sshd still accepts passwords after the drop-in, the settings also go at the top of sshd_config and sshd is checked again', function () {
    $server = hardenSshServer();
    $transport = hardenSshRun($server, (new FakeSSHTransport)->respondToSequence('sshd -T', [[hardenSshSettings(password: 'yes')], [hardenSshSettings()]]));

    expect(implode("\n", $transport->commands()))->toContain("'# coresmith-sshd begin'")
        ->and(count(array_filter($transport->commands(), fn(string $command): bool => str_contains($command, 'sshd -T'))))->toBe(2)
        ->and($server->fresh()->meta['ssh_hardening'] ?? null)->toBe('verified');
});

test('sshd that still accepts passwords is recorded with what it reports, never as verified', function (string $settings, string $reported) {
    $server = hardenSshServer(['cpu_cores' => 2, 'ssh_hardening' => 'verified']);
    hardenSshRun($server, (new FakeSSHTransport)->respondTo('sshd -T', $settings));

    expect($server->fresh()->meta)->toBeInAnyKeyOrder(['cpu_cores' => 2, 'ssh_hardening_error' => $reported]);
})->with([
    'passwords' => [hardenSshSettings(password: 'yes'), 'sshd reports passwordauthentication yes'],
    'keyboard-interactive' => [hardenSshSettings(keyboard: 'yes'), 'sshd reports kbdinteractiveauthentication yes'],
    'root with a password' => [hardenSshSettings(root: 'yes'), 'sshd reports permitrootlogin yes'],
    'an older sshd' => ["permitrootlogin without-password\npasswordauthentication no\nchallengeresponseauthentication yes\n", 'sshd reports challengeresponseauthentication yes'],
    'nothing at all' => ['', "sshd didn't report its settings"],
]);

test('a step that fails is recorded with what went wrong, and a later success clears it', function () {
    $server = hardenSshServer();
    hardenSshRun($server, (new FakeSSHTransport)->respondTo('sshd -t', "/etc/ssh/sshd_config line 3: Bad configuration option: Foo\n", 255));

    expect($server->fresh()->meta)->toBeInAnyKeyOrder(['cpu_cores' => 2, 'ssh_hardening_error' => '/etc/ssh/sshd_config line 3: Bad configuration option: Foo']);

    hardenSshRun($server->fresh(), (new FakeSSHTransport)->respondTo('sshd -T', hardenSshSettings()));

    expect($server->fresh()->meta)->toBeInAnyKeyOrder(['cpu_cores' => 2, 'ssh_hardening' => 'verified', 'ssh_forwarding' => 'local']);
});

test('every hour, each active and reachable server not yet verified gets its SSH settings, and only those', function () {
    Queue::fake();
    $due = Server::factory()->create(['status' => ServerStatus::Active, 'meta' => ['cpu_cores' => 2]]);
    $failing = Server::factory()->create(['status' => ServerStatus::Active, 'meta' => ['ssh_hardening_error' => 'sshd reports passwordauthentication yes']]);
    $before = Server::factory()->create(['status' => ServerStatus::Active, 'meta' => ['ssh_hardening' => 'verified']]);
    Server::factory()->create(['status' => ServerStatus::Active, 'meta' => ['ssh_hardening' => 'verified', 'ssh_forwarding' => 'local']]);
    Server::factory()->create(['status' => ServerStatus::Active, 'unreachable_since' => now()]);
    Server::factory()->create(['status' => ServerStatus::Active, 'pending_host_key_fingerprint' => 'SHA256:changed']);
    Server::factory()->create(['status' => ServerStatus::Pending]);

    $event = collect(app(Schedule::class)->events())->first(fn($event): bool => $event->description === 'coresmith:harden-ssh');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *');

    $event->run(app());

    Queue::assertPushed(HardenSsh::class, 3);
    Queue::assertPushed(HardenSsh::class, fn(HardenSsh $job): bool => $job->server->is($due));
    Queue::assertPushed(HardenSsh::class, fn(HardenSsh $job): bool => $job->server->is($before));
    Queue::assertPushed(HardenSsh::class, fn(HardenSsh $job): bool => $job->server->is($failing));
});

test('the machine Coresmith runs on is handed back to its owner once, whatever an earlier version recorded', function (?string $recorded, bool $due) {
    Queue::fake();
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'runs_coresmith' => true, 'meta' => $recorded === null ? ['cpu_cores' => 2] : ['ssh_hardening' => $recorded]]);

    collect(app(Schedule::class)->events())->first(fn($event): bool => $event->description === 'coresmith:harden-ssh')->run(app());

    expect(Queue::pushed(HardenSsh::class)->filter(fn(HardenSsh $job): bool => $job->server->is($server))->count())->toBe($due ? 1 : 0);
})->with([
    'never hardened' => [null, true],
    'hardened by an earlier version' => ['verified', true],
    'with passwords kept by an earlier version' => ['passwords_kept', true],
    'already left to its owner' => ['owner', false],
]);

test('a server never gets its SSH settings from two jobs at once', function () {
    $server = Server::factory()->make(['id' => '01JC0000000000000000000000']);

    expect(new HardenSsh($server))->toBeInstanceOf(ShouldBeUnique::class)
        ->and((new HardenSsh($server))->uniqueId())->toBe('01JC0000000000000000000000');
});

function hardenSshThisMachine(bool $withKey, array $attributes = []): Server
{
    $team = Team::factory()->create();
    $owner = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    if ($withKey) {
        $owner->sshKeys()->create(['name' => 'laptop', 'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIK3c2T1iNFs1YD4dSAe0LJ6V8Gt5hhX8ArXQpZ5MA7qC owner@laptop', 'fingerprint' => 'SHA256:laptop']);
    }

    return Server::factory()->for($team)->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu', 'ssh_port' => 22, 'runs_coresmith' => true, 'ip_address' => '127.0.0.1', 'meta' => [], ...$attributes]);
}

test("on Coresmith's own machine, SSH stays as the owner set it up: Coresmith writes no settings, takes back what it wrote, and records what sshd reports", function () {
    $this->freezeTime();
    $server = hardenSshThisMachine(true);
    $transport = hardenSshRun($server, (new FakeSSHTransport)->respondTo('sshd -T', hardenSshSettings()));
    $commands = implode("\n", $transport->commands());

    expect($transport->uploads())->not->toHaveKey(SecurityHardening::SSHD_CONFIG)
        ->and($commands)->toContain('rm -f ' . SecurityHardening::SSHD_CONFIG . ' ' . SecurityHardening::LEGACY_SSHD_CONFIG)
        ->and($commands)->toContain(SecurityHardening::MANAGED_KEYS_BEGIN)
        ->and($commands)->not->toContain('owner@laptop')
        ->and($server->fresh()->meta)->toBe(['ssh_hardening' => 'owner', 'ssh_passwords' => 'off', 'ssh_passwords_checked_at' => now()->toIso8601String()])
        ->and($server->fresh()->sshLeftToOwner())->toBeTrue()
        ->and($server->fresh()->sshHardened())->toBeFalse();
});

test("where the owner's own SSH settings still take passwords on Coresmith's machine, that is recorded and left alone", function () {
    $this->freezeTime();
    $server = hardenSshThisMachine(false);
    $transport = hardenSshRun($server, (new FakeSSHTransport)->respondTo('sshd -T', hardenSshSettings('yes', 'yes', 'yes')));

    expect($transport->uploads())->not->toHaveKey(SecurityHardening::SSHD_CONFIG)
        ->and($server->fresh()->meta)->toBe([
            'ssh_hardening' => 'owner',
            'ssh_passwords' => 'on',
            'ssh_password_logins' => ['password', 'keyboard', 'root'],
            'ssh_password_sources' => [],
            'ssh_passwords_checked_at' => now()->toIso8601String(),
        ]);
});

test('every hour, the machine left to its owner has its password logins read again, and no other server does', function () {
    Queue::fake();
    $machine = Server::factory()->create(['status' => ServerStatus::Active, 'runs_coresmith' => true, 'meta' => ['ssh_hardening' => 'owner']]);
    Server::factory()->create(['status' => ServerStatus::Active, 'meta' => ['ssh_hardening' => 'verified']]);
    Server::factory()->create(['status' => ServerStatus::Active, 'meta' => ['cpu_cores' => 2]]);

    collect(app(Schedule::class)->events())->first(fn($event): bool => $event->description === 'coresmith:harden-ssh')->run(app());

    Queue::assertPushed(CheckThisMachineSsh::class, 1);
    Queue::assertPushed(CheckThisMachineSsh::class, fn(CheckThisMachineSsh $job): bool => $job->server->is($machine));
    Queue::assertNotPushed(HardenSsh::class, fn(HardenSsh $job): bool => $job->server->is($machine));
});

test("owners' and admins' keys never go onto root on Coresmith's own machine, and any put there before come off", function () {
    Queue::fake([HardenSsh::class]);
    $machine = hardenSshThisMachine(true, ['status' => ServerStatus::Active]);
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    app()->call([new SyncAuthorizedKeys($machine), 'handle']);

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain(SecurityHardening::MANAGED_KEYS_BEGIN)
        ->and($commands)->not->toContain('owner@laptop');
    Queue::assertNotPushed(HardenSsh::class);
});
