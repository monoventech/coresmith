<?php

declare(strict_types=1);

use App\Services\Database\History\PostgresHistoryScripts;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/postgres-history-' . Str::lower(Str::random(8));
    mkdir("{$this->root}/log", 0o700, true);
    file_put_contents("{$this->root}/fetch", PostgresHistoryScripts::FETCH);
});

afterEach(fn() => Process::run(['rm', '-rf', $this->root]));

/**
 * @param  list<string>  $names
 */
function keptInBucket(array $names): void
{
    $root = test()->root;
    file_put_contents("{$root}/addresses", implode('', array_map(function (string $name) use ($root): string {
        file_put_contents("{$root}/{$name}.sent", (string) gzencode("changes {$name}"));

        return "{$name} file://{$root}/{$name}.sent\n";
    }, $names)));
}

function fetched(string $name): ProcessResult
{
    return Process::run(['bash', test()->root . '/fetch', $name, test()->root . '/got']);
}

test('a rebuild gets the piece it asks for, and hears when there are no more', function (array $names, string $next) {
    keptInBucket($names);

    foreach ($names as $name) {
        expect(fetched($name)->exitCode())->toBe(0)
            ->and(file_get_contents("{$this->root}/got"))->toBe("changes {$name}");
    }

    expect(fetched($next)->exitCode())->toBe(1)
        ->and(trim((string) file_get_contents("{$this->root}/last")))->toBe(last($names));
})->with([
    'names with a letter' => [['00000001000000000000001E', '00000001000000000000001F'], '00000001000000000000002A'],
    'names of digits only' => [['000000090000000000000020', '000000090000000000000021'], '000000090000000000000022'],
    'names of digits only, on the first line of time' => [['000000010000000000000019', '000000010000000000000020'], '000000010000000000000021'],
    'names that start like a large number' => [['000000010000000000000E20', '000000010000000000000E21'], '000000010000000000000E22'],
]);

test('a piece that does not arrive whole stops the rebuild instead of ending it early', function () {
    keptInBucket(['000000010000000000000019']);
    file_put_contents("{$this->root}/000000010000000000000019.sent", 'not zipped');
    expect(fetched('000000010000000000000019')->exitCode())->toBe(200);

    Process::run(['rm', '-f', "{$this->root}/000000010000000000000019.sent", "{$this->root}/log/000000010000000000000019.gz"]);
    expect(fetched('000000010000000000000019')->exitCode())->toBe(200);
});

/**
 * @param  array<string, string>  $tools
 */
function speaksLocale(string $name, string $known, array $tools): ProcessResult
{
    $root = test()->root;
    file_put_contents("{$root}/known", $known);
    $tools += ['locale' => "cat {$root}/known", 'apt-get' => "echo apt-get \"\$@\" >> {$root}/ran", 'dnf' => "echo dnf \"\$@\" >> {$root}/ran", 'localedef' => "echo localedef \"\$@\" >> {$root}/ran"];
    mkdir("{$root}/bin");

    foreach (array_filter($tools) as $tool => $does) {
        file_put_contents("{$root}/bin/{$tool}", "#!/bin/bash\n{$does}\n");
        chmod("{$root}/bin/{$tool}", 0o755);
    }

    foreach (['tr', 'grep', 'cat', 'sed', 'tail', 'sort', 'bash'] as $tool) {
        symlink(trim((string) shell_exec("command -v {$tool}")), "{$root}/bin/{$tool}");
    }

    return Process::env(['PATH' => "{$root}/bin"])->run(["{$root}/bin/bash", '-c', PostgresHistoryScripts::LOCALES . 'set -o pipefail; speaks "$1"; code=$?; cat "$2" 2> /dev/null; exit $code', 'locales', $name, "{$root}/ran"]);
}

test("a server learns the locale another server's data was made with", function (string $name, array $tools, string $ran) {
    $result = speaksLocale($name, "C\nC.utf8\nPOSIX\n", $tools);

    expect($result->exitCode())->toBe(0)->and(trim($result->output()))->toBe($ran);
})->with([
    'Debian and Ubuntu' => ['en_US.UTF-8', ['localedef' => 'echo localedef "$@" >> "${0%/bin/*}/ran"; echo en_US.utf8 >> "${0%/bin/*}/known"', 'apt-get' => ':'], 'localedef -i en_US -f UTF-8 en_US.UTF-8'],
    'Red Hat systems' => ['de_AT.utf8', ['apt-get' => '', 'dnf' => 'echo dnf "$@" >> "${0%/bin/*}/ran"; echo de_AT.utf8 >> "${0%/bin/*}/known"'], 'dnf install -y glibc-langpack-de'],
    'one it already has' => ['C.UTF-8', [], ''],
]);

test('a server that knows a great many locales sees the one it has just installed', function () {
    $result = speaksLocale('en_US.UTF-8', "C\nC.utf8\n" . str_repeat("zu_ZA.utf8\n", 40000), [
        'locale' => 'sort "${0%/bin/*}/known"',
        'localedef' => 'echo localedef "$@" >> "${0%/bin/*}/ran"; echo en_US.utf8 >> "${0%/bin/*}/known"',
        'apt-get' => ':',
    ]);

    expect($result->exitCode())->toBe(0)->and(trim($result->output()))->toBe('localedef -i en_US -f UTF-8 en_US.UTF-8');
});

test('a rebuild runs only with the PostgreSQL major it was asked for', function (string $version, bool $runs) {
    $check = collect(explode("\n", PostgresHistoryScripts::REBUILD))->first(fn(string $line): bool => str_contains($line, 'stop gone'));
    file_put_contents("{$this->root}/postgres", "#!/bin/bash\necho 'postgres (PostgreSQL) {$version}'\n");
    chmod("{$this->root}/postgres", 0o755);

    $result = Process::run(['bash', '-c', 'set -o pipefail; stop() { echo "@@stopped $1"; exit 1; }; bin=$1 major=16; ' . trim((string) $check) . '; echo runs', 'rebuild', $this->root]);

    expect(trim($result->output()))->toBe($runs ? 'runs' : '@@stopped gone');
})->with([
    'a minor release' => ['16.4', true],
    'a bare major' => ['16', true],
    'a packaged build' => ['16.4 (Ubuntu 16.4-1.pgdg24.04+1)', true],
    'another major' => ['17.2', false],
    'a longer number' => ['160', false],
]);

test('a locale that cannot be had is said, and a strange name never reaches a command', function (string $name) {
    $result = speaksLocale($name, "C\nC.utf8\n", ['apt-get' => '']);

    expect($result->exitCode())->not->toBe(0)->and($result->output())->toBe($name === 'en_US.UTF-8' ? "dnf install -y glibc-langpack-en\n" : '');
})->with(['en_US.UTF-8', 'en_US.UTF-8; rm -rf /', '$(id).UTF-8', 'de_DE@euro', 'cs_CZ']);

test('the locale that is missing is read from what PostgreSQL logged', function (string $logged, string $name) {
    file_put_contents("{$this->root}/said", $logged);

    expect(trim(Process::run(['bash', '-c', PostgresHistoryScripts::LOCALES . 'lacks "$1"', 'locales', "{$this->root}/said"])->output()))->toBe($name);
})->with([
    'PostgreSQL 14' => ["2026-12-17 12:00:00 UTC [412] FATAL:  database locale is incompatible with operating system\n2026-12-17 12:00:00 UTC [412] DETAIL:  The database was initialized with LC_COLLATE \"en_US.UTF-8\",  which is not recognized by setlocale().\n2026-12-17 12:00:00 UTC [412] HINT:  Recreate the database with another locale or install the missing locale.\n", 'en_US.UTF-8'],
    'a newer one' => ["FATAL:  database locale is incompatible with operating system\nDETAIL:  The database was initialized with LC_CTYPE \"de_AT.utf8\", which is not recognized by setlocale().\n", 'de_AT.utf8'],
    'something else' => ["FATAL:  the database system is starting up\n", ''],
]);

test('the last piece of the old timeline that a takeover archives is never kept, and the new timeline is', function (string $name, bool $kept) {
    $root = test()->root;
    file_put_contents("{$root}/segment", 'changes');
    file_put_contents("{$root}/keep", str_replace('~postgres', $root, PostgresHistoryScripts::KEEP));

    expect(Process::run(['bash', "{$root}/keep", "{$root}/segment", $name, '2097152'])->exitCode())->toBe(0)
        ->and(file_exists("{$root}/coresmith-log/{$name}.gz"))->toBe($kept);
})->with([
    'the old timeline, cut off at the takeover' => ['000000010000000000000005.partial', false],
    'the new timeline' => ['000000020000000000000005', true],
    'what the new timeline came from' => ['00000002.history', true],
]);
