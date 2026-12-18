<?php

declare(strict_types=1);

use App\Services\Database\Replica\PostgresReplicaScripts;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/replica-guard-' . Str::lower(Str::random(8));
    mkdir("{$this->root}/bin", 0o755, true);
    mkdir("{$this->root}/data/pg_wal", 0o755, true);
});

afterEach(fn() => Process::run(['rm', '-r', $this->root]));

function replicaGuard(?int $theirs, string $script = PostgresReplicaScripts::GUARD, ?int $control = 1, string $version = '17.4'): ProcessResult
{
    $root = test()->root;
    $answer = $theirs === null ? 'echo "connection refused" >&2; exit 2' : "echo '7720152722345475909|{$theirs}|0/D562570|'";
    $stubs = [
        'psql' => "echo \"\$*\" >> {$root}/asked; case \"\$*\" in --version) echo 'psql (PostgreSQL) {$version}' ;; *) {$answer} ;; esac",
        'pg_controldata' => $control === null ? 'exit 1' : "if [ \"\$LC_ALL\" = C ]; then printf 'Latest checkpoint location:           0/D257098\\nLatest checkpoint'\"'\"'s TimeLineID:       {$control}\\nLatest checkpoint'\"'\"'s PrevTimeLineID:   1\\n'; else echo 'TimeLineID des letzten Checkpoints: {$control}'; fi",
        'runuser' => 'shift 3; exec "$@"',
        'sleep' => 'exit 0',
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents("{$root}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$root}/bin/{$name}", 0o755);
    }

    file_put_contents("{$root}/guard", $script);

    return Process::env(['LC_ALL' => 'de_DE.UTF-8', 'PATH' => "{$root}/bin:" . getenv('PATH')])->timeout(20)->run(['bash', "{$root}/guard", "{$root}/bin", "{$root}/data", '10.206.0.2', '3']);
}

test('PostgreSQL stays off where another server took over, and starts everywhere else', function (?int $theirs, array $histories, bool $starts, ?int $control = 1) {
    array_map(fn(string $file) => touch("{$this->root}/data/pg_wal/{$file}"), $histories);

    expect(replicaGuard($theirs, control: $control)->exitCode())->toBe($starts ? 0 : PostgresReplicaScripts::STAY_OFF);
})->with([
    'a server whose system speaks German, with a replica that just started' => [1, [], true],
    'a server that can not read its own history' => [4, [], true, null],
    'the other one took over' => [3, ['00000002.history'], false],
    'the other one follows this one' => [2, ['00000002.history'], true],
    'this one took over last, and its checkpoint is still to come' => [2, ['00000002.history', '00000003.history'], true],
    'more than nine switches' => [10, ['00000009.history'], false],
    'ten in hexadecimal' => [9, ['0000000A.history'], true],
    'nobody answers' => [null, ['00000002.history'], true],
]);

test('a replica starts without asking, and a guard that a power cut emptied never blocks a start', function () {
    touch("{$this->root}/data/standby.signal");
    expect(replicaGuard(9)->successful())->toBeTrue()->and(is_file("{$this->root}/asked"))->toBeFalse();

    unlink("{$this->root}/data/standby.signal");
    expect(replicaGuard(9, '')->successful())->toBeTrue();
});

test('the other server has to prove itself where PostgreSQL can ask for that', function (string $version, bool $proves) {
    replicaGuard(1, version: $version);

    expect(str_contains((string) file_get_contents("{$this->root}/asked"), 'require_auth=scram-sha-256'))->toBe($proves);
})->with([['13.23', false], ['15.9', false], ['16.4', true], ['18.7', true]]);

test('only the guard itself keeps PostgreSQL off, never a guard that is missing or broken', function (?string $guard, bool $starts) {
    $units = "{$this->root}/units";
    mkdir($units);
    $functions = 'unit() { echo "postgresql@$1-main"; }; bins() { echo /bins; }; held() { echo /data; }; lasting() { mv -f "$1" "$2"; }; systemctl() { :; }; sync() { :; };';
    $script = str_replace(['/etc/systemd/system', '/usr/local/bin'], [$units, $this->root], $functions . PostgresReplicaScripts::WATCH);
    expect(Process::input(PostgresReplicaScripts::GUARD)->run(['bash', '-c', $script, 'watch', '18', '10.206.0.2'])->errorOutput())->toBe('');

    $guard === null ? unlink("{$this->root}/coresmith-replica-guard") : file_put_contents("{$this->root}/coresmith-replica-guard", $guard);
    preg_match('/^ExecCondition=\+\/bin\/bash -c "(.+)"$/m', (string) file_get_contents("{$units}/postgresql@18-main.service.d/coresmith-replica.conf"), $start);
    preg_match('/^ExecStart=\/bin\/bash -c "(.+)"$/m', (string) file_get_contents("{$units}/coresmith-replica-guard.service"), $watch);
    $run = fn(string $command): ProcessResult => Process::run(['bash', '-c', 'systemctl() { echo "$1"; }; ' . str_replace('$$', '$', $command)]);

    expect($run($start[1])->successful())->toBe($starts)->and(str_contains($run($watch[1])->output(), 'stop'))->toBe(!$starts);
})->with([
    'gone' => [null, true],
    'emptied by a power cut' => ['', true],
    'broken' => ['exit 1', true],
    'another server took over' => ['exit 77', false],
]);

test('the scripts parse', function (string $script) {
    expect(Process::input($script)->run(['bash', '-n'])->errorOutput())->toBe('');
})->with(fn(): array => array_filter((new ReflectionClass(PostgresReplicaScripts::class))->getConstants(), fn(mixed $value, string $name): bool => is_string($value) && !in_array($name, ['WORK', 'UNIT', 'SAYS'], true), ARRAY_FILTER_USE_BOTH));
