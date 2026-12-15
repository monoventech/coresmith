<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\ServiceAction;
use App\Enums\ServiceKind;
use App\Enums\ServiceStatus;
use App\Jobs\ChangeService;
use App\Jobs\InstallService;
use App\Jobs\RemoveService;
use App\Models\Server;
use App\Models\Service;
use App\Services\Services\LocalNetwork;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Sleep;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

const SERVICE_NETWORK = "holds\n--\n--\n192.168.0.248\n--\n127.0.0.53\n";

function serviceManagerService(array $attributes = []): Service
{
    $server = Server::factory()->create(['name' => 'web-1', 'ssh_user' => 'root', 'os_name' => 'ubuntu', 'status' => ServerStatus::Active, 'host_key_fingerprint' => null, 'meta' => ['systemd' => 255]]);

    return Service::factory()->for($server)->create(['name' => 'Price bot', 'slug' => 'price-bot', 'system_user' => 'coresmith-svc-price-bot', 'status' => ServiceStatus::Installing, 'variables' => "API_KEY=abc123456\n", ...$attributes]);
}

function serviceManagerState(string $active = 'active', int $restarts = 0): string
{
    return "Id=coresmith-svc-price-bot.service\nLoadState=loaded\nActiveState={$active}\nSubState=running\nNRestarts={$restarts}\nMemoryCurrent=52428800\nActiveEnterTimestamp=@1795212000";
}

function serviceManagerRun(object $job, FakeSSHTransport $transport): ?Throwable
{
    Sleep::fake();
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    try {
        app()->call([$job, 'handle']);

        return null;
    } catch (Throwable $failure) {
        $job->failed($failure);

        return $failure;
    } finally {
        SSHConnectionManager::createTransportUsing(null);
        app(SSHConnectionManager::class)->disconnectAll();
    }
}

test('setting up a service makes its user, writes its files and starts it', function () {
    $service = serviceManagerService();
    $transport = (new FakeSSHTransport)->respondTo('/sys/fs/cgroup', SERVICE_NETWORK)->respondTo('systemctl show', serviceManagerState());

    expect(serviceManagerRun(new InstallService($service), $transport))->toBeNull();

    $commands = implode("\n", $transport->commands());
    $uploads = $transport->uploads();

    expect($commands)
        ->toContain("useradd --system --create-home --home-dir '/home/coresmith-svc-price-bot' --shell /usr/sbin/nologin")
        ->toContain("getent group 'coresmith-svc-price-bot' >/dev/null && echo '-g coresmith-svc-price-bot' || echo --user-group")
        ->toContain("chmod 700 '/home/coresmith-svc-price-bot'")
        ->toContain("install -m 0600 -o root -g root /dev/null '/etc/coresmith-services/price-bot.env'")
        ->toContain("install -m 0640 -o root -g coresmith-svc-price-bot /dev/null '/etc/coresmith-services/price-bot.sh'")
        ->toContain("systemctl enable 'coresmith-svc-price-bot' && systemctl restart 'coresmith-svc-price-bot'")
        ->not->toContain('ampcode.com')
        ->and($uploads['/etc/coresmith-services/price-bot.sh'])->toEndWith("./bot --verbose\n")
        ->and($uploads['/etc/coresmith-services/price-bot.env'])->toBe("API_KEY=\"abc123456\"\n")
        ->and($uploads['/etc/systemd/system/coresmith-svc-price-bot.service'])->toContain('IPAddressDeny=')
        ->and($service->fresh())->status->toBe(ServiceStatus::Ready)->active_state->toBe('active')->memory_bytes->toBe(52428800)
        ->and($service->server->fresh()->meta[LocalNetwork::META]['own'])->toBe(['192.168.0.248'])
        ->and(Activity::query()->where('description', 'service_ready')->count())->toBe(1);
});

test("an agent's program is installed as the service's user, and it waits for a sign-in instead of starting", function () {
    $service = serviceManagerService(['kind' => ServiceKind::Amp, 'folder' => 'code', 'command' => 'amp --no-tui', 'wanted' => false, 'awaits_sign_in' => true]);
    $transport = (new FakeSSHTransport)->respondTo('/sys/fs/cgroup', SERVICE_NETWORK)->respondTo('for tool in', '', 1);

    expect(serviceManagerRun(new InstallService($service), $transport))->toBeNull();

    $commands = implode("\n", $transport->commands());

    expect($commands)
        ->toContain("apt-get install -y --no-install-recommends 'git' 'tmux' 'curl' 'unzip'")
        ->toContain('https://ampcode.com/install.sh')
        ->toContain("'--property=User=coresmith-svc-price-bot'")
        ->not->toContain('systemctl enable')
        ->and($service->fresh())->status->toBe(ServiceStatus::Ready)->awaits_sign_in->toBeTrue()->active_state->toBeNull();
});

test('tools already on the server are not installed again', function () {
    $service = serviceManagerService(['kind' => ServiceKind::Amp, 'wanted' => false]);
    $transport = (new FakeSSHTransport)->respondTo('/sys/fs/cgroup', SERVICE_NETWORK);

    serviceManagerRun(new InstallService($service), $transport);

    expect(implode("\n", $transport->commands()))->not->toContain('apt-get');
});

test('a user left by an earlier service is never taken over', function () {
    $service = serviceManagerService();
    $transport = (new FakeSSHTransport)->respondTo('useradd', "coresmith-taken\n");

    expect(serviceManagerRun(new InstallService($service), $transport))->not->toBeNull()
        ->and($transport->uploads())->toBe([])
        ->and($service->fresh())->status->toBe(ServiceStatus::Failed)
        ->error->toBe('web-1 still has a user or a folder called coresmith-svc-price-bot from an earlier service. Delete this one and add it under another name.');
});

test("an agent's installer that stops says its last line", function () {
    $service = serviceManagerService(['kind' => ServiceKind::Amp, 'wanted' => false]);
    $transport = (new FakeSSHTransport)->respondTo('/sys/fs/cgroup', SERVICE_NETWORK)->respondTo('ampcode.com', "Amp CLI installer\n\e[31m·─╳  Unsupported platform: linux-riscv64\e[0m\n", 1);

    serviceManagerRun(new InstallService($service), $transport);

    expect($service->fresh()->error)->toBe("Amp's installer stopped: ·─╳  Unsupported platform: linux-riscv64");
});

test('an error nobody wrote for people is not shown', function () {
    $service = serviceManagerService();
    $transport = (new FakeSSHTransport)->respondTo('useradd', 'useradd: cannot lock /etc/passwd', 1);

    serviceManagerRun(new InstallService($service), $transport);

    expect($service->fresh())->status->toBe(ServiceStatus::Failed)->error->toBeNull()->step->toBeNull();
});

test('stopping keeps it off after a reboot, and starting or restarting brings it back', function (ServiceAction $action, bool $wanted, string $command) {
    $service = serviceManagerService(['status' => ServiceStatus::Ready, 'wanted' => $wanted]);
    $transport = (new FakeSSHTransport)->respondTo('systemctl show', serviceManagerState($wanted ? 'active' : 'inactive'));

    expect(serviceManagerRun(new ChangeService($service, $action), $transport))->toBeNull()
        ->and(implode("\n", $transport->commands()))->toContain($command)
        ->and($service->fresh()->active_state)->toBe($wanted ? 'active' : 'inactive');
})->with([
    'stop' => [ServiceAction::Stop, false, "systemctl disable --now 'coresmith-svc-price-bot'"],
    'start' => [ServiceAction::Start, true, "systemctl enable 'coresmith-svc-price-bot' && systemctl restart 'coresmith-svc-price-bot'"],
    'restart' => [ServiceAction::Restart, true, "systemctl restart 'coresmith-svc-price-bot'"],
]);

test('a restart that waited behind a stop leaves the service off', function () {
    $service = serviceManagerService(['status' => ServiceStatus::Ready, 'wanted' => true]);
    $restart = new ChangeService($service, ServiceAction::Restart);
    Service::query()->whereKey($service->id)->update(['wanted' => false]);
    $transport = (new FakeSSHTransport)->respondTo('systemctl show', serviceManagerState('inactive'));

    serviceManagerRun($restart, $transport);

    expect(implode("\n", $transport->commands()))->toContain('systemctl disable --now')->not->toContain('systemctl restart');
});

test('new settings are written, and a stopped service stays stopped', function () {
    $service = serviceManagerService(['status' => ServiceStatus::Ready, 'wanted' => false, 'command' => './other']);
    $transport = (new FakeSSHTransport)->respondTo('/sys/fs/cgroup', SERVICE_NETWORK)->respondTo('systemctl show', serviceManagerState('inactive'));

    serviceManagerRun(new ChangeService($service, ServiceAction::Apply), $transport);

    expect($transport->uploads()['/etc/coresmith-services/price-bot.sh'])->toEndWith("./other\n")
        ->and(implode("\n", $transport->commands()))->not->toContain('systemctl restart');
});

test("a change the server didn't take is named on the page", function () {
    $service = serviceManagerService(['status' => ServiceStatus::Ready]);
    $transport = (new FakeSSHTransport)->respondTo('systemctl enable', 'Failed', 1);

    serviceManagerRun(new ChangeService($service, ServiceAction::Restart), $transport);

    expect($service->fresh()->error)->toBe("Coresmith couldn't restart it on web-1. Check the server is online, then try again.");
});

test('deleting stops it, then removes its unit, files, user and home', function () {
    $service = serviceManagerService(['status' => ServiceStatus::Removing]);
    $transport = (new FakeSSHTransport)->respondTo('coresmith-owned', "coresmith-owned\n");

    expect(serviceManagerRun(new RemoveService($service, ServiceStatus::Ready), $transport))->toBeNull();

    $commands = $transport->commands();
    $at = fn(string $needle): int => array_key_first(array_filter($commands, fn(string $command): bool => str_contains($command, $needle))) ?? -1;
    $gone = Service::withTrashed()->find($service->id);

    expect($at('systemctl disable --now'))->toBeGreaterThanOrEqual(0)->toBeLessThan($at('userdel --remove'))
        ->and(implode("\n", $commands))->toContain("rm -rf '/home/coresmith-svc-price-bot' && rm -f '/etc/coresmith-services/price-bot.id'")
        ->and($gone->trashed())->toBeTrue()
        ->and($gone->variables)->toBeNull()
        ->and(Activity::query()->where('description', 'service_deleted')->count())->toBe(1);
});

test("deleting one that never got its user leaves an earlier service's user and files alone", function () {
    $service = serviceManagerService(['status' => ServiceStatus::Removing]);
    $transport = new FakeSSHTransport;

    expect(serviceManagerRun(new RemoveService($service, ServiceStatus::Failed), $transport))->toBeNull();

    expect(implode("\n", $transport->commands()))->not->toContain('userdel')->not->toContain('rm -')->not->toContain('systemctl')
        ->and($service->fresh()->trashed())->toBeTrue();
});

test("a service that ran here is never called deleted while a user or folder of its name isn't its own", function () {
    $service = serviceManagerService(['status' => ServiceStatus::Removing]);
    $transport = (new FakeSSHTransport)->respondTo('coresmith-owned', "coresmith-left\n");

    serviceManagerRun(new RemoveService($service, ServiceStatus::Ready), $transport);

    expect(implode("\n", $transport->commands()))->not->toContain('userdel')
        ->and($service->fresh())->status->toBe(ServiceStatus::Ready)
        ->error->toBe("web-1 has a user or a folder called coresmith-svc-price-bot that this service didn't set up. Remove them from a root terminal, then delete this service again.");
});

test('what a service set up is its own by the mark it left, also after a move gave it a new id', function () {
    $service = serviceManagerService(['status' => ServiceStatus::Removing, 'marker' => '01JEAR1ER00000000000000000']);
    $transport = (new FakeSSHTransport)->respondTo('coresmith-owned', "coresmith-owned\n");

    expect(serviceManagerRun(new RemoveService($service, ServiceStatus::Ready), $transport))->toBeNull()
        ->and($service->marker)->not->toBe($service->id)
        ->and(implode("\n", $transport->commands()))->toContain("= '01JEAR1ER00000000000000000' ]")->toContain('userdel --remove');
});

test('a job left over from a detached server does nothing', function (string $job) {
    $service = serviceManagerService(['status' => ServiceStatus::Ready]);
    $service->server->delete();
    $transport = new FakeSSHTransport;

    expect(serviceManagerRun(match ($job) {
        InstallService::class => new InstallService($service->fresh()),
        ChangeService::class => new ChangeService($service->fresh(), ServiceAction::Restart),
        RemoveService::class => new RemoveService($service->fresh(), ServiceStatus::Ready),
    }, $transport))->toBeNull()
        ->and($transport->commands())->toBe([]);
})->with([InstallService::class, ChangeService::class, RemoveService::class]);

test("a service the server couldn't delete stays, with its state from before and a reason", function () {
    $service = serviceManagerService(['status' => ServiceStatus::Removing]);
    $transport = (new FakeSSHTransport)->respondTo('coresmith-owned', "coresmith-owned\n")->respondTo('userdel', 'busy', 1);

    serviceManagerRun(new RemoveService($service, ServiceStatus::Ready), $transport);

    expect($service->fresh())->status->toBe(ServiceStatus::Ready)
        ->error->toBe("Coresmith couldn't delete it from web-1, so it's still there. Check the server is online, then delete it again.");
});
