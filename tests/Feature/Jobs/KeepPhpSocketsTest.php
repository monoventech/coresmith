<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\ServerStatus;
use App\Jobs\KeepPhpSockets;
use App\Models\Application;
use App\Models\Server;
use App\Services\Process\PhpSockets;
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSSHTransport;

function phpSocketsServer(string $name, array $server = [], array $application = []): Server
{
    $server = Server::factory()->active()->create(['name' => $name, ...$server]);
    Application::factory()->for($server)->for($server->team)->create(['type' => ApplicationType::Php, 'current_release' => '20261217-090000', ...$application]);

    return $server;
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('the folder PHP apps answer through comes back at every boot, before they start', function () {
    $folder = sys_get_temp_dir() . '/php-sockets-' . getmypid();
    File::ensureDirectoryExists("{$folder}/bin");
    File::put("{$folder}/bin/systemd-tmpfiles", "#!/bin/bash\necho \"\$@\" > {$folder}/asked\n");
    File::chmod("{$folder}/bin/systemd-tmpfiles", 0755);

    $ran = Process::env(['PATH' => "{$folder}/bin:" . getenv('PATH')])->run(['bash', '-c', str_replace('/etc/tmpfiles.d/', "{$folder}/", PhpSockets::keep())]);

    expect($ran->exitCode())->toBe(0)
        ->and(File::get("{$folder}/coresmith-php.conf"))->toBe("d /run/php 0755 root root -\n")
        ->and(trim(File::get("{$folder}/asked")))->toBe("--create {$folder}/coresmith-php.conf");
    File::deleteDirectory($folder);
});

test('setting up a PHP app writes the rule, and another app needs none', function (ApplicationType $type, bool $writes) {
    $transport = new FakeSSHTransport;
    $application = Application::factory()->create(['type' => $type]);

    app(ProcessManager::class)->install(new SSHConnection($application->server, $transport), $application);

    expect(str_contains(implode("\n", $transport->commands()), PhpSockets::RULE))->toBe($writes);
})->with(['PHP' => [ApplicationType::Php, true], 'JavaScript' => [ApplicationType::Js, false]]);

test('servers that already run PHP apps get the rule once, without a deploy', function () {
    Queue::fake();
    $due = phpSocketsServer('web-01');
    phpSocketsServer('web-02', application: ['type' => ApplicationType::Js]);
    phpSocketsServer('web-03', application: ['current_release' => null]);
    phpSocketsServer('web-04', ['unreachable_since' => now()]);
    phpSocketsServer('web-05', ['status' => ServerStatus::Pending]);
    phpSocketsServer('web-06', ['meta' => [KeepPhpSockets::KEPT => true]]);

    KeepPhpSockets::catchUp();
    KeepPhpSockets::catchUp();

    Queue::assertPushed(KeepPhpSockets::class, 1);
    Queue::assertPushed(KeepPhpSockets::class, fn(KeepPhpSockets $job): bool => $job->server->is($due));
});

test('a server is done once the rule is there, and tried again if it could not be reached', function () {
    $server = phpSocketsServer('web-01', ['meta' => ['memory_mb' => 2048]]);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->refuseConnections());
    expect(fn() => app()->call([new KeepPhpSockets($server), 'handle']))->toThrow(RuntimeException::class);
    expect($server->fresh()->meta)->toBe(['memory_mb' => 2048]);

    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    app()->call([new KeepPhpSockets($server), 'handle']);

    expect($transport->commands())->toBe([PhpSockets::keep()])
        ->and($server->fresh()->meta)->toBeInAnyKeyOrder(['memory_mb' => 2048, KeepPhpSockets::KEPT => true]);
});
