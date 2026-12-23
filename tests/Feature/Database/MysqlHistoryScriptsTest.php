<?php

declare(strict_types=1);

use App\Services\Database\History\MysqlHistoryScripts;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

const MYSQL_SCRIPT_LOG = 'coresmith-log';

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/mysql-history-' . Str::lower(Str::random(8));

    foreach (['bin', 'data', 'work', 'files', 'systemd'] as $folder) {
        mkdir("{$this->root}/{$folder}", 0o700, true);
    }
});

afterEach(fn() => Process::run(['rm', '-rf', $this->root]));

function mysqlEvent(int $type, int $at, string $body = ''): string
{
    return pack('VCVVVv', $at, $type, 1, 19 + strlen($body), 0, 0) . $body;
}

function mysqlCommit(float $at, bool $original = false, int $clock = 0): string
{
    $when = (int) round($at * 1_000_000) | ($original ? 1 << 55 : 0);

    return mysqlEvent(34, $clock === 0 ? (int) $at : $clock, str_repeat("\0", 26) . "\2" . str_repeat("\0", 15) . substr(pack('P', $when), 0, 7) . str_repeat("\0", $original ? 11 : 4));
}

function mysqlScriptLog(string $name, int $bytes, int $changed, int $began = 1_797_400_000): void
{
    $path = test()->root . "/data/{$name}";
    file_put_contents($path, "\xfebin" . pack('V', $began) . str_repeat('x', $bytes - 8));
    touch($path, $changed);
}

/**
 * @param  array<string, int>|null  $logs
 */
function mysqlScript(string $script, array $arguments, ?array $logs, string $base = MYSQL_SCRIPT_LOG, int $disk = 40, string $curl = ''): ProcessResult
{
    $root = test()->root;
    $listed = $logs === null ? 'exit 1' : 'printf ' . escapeshellarg(implode('', array_map(fn(string $name, int $size): string => "{$name}\t{$size}\tNo\n", array_keys($logs), $logs)));
    $variables = "log_bin\tON\nbinlog_format\tROW\nlog_bin_basename\t{$root}/data/{$base}\ndatadir\t{$root}/data\nversion\t10.11.6-MariaDB\n";
    $stubs = [
        'mysql' => "case \"\$*\" in *'GLOBAL VARIABLES'*) printf " . escapeshellarg($variables) . " ;; *'SHOW BINARY LOGS'*) {$listed} ;; *PURGE*) echo \"\$*\" | grep -o 'PURGE.*' >> {$root}/purged ;; *FLUSH*) echo flushed >> {$root}/flushed ;; esac",
        'systemctl' => 'echo "$*" >> ' . $root . '/systemctl; exit 3',
        'df' => "printf 'Filesystem 1K-blocks Used Available Capacity Mounted\\n/dev/vda1 100 {$disk} 60 {$disk}%% /\\n'",
        'curl' => $curl,
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents("{$root}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$root}/bin/{$name}", 0o755);
    }

    $script = str_replace(['/var/coresmith/history-mysql', '/var/lib/mysql-files', '/etc/systemd/system', '/etc/mysql/mariadb.conf.d', '/etc/my.cnf.d'], ["{$root}/work", "{$root}/files", "{$root}/systemd", "{$root}/work", "{$root}/work"], $script);

    return Process::env(['PATH' => "{$root}/bin:" . getenv('PATH')])->timeout(30)->run(['bash', '-c', $script, 'history', ...$arguments]);
}

function mysqlLook(?array $logs, string $base = MYSQL_SCRIPT_LOG, int $disk = 40, int $cut = 1000): string
{
    return mysqlScript(MysqlHistoryScripts::LOOK, ['200', (string) $cut], $logs, $base, $disk)->output();
}

function mysqlMarker(string $file, int $offset, int $piece, int $began = 1_797_400_000): void
{
    file_put_contents(test()->root . '/work/at', "{$file} {$offset} {$began} {$piece}\n");
}

test('a rebuild stops before the first commit at the moment, whatever a statement says in its text', function (array $events, int $moment, ?int $stops) {
    $parts = array_map(fn(Closure $event): string => $event(), $events);
    file_put_contents("{$this->root}/log", "\xfebin" . implode('', $parts));
    $result = Process::run(['bash', '-c', 'set -o pipefail; ' . MysqlHistoryScripts::TURN . 'turn "$@"', 'turn', "{$this->root}/log", '4', (string) $moment, (string) ($moment + 60)]);

    expect(trim($result->output()))->toBe($stops === null ? '' : (string) (4 + strlen(implode('', array_slice($parts, 0, $stops)))));
})->with([
    'between two commits' => [[fn() => mysqlEvent(15, 1000, str_repeat('f', 100)), fn() => mysqlCommit(1000.2), fn() => mysqlEvent(2, 1000, 'INSERT one'), fn() => mysqlCommit(1010.9), fn() => mysqlEvent(2, 1010, 'INSERT two')], 1010, 3],
    'a commit right at the moment stays out' => [[fn() => mysqlCommit(1009.999999), fn() => mysqlCommit(1010.0)], 1010, 1],
    'nothing after it' => [[fn() => mysqlCommit(1000.0), fn() => mysqlEvent(2, 1000, str_repeat('long ', 4000))], 1010, null],
    'a session with its clock ahead' => [[fn() => mysqlCommit(1000.0, clock: 2_000_000_000), fn() => mysqlEvent(2, 2_000_000_000, 'x'), fn() => mysqlCommit(1020.0)], 1010, 2],
    'a log copied from another server, with both times' => [[fn() => mysqlCommit(1000.0, original: true), fn() => mysqlCommit(1020.0, original: true)], 1010, 1],
    'a statement that looks like a commit inside' => [[fn() => mysqlCommit(1000.0), fn() => mysqlEvent(2, 1000, "/*\n# at 4\n#700101  0:20:00 server id 1  end_log_pos 5 \tGTID\timmediate_commit_timestamp=1500000000\n*/" . mysqlCommit(1015.0)), fn() => mysqlCommit(1030.0)], 1010, 2],
    'MariaDB, by the time of the statement' => [[fn() => mysqlEvent(162, 1000, str_repeat("\0", 19)), fn() => mysqlEvent(162, 1012, str_repeat("\0", 19))], 1010, 1],
    'MariaDB with a clock far ahead' => [[fn() => mysqlEvent(162, 2_000_000_000, str_repeat("\0", 19)), fn() => mysqlEvent(162, 1012, str_repeat("\0", 19))], 1010, 1],
]);

test('a log cut off in the middle of nothing sensible is refused', function () {
    file_put_contents("{$this->root}/log", "\xfebin" . str_repeat("\0", 64));

    expect(Process::run(['bash', '-c', 'set -o pipefail; ' . MysqlHistoryScripts::TURN . 'turn "$@"', 'turn', "{$this->root}/log", '4', '1010', '1070'])->exitCode())->toBe(3);
});

describe('on a server', function () {
    beforeEach(function () {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('These scripts use the GNU tools every server has and macOS does not.');
        }
    });

    test('what is new since the last piece is listed, with the time each log was closed', function () {
        mysqlScriptLog('coresmith-log.000004', 900, 1_797_410_000);
        mysqlScriptLog('coresmith-log.000005', 2500, 1_797_420_000, began: 2_000_000_000);
        mysqlScriptLog('coresmith-log.000006', 300, 1_797_430_000);
        mysqlMarker('coresmith-log.000004', 400, 7);

        $said = mysqlLook(['coresmith-log.000004' => 900, 'coresmith-log.000005' => 2500, 'coresmith-log.000006' => 300]);

        preg_match('/^@@now (\d+)$/m', $said, $now);
        preg_match_all('/^@@piece (.+)$/m', $said, $pieces);
        expect($pieces[1])->toBe([
            '0000000004.0000000008.000000000400-000000000900 500 1797410000',
            '0000000005.0000000009.000000000000-000000001000 1000 0',
            '0000000005.0000000010.000000001000-000000002000 1000 0',
            '0000000005.0000000011.000000002000-000000002500 500 1797420000',
            "0000000006.0000000012.000000000000-000000000300 300 {$now[1]}",
        ])->and($said)->toContain("@@waiting 5\n")->toContain('@@engine 1 0 0 1011 ')->not->toContain('@@gap');
    });

    test('the stretch after a switch starts at the file the new server began, and any other starts a new file', function (string $from, string $starts, bool $flushed) {
        mysqlScriptLog('coresmith-log.000004', 900, 1_797_410_000, began: 1_797_400_100);
        mysqlScriptLog('coresmith-log.000005', 300, 1_797_420_000, began: 1_797_400_200);

        mysqlScript(MysqlHistoryScripts::START, [$from], ['coresmith-log.000004' => 900, 'coresmith-log.000005' => 300]);

        expect(file_get_contents(test()->root . '/work/at'))->toBe("{$starts} 0 " . ($starts === 'coresmith-log.000004' ? 1_797_400_100 : 1_797_400_200) . " 0\n")
            ->and(file_exists(test()->root . '/flushed'))->toBe($flushed);
    })->with([
        'the file it began' => ['coresmith-log.000004', 'coresmith-log.000004', false],
        'a file it no longer has' => ['coresmith-log.000003', 'coresmith-log.000005', true],
        'none' => ['', 'coresmith-log.000005', true],
    ]);

    test('a list that cannot be read is not an empty one', function () {
        mysqlScriptLog('coresmith-log.000004', 900, 1_797_410_000);
        mysqlMarker('coresmith-log.000004', 400, 7);

        expect(mysqlLook(null))->toContain('@@engine 0 ')->not->toContain('@@gap')->and(file_exists("{$this->root}/work/gap"))->toBeFalse();
    });

    test('changes that are gone are a hole', function (Closure $happened, array $logs) {
        mysqlScriptLog('coresmith-log.000004', 900, 1_797_410_000);
        mysqlScriptLog('coresmith-log.000005', 300, 1_797_420_000);
        mysqlMarker('coresmith-log.000004', 400, 7);
        $happened->call($this);

        expect(mysqlLook($logs))->toContain("@@gap\n")->not->toContain('@@piece')->not->toContain('@@waiting');
    })->with([
        'its log was removed' => [fn() => null, ['coresmith-log.000005' => 300]],
        'the log began again under the same name' => [fn() => mysqlScriptLog('coresmith-log.000004', 900, 1_797_410_000, began: 1_797_499_999), ['coresmith-log.000004' => 900, 'coresmith-log.000005' => 300]],
        'it is shorter than what was sent' => [fn() => null, ['coresmith-log.000004' => 300, 'coresmith-log.000005' => 300]],
        'someone deleted the file by hand' => [fn() => unlink(test()->root . '/data/coresmith-log.000004'), ['coresmith-log.000004' => 0, 'coresmith-log.000005' => 300]],
        'nobody remembers where it was' => [fn() => unlink(test()->root . '/work/at'), ['coresmith-log.000004' => 900, 'coresmith-log.000005' => 300]],
        'the folder Coresmith works in is gone' => [fn() => Process::run(['rm', '-rf', test()->root . '/work']), ['coresmith-log.000004' => 900]],
        'more than two gigabytes wait' => [fn() => null, ['coresmith-log.000004' => 900, 'coresmith-log.000005' => 2_200_000_000]],
    ]);

    test('less may wait once the disk is nearly full, except in a log that was there before', function () {
        mysqlScriptLog('coresmith-log.000005', 300, 1_797_420_000);
        mysqlScriptLog('binlog.000005', 300, 1_797_420_000);
        mysqlMarker('coresmith-log.000005', 0, 1);

        expect(mysqlLook(['coresmith-log.000005' => 300_000_000], disk: 89, cut: 67_108_864))->not->toContain('@@gap');
        expect(mysqlLook(['coresmith-log.000005' => 300_000_000], disk: 90, cut: 67_108_864))->toContain('@@gap');

        unlink("{$this->root}/work/gap");
        mysqlMarker('binlog.000005', 0, 1);
        expect(mysqlLook(['binlog.000005' => 300_000_000], base: 'binlog', disk: 95, cut: 67_108_864))->not->toContain('@@gap')->toContain('@@waiting 5');
    });

    test("a log of Coresmith's own is purged while it waits for room, and one that was there before never is", function () {
        mysqlScriptLog('coresmith-log.000005', 300, 1_797_420_000);
        mysqlMarker('coresmith-log.000005', 0, 1);
        touch("{$this->root}/work/gap");
        mysqlLook(['coresmith-log.000004' => 900, 'coresmith-log.000005' => 300], disk: 93);
        expect(file_get_contents("{$this->root}/purged"))->toContain("PURGE BINARY LOGS TO 'coresmith-log.000005'");

        unlink("{$this->root}/purged");
        mysqlLook(['binlog.000004' => 900, 'binlog.000005' => 300], base: 'binlog', disk: 93);
        expect(file_exists("{$this->root}/purged"))->toBeFalse();
    });

    test('a log that a replica reads too is purged only once it is six hours old', function (int $age, string $purged) {
        mysqlScriptLog('coresmith-log.000003', 900, time() - 30_000);
        mysqlScriptLog('coresmith-log.000004', 900, time() - $age);
        mysqlScriptLog('coresmith-log.000005', 300, time());
        mysqlMarker('coresmith-log.000005', 0, 1);
        touch("{$this->root}/work/gap");
        touch("{$this->root}/work/zz-coresmith-replica.cnf");
        mysqlLook(['coresmith-log.000003' => 900, 'coresmith-log.000004' => 900, 'coresmith-log.000005' => 300], disk: 93);

        expect(file_get_contents("{$this->root}/purged"))->toBe("PURGE BINARY LOGS TO '{$purged}'\n");
    })->with(['last written an hour ago' => [3600, 'coresmith-log.000004'], 'last written seven hours ago' => [25_200, 'coresmith-log.000005']]);

    test('a piece that reached the bucket moves the marker on, and one that did not stops the rest', function () {
        mysqlScriptLog('coresmith-log.000004', 900, 1_797_410_000);
        mysqlMarker('coresmith-log.000004', 400, 7);
        $name = fn(int $piece, int $from, int $to): string => sprintf('%010d.%010d.%012d-%012d', 4, $piece, $from, $to);
        $names = [$name(8, 400, 600), $name(9, 600, 800), $name(10, 800, 900)];
        $config = "{$this->root}/config";
        file_put_contents($config, implode("next\n", array_map(fn(string $each): string => "upload-file = \"{$this->root}/work/send/{$each}.gz\"\n", $names)));
        $curl = "ls {$this->root}/work/send > {$this->root}/packed; echo 'put {$names[0]} 200'; echo 'put {$names[1]} 503'; echo 'put {$names[2]} 200'";

        $said = mysqlScript(MysqlHistoryScripts::SHIP, [$config], ['coresmith-log.000004' => 900], curl: $curl)->output();

        expect($said)->toContain("@@sent {$names[0]}\n")->toContain("@@refused 503\n")->not->toContain("@@sent {$names[2]}")
            ->and(file_get_contents("{$this->root}/packed"))->toContain($names[2])
            ->and(trim((string) file_get_contents("{$this->root}/work/at")))->toBe('coresmith-log.000004 600 1797400000 8')
            ->and(file_exists($config))->toBeFalse()
            ->and(glob("{$this->root}/work/send/*"))->toBe([]);
    });

    test('a list made before another upload finished is not sent again', function () {
        mysqlScriptLog('coresmith-log.000004', 900, 1_797_410_000);
        mysqlMarker('coresmith-log.000004', 600, 8);
        $stale = sprintf('%010d.%010d.%012d-%012d', 4, 8, 400, 900);
        file_put_contents("{$this->root}/config", "upload-file = \"{$this->root}/work/send/{$stale}.gz\"\n");

        $said = mysqlScript(MysqlHistoryScripts::SHIP, ["{$this->root}/config"], ['coresmith-log.000004' => 900], curl: "echo 'put {$stale} 200'")->output();

        expect($said)->toBe("@@busy\n")->and(trim((string) file_get_contents("{$this->root}/work/at")))->toBe('coresmith-log.000004 600 1797400000 8');
    });

    test("clearing up after a rebuild leaves everyone else's files alone", function () {
        foreach (['files/coresmith-back-old', 'files/coresmith-back-new', 'files/back-office', 'work/back-old', 'work/send'] as $folder) {
            mkdir("{$this->root}/{$folder}");
        }

        file_put_contents("{$this->root}/files/back-office.csv", 'mine');
        Process::run(['touch', '-d', '-5 hours', "{$this->root}/files/coresmith-back-old", "{$this->root}/files/back-office", "{$this->root}/files/back-office.csv", "{$this->root}/work/back-old", "{$this->root}/work/send"]);

        mysqlScript(MysqlHistoryScripts::SWEEP, [], null);

        expect(array_map(basename(...), glob("{$this->root}/files/*")))->toBe(['back-office', 'back-office.csv', 'coresmith-back-new'])
            ->and(array_map(basename(...), glob("{$this->root}/work/*")))->toBe(['send'])
            ->and(file_get_contents("{$this->root}/systemctl"))->toContain('kill --signal=KILL coresmith-back-old');
    });

    test('turning it off leaves the log of MariaDB on until it stops cleanly', function () {
        mkdir("{$this->root}/systemd/mariadb.service.d");
        $script = str_replace('running=$(grep -m 1 \'^m\' <<< "$(systemctl show --property=Id --value mariadb mysql 2> /dev/null)")', 'running=mariadb.service', MysqlHistoryScripts::OFF);
        expect($script)->toContain('running=mariadb.service');
        touch("{$this->root}/work/coresmith-history.cnf");
        mysqlScriptLog('coresmith-log.000004', 900, 1_797_410_000);

        mysqlScript($script, [], ['coresmith-log.000004' => 900]);

        $hook = (string) file_get_contents("{$this->root}/systemd/mariadb.service.d/coresmith-history.conf");
        expect($hook)->toStartWith("[Service]\nExecStopPost=+/bin/sh -c 'if [ \"\$\$SERVICE_RESULT\" = success ] && [ -e {$this->root}/systemd/mariadb.service.d/coresmith-history.conf ]; then rm -f ")
            ->and($hook)->toContain("find \"{$this->root}/data\" -maxdepth 1 -type f -name \"coresmith-log.*\" -delete; fi'\n");
    });
});
