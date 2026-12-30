<?php

declare(strict_types=1);

use App\Exceptions\SSHCommandFailedException;
use App\Models\Application;
use App\Models\Server;
use App\Services\Caddy\CaddyRouteBuilder;
use App\Services\Deployment\CrontabBuilder;
use App\Services\Process\WakeOnVisit;
use App\Services\SSH\SSHConnection;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Support\FakeSSHTransport;

function wakeOnVisitApp(): Application
{
    return Application::factory()->create(['slug' => 'shop']);
}

function wakeOnVisitConnection(FakeSSHTransport $transport): SSHConnection
{
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'ubuntu']);

    return (new SSHConnection($server, $transport))->connect();
}

test('the socket lets only Caddy connect and starts the helper once per visit', function () {
    expect((new WakeOnVisit)->socketUnit())
        ->toContain("ListenStream=/run/coresmith-wake.sock\n")
        ->toContain("SocketUser=root\n")
        ->toContain("SocketGroup=caddy\n")
        ->toContain("SocketMode=0660\n")
        ->toContain("Accept=yes\n")
        ->toContain("MaxConnections=64\n")
        ->toContain("WantedBy=sockets.target\n");
});

test('the helper runs unconfined, quietly and briefly', function () {
    expect((new WakeOnVisit)->serviceUnit())
        ->toContain("ExecStart=/usr/bin/env bash /usr/local/libexec/coresmith/wake-app /var/lib/coresmith-wake 25 /var/run/php\n")
        ->toContain("StandardInput=socket\n")
        ->toContain("StandardOutput=socket\n")
        ->toContain("StandardError=journal\n")
        ->toContain("LogLevelMax=warning\n")
        ->toContain("RuntimeMaxSec=60\n")
        ->toContain("CollectMode=inactive-or-failed\n");
});

test('the helper looks for PHP-FPM sockets in the folder the routes send PHP to', function () {
    expect(dirname((new CaddyRouteBuilder)->fpmSocket(wakeOnVisitApp())))->toBe(WakeOnVisit::PHP_SOCKETS);
});

test('the arm file names each unit and what to wait for', function () {
    $waker = new WakeOnVisit;

    expect($waker->file(['coresmith-app-shop-web', 'coresmith-app-shop-queue'], 8000, null))->toBe("unit coresmith-app-shop-web\nunit coresmith-app-shop-queue\nport 8000\n")
        ->and($waker->file(['coresmith-app-shop-fpm'], null, '/var/run/php/coresmith-app-shop-fpm.sock'))->toBe("unit coresmith-app-shop-fpm\nsocket /var/run/php/coresmith-app-shop-fpm.sock\n");
});

test('arming installs the helper and writes the arm file in one command', function () {
    $transport = new FakeSSHTransport;
    $waker = new WakeOnVisit;

    $waker->arm(wakeOnVisitConnection($transport), wakeOnVisitApp(), ['coresmith-app-shop-web'], 8000, null);

    expect($transport->commands())->toHaveCount(1)
        ->and($transport->commands()[0])->toStartWith('bash -c ')
        ->toContain(escapeshellarg(base64_encode(WakeOnVisit::SCRIPT)))
        ->toContain(escapeshellarg(base64_encode($waker->socketUnit())))
        ->toContain(escapeshellarg(base64_encode($waker->serviceUnit())))
        ->toContain(" 'shop' ")
        ->toEndWith(escapeshellarg(base64_encode("unit coresmith-app-shop-web\nport 8000\n")));
});

test('a server that refuses the helper leaves the app unarmed', function () {
    $transport = (new FakeSSHTransport)->respondTo('coresmith-wake', "systemd: group caddy not found\n", 1);

    expect(fn() => (new WakeOnVisit)->arm(wakeOnVisitConnection($transport), wakeOnVisitApp(), ['coresmith-app-shop-web'], 8000, null))
        ->toThrow(SSHCommandFailedException::class);
});

test('the arm files sit outside the folder the cron wrapper can leave private, so Caddy can always see them', function () {
    expect(WakeOnVisit::DIRECTORY)->toBe('/var/lib/coresmith-wake')
        ->and(str_starts_with(WakeOnVisit::DIRECTORY . '/', dirname(CrontabBuilder::RECORDS) . '/'))->toBeFalse();
});

test('disarming removes the arm file', function () {
    $transport = new FakeSSHTransport;

    (new WakeOnVisit)->disarm(wakeOnVisitConnection($transport), wakeOnVisitApp());

    expect($transport->commands())->toBe(["rm -f '/var/lib/coresmith-wake/shop'"])
        ->and(WakeOnVisit::path(wakeOnVisitApp()))->toBe('/var/lib/coresmith-wake/shop');
});

function wakeOnVisitInstall(string $slug = 'shop', string $file = "unit coresmith-app-shop-web\nport 8000\n"): ProcessResult
{
    $root = test()->root;
    $waker = new WakeOnVisit;
    $script = str_replace(['/usr/local/libexec/coresmith', '/etc/systemd/system', '/var/lib/coresmith-wake'], ["{$root}/libexec", "{$root}/units", "{$root}/armed"], WakeOnVisit::INSTALL);

    return Process::env(['PATH' => "{$root}/bin:" . getenv('PATH')])->timeout(30)->run(['bash', '-c', $script, 'coresmith-wake', base64_encode(WakeOnVisit::SCRIPT), base64_encode($waker->socketUnit()), base64_encode($waker->serviceUnit()), $slug, base64_encode($file)]);
}

function wakeOnVisitCalls(): string
{
    $log = test()->root . '/systemctl';
    $calls = is_file($log) ? (string) file_get_contents($log) : '';
    @unlink($log);

    return $calls;
}

describe('the installer', function () {
    beforeEach(function () {
        $this->root = sys_get_temp_dir() . '/wake-install-' . Str::lower(Str::random(8));
        mkdir("{$this->root}/bin", 0o700, true);
        mkdir("{$this->root}/units", 0o700, true);
        file_put_contents("{$this->root}/bin/systemctl", "#!/bin/bash\necho \"\$*\" >> {$this->root}/systemctl\n[ \"\$1\" != is-active ] || [ -e {$this->root}/active ]\n");
        chmod("{$this->root}/bin/systemctl", 0o755);
    });

    afterEach(fn() => Process::run(['rm', '-rf', $this->root]));

    test('it writes each file once, reloads systemd only on a change and restarts a stopped socket', function () {
        touch("{$this->root}/active");
        $first = wakeOnVisitInstall();
        $installed = wakeOnVisitCalls();
        wakeOnVisitInstall();
        $unchanged = wakeOnVisitCalls();
        unlink("{$this->root}/active");
        wakeOnVisitInstall();
        $stopped = wakeOnVisitCalls();

        expect($first->successful())->toBeTrue()
            ->and($installed)->toBe("daemon-reload\nenable --quiet --now coresmith-wake.socket\nis-active --quiet coresmith-wake.socket\n")
            ->and($unchanged)->toBe("enable --quiet --now coresmith-wake.socket\nis-active --quiet coresmith-wake.socket\n")
            ->and($stopped)->toBe("enable --quiet --now coresmith-wake.socket\nis-active --quiet coresmith-wake.socket\nreset-failed coresmith-wake.socket\nrestart coresmith-wake.socket\n")
            ->and(file_get_contents("{$this->root}/libexec/wake-app"))->toBe(WakeOnVisit::SCRIPT)
            ->and(decoct(fileperms("{$this->root}/libexec/wake-app") & 0o777))->toBe('755')
            ->and(file_get_contents("{$this->root}/units/coresmith-wake.socket"))->toBe((new WakeOnVisit)->socketUnit())
            ->and(file_get_contents("{$this->root}/units/coresmith-wake@.service"))->toBe((new WakeOnVisit)->serviceUnit())
            ->and(file_get_contents("{$this->root}/armed/shop"))->toBe("unit coresmith-app-shop-web\nport 8000\n")
            ->and(decoct(fileperms("{$this->root}/armed/shop") & 0o777))->toBe('644')
            ->and(glob("{$this->root}/{libexec,units,armed}/*.next", GLOB_BRACE))->toBe([]);
    });

    test('it restarts a socket it already had when the socket unit changes, so new settings take effect', function () {
        touch("{$this->root}/active");
        wakeOnVisitInstall();
        wakeOnVisitCalls();
        $script = str_replace(['/usr/local/libexec/coresmith', '/etc/systemd/system', '/var/lib/coresmith-wake'], ["{$this->root}/libexec", "{$this->root}/units", "{$this->root}/armed"], WakeOnVisit::INSTALL);
        $changed = str_replace('MaxConnections=64', 'MaxConnections=32', (new WakeOnVisit)->socketUnit());
        Process::env(['PATH' => "{$this->root}/bin:" . getenv('PATH')])->run(['bash', '-c', $script, 'coresmith-wake', base64_encode(WakeOnVisit::SCRIPT), base64_encode($changed), base64_encode((new WakeOnVisit)->serviceUnit()), 'shop', base64_encode("unit coresmith-app-shop-web\n")])->throw();

        expect(wakeOnVisitCalls())->toBe("daemon-reload\nenable --quiet --now coresmith-wake.socket\nreset-failed coresmith-wake.socket\nrestart coresmith-wake.socket\n")
            ->and(file_get_contents("{$this->root}/units/coresmith-wake.socket"))->toContain('MaxConnections=32');
    });

    test('it refuses a name that is not a slug', function () {
        touch("{$this->root}/active");

        expect(wakeOnVisitInstall('../shop')->successful())->toBeFalse()
            ->and(glob("{$this->root}/armed/*"))->toBe([]);
    });
});
