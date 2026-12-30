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

const SELINUX_TMP_OLD_BUILD = 'coresmith-build-shop-20261229-090000.service';

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/selinux-tmp-' . Str::lower(Str::random(8));

    foreach (['bin', 'tmp', 'vartmp', 'elsewhere'] as $folder) {
        mkdir("{$this->root}/{$folder}", 0o700, true);
    }

    $states = [
        'coresmith-build-shop-20261230-120000.service' => 'active',
        'coresmith-app-shop-web.service' => 'activating',
        'coresmith-app-shop-worker.service' => 'deactivating',
        'coresmith-migrate-shop-20261229-090000.service' => 'failed',
    ];
    $cases = implode("\n", array_map(fn(string $unit, string $state): string => "    {$unit}) echo {$state} ;;", array_keys($states), $states));
    $log = "echo \"\$(basename \"\$0\") \$*\" >> {$this->root}/calls";

    $stubs = [
        'getenforce' => "cat {$this->root}/mode 2>/dev/null || echo Enforcing",
        'semodule' => "{$log}\nif [ \"\$1\" = -l ]; then [ ! -e {$this->root}/loaded ] || echo coresmith_tmp; exit 0; fi\n[ ! -e {$this->root}/refuse ] && touch {$this->root}/loaded",
        'flock' => "{$log}\n[ ! -e {$this->root}/busy ] || exit 1\n[ ! -e {$this->root}/beaten ] || { install -d {$this->root}/etc && printf '%s\\n' " . implode(' ', array_map(escapeshellarg(...), Selinux::CLEAR_TMP_RULES)) . " > {$this->root}/etc/coresmith_tmp.cil && touch {$this->root}/loaded; }",
        'systemctl' => "{$log}\ncase \$2 in\n{$cases}\n    *) echo inactive; exit 3 ;;\nesac",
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
        [dirname(Selinux::CLEAR_TMP_FILE), Selinux::CLEAR_TMP_LOCK, '/var/tmp/systemd-private-', '/tmp/systemd-private-'],
        ["{$root}/etc", "{$root}/lock", "{$root}/vartmp/systemd-private-", "{$root}/tmp/systemd-private-"],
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

function selinuxTmpLeftovers(): array
{
    $folder = test()->root . '/etc';

    return is_dir($folder) ? array_values(array_diff(scandir($folder) ?: [], ['.', '..', 'coresmith_tmp.cil'])) : [];
}

test('the module lets systemd remove temporary files and nothing more', function () {
    expect(Selinux::CLEAR_TMP_RULES)->toBe([
        '(allow init_t tmp_t (lnk_file (getattr unlink)))',
        '(allow init_t tmp_t (sock_file (getattr unlink)))',
        '(allow init_t tmp_t (fifo_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (lnk_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (sock_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (fifo_file (getattr unlink)))',
        '(allow init_t initrc_tmp_t (dir (getattr open read search write remove_name rmdir)))',
    ])
        ->and(Selinux::CLEAR_TMP_FILE)->toBe('/etc/coresmith/selinux/coresmith_tmp.cil')
        ->and(Selinux::letSystemdClearTmp())->toStartWith('bash -c ');
});

test('it does nothing where SELinux is off or its tools are missing', function (string $mode, ?string $missing) {
    file_put_contents("{$this->root}/mode", "{$mode}\n");
    $orphan = selinuxTmpFolder('tmp', SELINUX_TMP_OLD_BUILD);

    if ($missing !== null) {
        unlink("{$this->root}/bin/{$missing}");
    }

    expect(selinuxTmpRun()->successful())->toBeTrue()
        ->and(selinuxTmpCalls())->toBe('')
        ->and(is_dir("{$this->root}/etc"))->toBeFalse()
        ->and(is_dir($orphan))->toBeTrue();
})->with([
    'disabled' => ['Disabled', null],
    'no getenforce' => ['Enforcing', 'getenforce'],
    'no semodule' => ['Enforcing', 'semodule'],
]);

test('on its first run it installs the module and clears what stopped Coresmith units left in /tmp', function () {
    $gone = [
        selinuxTmpFolder('tmp', SELINUX_TMP_OLD_BUILD),
        selinuxTmpFolder('vartmp', SELINUX_TMP_OLD_BUILD),
        selinuxTmpFolder('tmp', 'coresmith-migrate-shop-20261229-090000.service'),
        selinuxTmpFolder('tmp', 'coresmith-blueprint-shop-20261229-090000.service'),
        selinuxTmpFolder('tmp', 'coresmith-app-blog-web.service'),
    ];
    $kept = [
        selinuxTmpFolder('tmp', 'coresmith-build-shop-20261230-120000.service'),
        selinuxTmpFolder('tmp', 'coresmith-app-shop-web.service'),
        selinuxTmpFolder('tmp', 'coresmith-app-shop-worker.service'),
        selinuxTmpFolder('tmp', 'chronyd.service'),
        selinuxTmpFolder('tmp', 'backup-coresmith-copy.service'),
    ];
    $target = selinuxTmpFolder('elsewhere', 'coresmith-build-x-20261229-090000.service');
    $link = "{$this->root}/tmp/" . basename($target);
    symlink($target, $link);

    $result = selinuxTmpRun();
    $calls = selinuxTmpCalls();

    expect($result->successful())->toBeTrue()
        ->and(file_get_contents("{$this->root}/etc/coresmith_tmp.cil"))->toBe(implode("\n", Selinux::CLEAR_TMP_RULES) . "\n")
        ->and(selinuxTmpLeftovers())->toBe([])
        ->and($calls)->toMatch('#^flock -n 9\nsemodule -i ' . preg_quote("{$this->root}/etc/", '#') . '[^\n]+/coresmith_tmp\.cil\n#')
        ->and(collect($gone)->filter(fn(string $path): bool => is_dir($path))->all())->toBe([])
        ->and(collect($kept)->reject(fn(string $path): bool => is_dir($path))->all())->toBe([])
        ->and(is_link($link))->toBeTrue()
        ->and(is_file("{$target}/tmp/node-compile-cache/v26"))->toBeTrue();
});

test('once the module is in, later runs only check it', function () {
    selinuxTmpRun();
    selinuxTmpCalls();
    $orphan = selinuxTmpFolder('tmp', SELINUX_TMP_OLD_BUILD);

    expect(selinuxTmpRun()->successful())->toBeTrue()
        ->and(selinuxTmpCalls())->toBe("semodule -l\n")
        ->and(is_dir($orphan))->toBeTrue();
});

test('a module someone removed is put back at the next run, even though its file is still there', function () {
    selinuxTmpRun();
    selinuxTmpCalls();
    unlink("{$this->root}/loaded");

    expect(selinuxTmpRun()->successful())->toBeTrue()
        ->and(selinuxTmpCalls())->toContain("\nsemodule -i ")
        ->and(is_file("{$this->root}/loaded"))->toBeTrue();
});

test('a module the server refuses leaves no file behind, so the next run tries again', function () {
    touch("{$this->root}/refuse");
    $orphan = selinuxTmpFolder('tmp', SELINUX_TMP_OLD_BUILD);

    expect(selinuxTmpRun()->successful())->toBeFalse()
        ->and(is_file("{$this->root}/etc/coresmith_tmp.cil"))->toBeFalse()
        ->and(selinuxTmpLeftovers())->toBe([])
        ->and(is_dir($orphan))->toBeTrue();
});

test('a run that finds another one installing the module leaves it to that one', function (string $marker, string $calls) {
    touch("{$this->root}/{$marker}");
    $orphan = selinuxTmpFolder('tmp', SELINUX_TMP_OLD_BUILD);

    expect(selinuxTmpRun()->successful())->toBeTrue()
        ->and(selinuxTmpCalls())->toBe($calls)
        ->and(is_dir($orphan))->toBeTrue();
})->with([
    'still installing' => ['busy', "flock -n 9\n"],
    'finished first' => ['beaten', "flock -n 9\nsemodule -l\n"],
]);

test('a new server gets the module with its folders, and one that refuses it or takes too long is still set up', function (string $outcome) {
    $transport = new FakeSSHTransport;
    $outcome === 'timed out' ? $transport->timeOutOn('coresmith_tmp') : $transport->respondTo('coresmith_tmp', '', $outcome === 'refused' ? 1 : 0);
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => 'rocky']);

    (new DirectoryStructure)->create((new SSHConnection($server, $transport))->connect());

    expect($transport->budgetFor('coresmith_tmp'))->toBe(Selinux::CLEAR_TMP_SECONDS);
})->with(['installed', 'refused', 'timed out']);
