<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Models\Server;
use App\Services\Database\EngineTuner;
use App\Services\Database\PostgresRedHat;
use App\Services\Database\PostgresUpgrade;
use App\Services\SSH\SSHConnection;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Support\FakeSSHTransport;

const RED_HAT_STAND_INS = [
    'sudo' => 'shift 2; exec "$@"',
    'flock' => '[ ! -e "$ROOT/locked" ]',
    'sleep' => 'exit 0',
    'install' => 'for last; do :; done; mkdir -p "$last"',
    'journalctl' => 'echo "FATAL: the new one broke"',
    'rpm' => 'echo -n postgresql17-server',
    'pg_isready' => '[ -s "$ROOT/live" ]',
    'dnf' => 'echo "dnf $*" >> "$ROOT/said"; case "$*" in *postgresql18*) rm -rf "$ROOT/usr/pgsql-18" ;; esac',
    'psql' => <<<'BASH'
        [ -s "$ROOT/live" ] || { echo 'psql: error: no server' >&2; exit 2; }
        major=$(cat "$ROOT/live")
        data="$ROOT/pgsql/$major/data"; [ "$major" != 13 ] || data="$ROOT/pgsql/data"
        case "$*" in
            *"current_setting('data_directory')"*) echo "$major 5432 $data" ;;
            *"WHERE current_setting('port')"*) echo "$major" ;;
            *server_version*) echo "$major.7" ;;
        esac
        BASH,
    'systemctl' => <<<'BASH'
        echo "$*" >> "$ROOT/said"
        verb=$1 one=${!#}
        major=${one#postgresql-}
        [ "$one" != postgresql ] || major=13
        [ "$one" != postgresql ] || [ ! -L "$ROOT/systemd/postgresql.service" ] || major=$(readlink "$ROOT/systemd/postgresql.service" | sed -E 's/.*-([0-9]+)\.service/\1/')
        case "$verb" in
            mask) touch "$ROOT/masked/$one" ;;
            unmask) rm -f "$ROOT/masked/$one" ;;
            stop) [ "$(cat "$ROOT/live")" != "$major" ] || : > "$ROOT/live" ;;
            start) [ ! -e "$ROOT/masked/$one" ] || exit 1; [ -s "$ROOT/live" ] || [ -e "$ROOT/broken-$major" ] || echo "$major" > "$ROOT/live" ;;
            enable) touch "$ROOT/systemd/multi-user.target.wants/$one.service" ;;
        esac
        BASH,
];

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/red-hat-' . Str::lower(Str::random(8));

    foreach (['bin', 'masked', 'repos', 'locks', 'systemd/multi-user.target.wants', 'usr/pgsql-18/bin', 'pgsql/data', 'pgsql/18/data'] as $folder) {
        mkdir("{$this->root}/{$folder}", 0o755, true);
    }

    foreach (RED_HAT_STAND_INS as $name => $body) {
        file_put_contents("{$this->root}/bin/{$name}", "#!/bin/bash\nROOT={$this->root}\n{$body}\n");
        chmod("{$this->root}/bin/{$name}", 0o755);
    }

    file_put_contents("{$this->root}/usr/pgsql-18/bin/postgres", '');
    chmod("{$this->root}/usr/pgsql-18/bin/postgres", 0o755);
    file_put_contents("{$this->root}/pgsql/data/PG_VERSION", "13\n");
    file_put_contents("{$this->root}/pgsql/18/data/PG_VERSION", "18\n");
    touch("{$this->root}/pgsql/18/coresmith");
});

afterEach(fn() => Process::run(['rm', '-rf', $this->root]));

function redHatLive(int $major): void
{
    $root = test()->root;
    file_put_contents("{$root}/live", "{$major}\n");
    $major === 13 || symlink("/usr/lib/systemd/system/postgresql-{$major}.service", "{$root}/systemd/postgresql.service");
    touch("{$root}/systemd/multi-user.target.wants/postgresql" . ($major === 13 ? '' : "-{$major}") . '.service');
}

function redHatRun(Closure $act): ProcessResult
{
    $root = test()->root;
    $transport = new FakeSSHTransport;
    $server = Server::factory()->active()->create(['name' => 'db-01', 'os_name' => 'rocky', 'os_version' => '9.8']);
    rescue(fn() => $act((new SSHConnection($server, $transport))->connect()), report: false);
    $command = str_replace(
        ['/var/lib/pgsql', '/usr/pgsql-', '/etc/systemd/system', '/etc/coresmith-postgresql', '/usr/bin/pg_isready', '/usr/bin/psql', '/etc/yum.repos.d', '/var/coresmith/backups'],
        ["{$root}/pgsql", "{$root}/usr/pgsql-", "{$root}/systemd", "{$root}/coresmith", "{$root}/bin/pg_isready", "{$root}/bin/psql", "{$root}/repos", "{$root}/locks"],
        collect($transport->commands())->last(),
    );

    return Process::env(['PATH' => "{$root}/bin:" . getenv('PATH')])->timeout(30)->run(['bash', '-c', $command]);
}

test("a version's data is only deleted once PostgreSQL says that another version runs", function (?int $live, int $forget, string $says, bool $left) {
    $live === null ? file_put_contents("{$this->root}/live", '') : redHatLive($live);
    $result = redHatRun(fn(SSHConnection $ssh) => app(PostgresUpgrade::class)->forget($ssh, $forget));

    expect($result->successful())->toBe($says === '')
        ->and($result->output())->toContain($says)
        ->and(is_file($this->root . '/pgsql/' . ($forget === 13 ? '' : "{$forget}/") . 'data/PG_VERSION'))->toBe($left);
})->with([
    'the old one, while 18 runs' => [18, 13, '', false],
    '18, after going back to 13' => [13, 18, '', false],
    'the one that runs' => [13, 13, 'coresmith-upgrade: elsewhere', true],
    'nothing answers' => [null, 13, 'coresmith-upgrade: unread', true],
]);

test('only the data that belongs to that version goes', function (string $folder, string $version, bool $ours) {
    redHatLive(18);
    mkdir("{$this->root}/pgsql/16/data", 0o755, true);
    file_put_contents("{$this->root}/pgsql/16/data/PG_VERSION", "16\n");
    $ours && touch("{$this->root}/pgsql/16/coresmith");
    file_put_contents("{$this->root}/{$folder}/PG_VERSION", "{$version}\n");

    expect(redHatRun(fn(SSHConnection $ssh) => app(PostgresUpgrade::class)->forget($ssh, 16))->successful())->toBeTrue()
        ->and(is_file("{$this->root}/{$folder}/PG_VERSION"))->toBeTrue()
        ->and(is_file("{$this->root}/pgsql/data/PG_VERSION"))->toBeTrue();
})->with([
    'a 16 that someone else installed' => ['pgsql/16/data', '16', false],
    'a folder that holds another version by now' => ['pgsql/16/data', '17', true],
]);

test("with the system's version gone, its package goes too, and what runs keeps its name", function () {
    redHatLive(18);
    $result = redHatRun(fn(SSHConnection $ssh) => app(PostgresUpgrade::class)->forget($ssh, 13));

    expect($result->successful())->toBeTrue()
        ->and(file_get_contents("{$this->root}/said"))->toContain("daemon-reload\ndnf remove -y --noautoremove postgresql17-server\n")
        ->and(readlink("{$this->root}/systemd/postgresql.service"))->toBe('/usr/lib/systemd/system/postgresql-18.service')
        ->and(file_get_contents("{$this->root}/live"))->toBe("18\n");
});

test('going back counts only once the version that was asked for answers from its own data', function (bool $broken, string $says, string $live, string $starts) {
    redHatLive(18);
    $broken && touch("{$this->root}/broken-13");
    $result = redHatRun(fn(SSHConnection $ssh) => app(PostgresUpgrade::class)->goBack($ssh, 18, 13));

    expect($result->output())->toContain($says)
        ->and(trim((string) file_get_contents("{$this->root}/live")))->toBe($live)
        ->and(array_map(basename(...), glob("{$this->root}/systemd/multi-user.target.wants/*")))->toBe([$starts])
        ->and(glob("{$this->root}/masked/*"))->toBe([]);
})->with([
    '13 starts' => [false, 'coresmith-upgrade: done 13.7', '13', 'postgresql.service'],
    '13 is broken' => [true, 'coresmith-upgrade: refused FATAL: the new one broke', '18', 'postgresql-18.service'],
]);

test('a version that something else holds the port of never counts as started', function () {
    redHatLive(13);
    $script = "set -u\nsay() { echo \"\$*\"; }\nask() { psql \"\$@\"; }\n" . PostgresRedHat::START . "echo 18 > '{$this->root}/live'\nbegins 13 && echo started || echo 'not started'";
    $script = str_replace(['/var/lib/pgsql', '/usr/pgsql-', '/etc/systemd/system', '/etc/coresmith-postgresql'], ["{$this->root}/pgsql", "{$this->root}/usr/pgsql-", "{$this->root}/systemd", "{$this->root}/coresmith"], $script);

    expect(trim(Process::env(['PATH' => "{$this->root}/bin:" . getenv('PATH')])->run(['bash', '-c', $script])->output()))->toBe('not started');
});

test('a first install that died halfway starts over, and a PostgreSQL of someone else is left alone', function (array $files, string $data, int $code) {
    Process::run(['rm', '-rf', "{$this->root}/pgsql/18/coresmith"]);
    array_map(fn(string $file) => touch("{$this->root}/pgsql/18/{$file}"), $files);
    file_put_contents("{$this->root}/usr/pgsql-18/bin/postgresql-18-setup", "#!/bin/bash\necho new > '{$this->root}/pgsql/18/data/PG_VERSION'\n");
    chmod("{$this->root}/usr/pgsql-18/bin/postgresql-18-setup", 0o755);
    $script = "set -u\nsay() { echo \"\$*\"; }\n" . PostgresRedHat::PLACES . PostgresRedHat::begin(18);
    $script = str_replace(['/var/lib/pgsql', '/usr/pgsql-', '/etc/systemd/system', '/etc/coresmith-postgresql', '/usr/bin/pg_isready', '/usr/bin/psql'], ["{$this->root}/pgsql", "{$this->root}/usr/pgsql-", "{$this->root}/systemd", "{$this->root}/coresmith", "{$this->root}/bin/pg_isready", "{$this->root}/bin/psql"], $script);
    $result = Process::env(['PATH' => "{$this->root}/bin:" . getenv('PATH')])->run(['bash', '-c', $script]);

    expect($result->exitCode())->toBe($code)
        ->and(trim((string) file_get_contents("{$this->root}/pgsql/18/data/PG_VERSION")))->toBe($data)
        ->and(is_file("{$this->root}/pgsql/18/coresmith"))->toBe($code === 0)
        ->and($result->output())->toContain($code === 0 ? '' : "PostgreSQL 18 is already installed here and isn't running");
})->with([
    'it died halfway' => [['coresmith-began'], 'new', 0],
    'it finished' => [['coresmith'], '18', 0],
    'it was never ours' => [[], '18', 3],
]);

test('Start waits for a version change that still runs on the server', function () {
    touch("{$this->root}/locked");
    file_put_contents("{$this->root}/live", '');
    $result = redHatRun(fn(SSHConnection $ssh) => app(EngineTuner::class)->start($ssh, DatabaseType::Postgresql));

    expect($result->exitCode())->toBe(76)->and($result->output())->toContain('coresmith-engine: busy')->and(is_file("{$this->root}/said"))->toBeFalse();
});
