<?php

declare(strict_types=1);

use App\Services\Database\History\PostgresHistory;
use App\Services\Database\Replica\PostgresReplicaScripts;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/replica-copy-' . Str::lower(Str::random(8));
    File::ensureDirectoryExists("{$this->root}/bin");
    File::ensureDirectoryExists("{$this->root}/work");
    File::ensureDirectoryExists("{$this->root}/lib");
    File::ensureDirectoryExists("{$this->root}/etc");
    File::put("{$this->root}/least", "max_connections = '100'\n");
    $this->copies = true;
    $this->clusters = [];
    $this->databases = 0;
});

afterEach(fn() => File::deleteDirectory($this->root));

function replicaCluster(int $version, string $holds, bool $standby = false, string $status = 'online'): string
{
    $test = test();
    $data = "{$test->root}/lib/{$version}/main";
    File::ensureDirectoryExists($data);
    File::ensureDirectoryExists("{$test->root}/etc/{$version}/main");
    File::put("{$data}/PG_VERSION", "{$version}\n");
    File::put("{$data}/holds", $holds);
    !$standby || File::put("{$data}/standby.signal", '');
    $test->clusters = [$version => $status] + $test->clusters;

    return $data;
}

function replicaBash(string $script, string ...$arguments): ProcessResult
{
    $test = test();
    $root = $test->root;
    $listed = implode("\n", array_map(fn(int $version, string $status): string => "{$version} main 5432 {$status} postgres", array_keys($test->clusters), $test->clusters));
    $stubs = [
        'pg_lsclusters' => "cat <<'LIST'\n{$listed}\nLIST",
        'pg_dropcluster' => "echo \"drops \$2\" >> {$root}/said; rm -rf \"{$root}/lib/\$2\" \"{$root}/etc/\$2\"",
        'pg_createcluster' => "mkdir -p \"{$root}/lib/\$1/main\" \"{$root}/etc/\$1/main\"",
        'pg_conftool' => 'exit 0',
        'systemctl' => "echo \"\$*\" >> {$root}/said; [ \"\$1\" != is-failed ]",
        'runuser' => 'shift 3; while [ "$1" != "${1#*=}" ] || [ "$1" = env ]; do shift; done; exec "$@"',
        'sudo' => 'shift 2; while [ "$1" != "${1#*=}" ] || [ "$1" = env ]; do shift; done; exec "$@"',
        'psql' => "case \"\$*\" in *'SELECT (SELECT count'*) echo {$test->databases} ;; *) echo 1 ;; esac",
        'install' => 'for last; do :; done; case " $* " in *" -d "*) shift; while [ $# -gt 0 ]; do case "$1" in -o | -g | -m) shift 2 ;; *) mkdir -p "$1"; shift ;; esac; done ;; *) : > "$last" ;; esac',
        'chown' => 'exit 0',
        'sync' => 'exit 0',
        'sleep' => 'exit 0',
    ];
    $test->copies || $stubs['mv'] = 'exit 1';

    foreach ($stubs as $name => $body) {
        File::put("{$root}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        File::chmod("{$root}/bin/{$name}", 0o755);
    }

    $script = str_replace(
        ['/var/lib/postgresql', '/etc/postgresql', '/var/coresmith/replica', 'bins() { echo "/usr/lib/postgresql/$1/bin"; }'],
        ["{$root}/lib", "{$root}/etc", "{$root}/work", "bins() { echo \"{$root}/bin\"; }"],
        PostgresReplicaScripts::START . PostgresReplicaScripts::DEBIAN . $script,
    );

    return Process::env(['PATH' => "{$root}/bin:" . getenv('PATH')])->timeout(30)->run(['bash', '-c', $script, 'replica', ...$arguments]);
}

function replicaCopies(bool $works): void
{
    $root = test()->root;
    File::put("{$root}/bin/pg_basebackup", "#!/bin/bash\nwhile [ \$# -gt 0 ]; do [ \"\$1\" != -D ] || to=\$2; shift; done\n" . ($works ? 'echo new > "$to/holds"; echo 18 > "$to/PG_VERSION"' : "echo half > \"\$to/holds\"; echo 'pg_basebackup: error: connection lost' >&2; exit 1") . "\n");
    File::chmod("{$root}/bin/pg_basebackup", 0o755);
}

function replicaCopy(bool $aside = false, bool $tight = false): string
{
    $root = test()->root;
    replicaBash(PostgresReplicaScripts::COPY, '18', '10.206.0.1', "{$root}/least", $aside ? '1' : '0', $tight ? '1' : '0');

    return trim(File::get("{$root}/work/said"));
}

test('a copy that breaks off leaves the one before it in place, and starts it again', function () {
    $data = replicaCluster(18, 'old', standby: true);
    File::put("{$this->root}/work/ours", "18\n");
    replicaCopies(false);

    expect(replicaCopy())->toBe('failed kept pg_basebackup: error: connection lost')
        ->and(File::get("{$data}/holds"))->toBe('old')
        ->and(File::exists("{$data}.next"))->toBeFalse()
        ->and(File::get("{$this->root}/said"))->toEndWith("start postgresql@18-main\n");

    replicaCopies(true);
    expect(replicaCopy())->toStartWith('done ')->and(trim(File::get("{$data}/holds")))->toBe('new')
        ->and(File::exists("{$data}/standby.signal"))->toBeTrue();
});

test('where both do not fit, the old copy goes first', function () {
    $data = replicaCluster(18, 'old', standby: true);
    File::put("{$this->root}/work/ours", "18\n");
    replicaCopies(false);

    expect(replicaCopy(tight: true))->toBe('failed pg_basebackup: error: connection lost')->and(File::exists($data))->toBeFalse();

    $this->clusters = [18 => 'down'];
    expect(replicaBash(PostgresReplicaScripts::CLEAR, '18')->exitCode())->toBe(0);
    replicaCopies(true);
    expect(replicaCopy())->toStartWith('done ');
});

test('data from before a switch is set aside, and nothing is deleted if that fails', function () {
    $data = replicaCluster(18, 'before the switch', status: 'down');
    $kept = fn(): array => glob("{$data}.coresmith-*") ?: [];
    replicaCopies(false);
    expect(replicaCopy(aside: true))->toBe('failed pg_basebackup: error: connection lost')->and(File::get("{$data}/holds"))->toBe('before the switch')->and($kept())->toBe([]);

    replicaCopies(true);
    $this->copies = false;
    expect(replicaCopy(aside: true))->toBe("failed the data from before the switch couldn't be set aside")->and(File::get("{$data}/holds"))->toBe('before the switch');

    $this->copies = true;
    File::delete("{$this->root}/bin/mv");
    expect(replicaCopy(aside: true))->toStartWith('done ')
        ->and(File::get($kept()[0] . '/holds'))->toBe('before the switch')
        ->and(trim(File::get("{$data}/holds")))->toBe('new')
        ->and(File::get("{$this->root}/work/ours"))->toBe("18\n");
});

test('a copy on a new version replaces the old version only once it is there', function () {
    $old = replicaCluster(17, 'old', standby: true);
    File::put("{$this->root}/work/ours", "17\n");
    expect(replicaBash(PostgresReplicaScripts::CLEAR, '18')->exitCode())->toBe(0);
    replicaCopies(false);

    expect(replicaCopy())->toBe('failed kept pg_basebackup: error: connection lost')->and(File::get("{$old}/holds"))->toBe('old')->and(File::get("{$this->root}/said"))->toEndWith("start postgresql@17-main\n");

    replicaCopies(true);
    expect(replicaCopy())->toStartWith('done ')->and(File::exists($old))->toBeFalse()->and(File::get("{$this->root}/work/ours"))->toBe("18\n");
});

test('the empty PostgreSQL a package brings along makes room for the copy', function () {
    replicaCluster(18, 'empty');
    replicaCopies(true);

    expect(replicaCopy())->toStartWith('done ')->and(trim(File::get("{$this->root}/lib/18/main/holds")))->toBe('new');
});

test('databases Coresmith did not put there are never touched', function (int $databases, string $status, bool $clear) {
    $data = replicaCluster(18, 'precious', status: $status);
    $this->databases = $databases;
    replicaCopies(true);

    $cleared = replicaBash(PostgresReplicaScripts::CLEAR, '18');
    expect($cleared->exitCode())->toBe($clear ? 0 : 3);

    if (!$clear) {
        expect($cleared->output())->toContain('coresmith-replica: taken 18')
            ->and(replicaCopy())->toContain('holds databases by now')
            ->and(File::get("{$data}/holds"))->toBe('precious');
    }
})->with([
    'it holds a database' => [1, 'online', false],
    'it is stopped, so nobody can tell' => [0, 'down', false],
    'it is empty' => [0, 'online', true],
]);

test('a replica of a server that goes back in time is ready to keep its changes the moment it takes over', function (bool $history, string $mode) {
    replicaCluster(18, 'old', standby: true);
    File::put("{$this->root}/work/ours", "18\n");
    $history && File::put("{$this->root}/work/archive", PostgresHistory::archiveLines());
    replicaCopies(true);

    expect(replicaCopy())->toStartWith('done ');
    $settings = File::get("{$this->root}/lib/18/main/postgresql.auto.conf");

    expect(Str::afterLast($settings, 'archive_mode'))->toStartWith(" = '{$mode}'")
        ->and(Str::afterLast($settings, 'archive_command'))->toStartWith($history ? " = '/usr/local/bin/coresmith-keep-log" : " = '/bin/true'");
})->with(['with history' => [true, 'on'], 'without' => [false, 'off']]);

test('a server that follows again after a switch keeps the same readiness', function (bool $history, string $mode) {
    $data = replicaCluster(18, 'old');
    File::put("{$data}/postgresql.auto.conf", "max_connections = '100'\n");
    $history && File::put("{$this->root}/work/archive", PostgresHistory::archiveLines());

    replicaBash(PostgresReplicaScripts::FOLLOW, '18', '10.206.0.1');
    $settings = File::get("{$data}/postgresql.auto.conf");

    expect($settings)->toContain("primary_slot_name = 'coresmith_replica'")
        ->and(Str::afterLast($settings, 'archive_mode'))->toStartWith(" = '{$mode}'")
        ->and(Str::afterLast($settings, 'archive_command'))->toStartWith($history ? " = '/usr/local/bin/coresmith-keep-log" : " = '/bin/true'");
})->with(['with history' => [true, 'on'], 'without' => [false, 'off']]);

test('turning history on or off reaches a replica at its next start, and leaves a live server alone', function (bool $standby, bool $history, ?string $mode) {
    $data = replicaCluster(18, 'old', standby: $standby);
    File::put("{$data}/postgresql.auto.conf", "max_connections = '100'\n");
    $history && File::put("{$this->root}/work/archive", PostgresHistory::archiveLines());

    replicaBash(PostgresReplicaScripts::READY, '18');
    replicaBash(PostgresReplicaScripts::READY, '18');
    $settings = File::get("{$data}/postgresql.auto.conf");

    $mode === null ? expect($settings)->not->toContain('archive_mode') : expect(Str::afterLast($settings, 'archive_mode'))->toStartWith(" = '{$mode}'")->and(substr_count($settings, 'archive_mode'))->toBe(1)
        ->and(Str::afterLast($settings, 'archive_command'))->toStartWith($history ? " = '/usr/local/bin/coresmith-keep-log" : " = '/bin/true'");
})->with([
    'a replica, history on' => [true, true, 'on'],
    'a replica, history off' => [true, false, 'off'],
    'the live server' => [false, true, null],
]);
