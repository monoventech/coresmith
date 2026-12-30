<?php

declare(strict_types=1);

use App\Models\Server;
use App\Services\Server\DirectoryStructure;
use App\Services\Server\Selinux;
use App\Services\SSH\SSHConnection;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Support\FakeSSHTransport;

const SELINUX_TMP_RUNNING = 'coresmith-build-shop-20261230-120000.service';

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/selinux-tmp-' . Str::lower(Str::random(8));

    foreach (['bin', 'etc', 'tmp', 'vartmp'] as $folder) {
        mkdir("{$this->root}/{$folder}", 0o700, true);
    }

    $stubs = [
        'semodule' => "echo \"semodule \$*\" >> {$this->root}/calls\nif [ \"\$1\" = -l ]; then [ ! -e {$this->root}/loaded ] || echo coresmith_tmp; exit 0; fi\n[ ! -e {$this->root}/refuse ] && touch {$this->root}/loaded",
        'systemctl' => "echo \"systemctl \$*\" >> {$this->root}/calls\n[ \"\$*\" = 'is-active --quiet " . SELINUX_TMP_RUNNING . "' ]",
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents("{$this->root}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$this->root}/bin/{$name}", 0o755);
    }
});

afterEach(fn() => Process::run(['rm', '-rf', $this->root]));

function selinuxTmpRun(): ProcessResult
{
    $root = test()->root;
    $script = str_replace(
        [dirname(Selinux::CLEAR_TMP_FILE), '/var/tmp/systemd-private-', '/tmp/systemd-private-'],
        ["{$root}/etc", "{$root}/vartmp/systemd-private-", "{$root}/tmp/systemd-private-"],
        Selinux::letSystemdClearTmp(),
    );

    return Process::env(['PATH' => "{$root}/bin:" . getenv('PATH')])->timeout(30)->run(['bash', '-c', $script]);
}

function selinuxTmpFolder(string $where, string $unit): string
{
    $path = test()->root . "/{$where}/systemd-private-4f2a0f8b732e4982a59989d34095b809-{$unit}-j9j5Zf";
    mkdir("{$path}/tmp/node-compile-cache", 0o700, true);
    file_put_contents("{$path}/tmp/node-compile-cache/v26", 'cache');

    return $path;
}

function selinuxTmpCalls(): string
{
    $log = test()->root . '/calls';
    $calls = is_file($log) ? (string) file_get_contents($log) : '';
    @unlink($log);

    return $calls;
}

test('the module lets systemd remove temporary files and nothing more', function () {
    expect(Selinux::CLEAR_TMP_RULES)->toBe([
        '(allow init_t tmp_t (lnk_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (lnk_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (dir (getattr open read search write remove_name rmdir)))',
    ])
        ->and(Selinux::CLEAR_TMP_FILE)->toBe('/etc/coresmith/selinux/coresmith_tmp.cil');
});

test('it only runs where SELinux is on', function () {
    expect(Selinux::whereOn(Selinux::letSystemdClearTmp()))->toStartWith('if command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" != Disabled ]; then')
        ->toContain('semodule -i');
});

test('on its first run it installs the module and clears the build folders no running build owns', function () {
    $orphan = selinuxTmpFolder('tmp', 'coresmith-build-shop-20261229-090000.service');
    $orphanTwin = selinuxTmpFolder('vartmp', 'coresmith-build-shop-20261229-090000.service');
    $running = selinuxTmpFolder('tmp', SELINUX_TMP_RUNNING);
    $app = selinuxTmpFolder('tmp', 'coresmith-app-shop-web.service');
    $other = selinuxTmpFolder('tmp', 'chronyd.service');

    $result = selinuxTmpRun();

    expect($result->successful())->toBeTrue()
        ->and(file_get_contents("{$this->root}/etc/coresmith_tmp.cil"))->toBe(implode("\n", Selinux::CLEAR_TMP_RULES) . "\n")
        ->and(selinuxTmpCalls())->toContain("semodule -i {$this->root}/etc/coresmith_tmp.cil\n")
        ->and(is_dir($orphan))->toBeFalse()
        ->and(is_dir($orphanTwin))->toBeFalse()
        ->and(is_dir($running))->toBeTrue()
        ->and(is_dir($app))->toBeTrue()
        ->and(is_dir($other))->toBeTrue();
});

test('once the module is in, later runs change nothing', function () {
    selinuxTmpRun();
    selinuxTmpCalls();
    $orphan = selinuxTmpFolder('tmp', 'coresmith-build-shop-20261229-090000.service');

    expect(selinuxTmpRun()->successful())->toBeTrue()
        ->and(selinuxTmpCalls())->toBe("semodule -l\n")
        ->and(is_dir($orphan))->toBeTrue();
});

test('a module someone removed is put back at the next run, even though its file is still there', function () {
    selinuxTmpRun();
    selinuxTmpCalls();
    unlink("{$this->root}/loaded");

    expect(selinuxTmpRun()->successful())->toBeTrue()
        ->and(selinuxTmpCalls())->toContain("semodule -i {$this->root}/etc/coresmith_tmp.cil\n")
        ->and(is_file("{$this->root}/loaded"))->toBeTrue();
});

test('a module the server refuses leaves nothing behind, so the next deploy tries again', function () {
    touch("{$this->root}/refuse");
    $orphan = selinuxTmpFolder('tmp', 'coresmith-build-shop-20261229-090000.service');

    expect(selinuxTmpRun()->successful())->toBeFalse()
        ->and(is_file("{$this->root}/etc/coresmith_tmp.cil"))->toBeFalse()
        ->and(is_dir($orphan))->toBeTrue();
});

test('a new server gets the module with its folders, and a server that refuses it is still set up', function (int $exit) {
    $transport = (new FakeSSHTransport)->respondTo('coresmith_tmp', '', $exit);
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'rocky']);

    (new DirectoryStructure)->create((new SSHConnection($server, $transport))->connect());

    expect(collect($transport->commands())->contains(fn(string $command): bool => str_contains($command, 'coresmith_tmp.cil') && str_contains($command, 'getenforce')))->toBeTrue();
})->with(['installed' => [0], 'refused' => [1]]);
