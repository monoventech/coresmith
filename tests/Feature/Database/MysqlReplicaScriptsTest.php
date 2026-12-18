<?php

declare(strict_types=1);

use App\Services\Database\Replica\CopyReading;
use App\Services\Database\Replica\EngineFacts;
use App\Services\Database\Replica\MysqlReplica;
use App\Services\Database\Replica\MysqlReplicaScripts;
use App\Services\Database\Replica\PostgresReplicaScripts;
use App\Services\Database\Replica\ReplicaReading;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/mysql-replica-' . Str::lower(Str::random(8));
    File::ensureDirectoryExists("{$this->root}/bin");
    File::ensureDirectoryExists("{$this->root}/work");
});

afterEach(fn() => File::deleteDirectory($this->root));

/**
 * @param  array<string, string>  $stubs
 */
function mysqlReplicaRun(string $script, array $stubs, string ...$arguments): ProcessResult
{
    $root = test()->root;

    foreach (['sleep' => 'exit 0', 'timeout' => 'shift; exec "$@"', 'sync' => 'exit 0', ...$stubs] as $name => $body) {
        File::put("{$root}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        File::chmod("{$root}/bin/{$name}", 0o755);
    }

    return Process::env(['PATH' => "{$root}/bin:" . getenv('PATH')])->timeout(30)->run(['bash', '-c', str_replace(['/var/coresmith/replica-mysql', '/var/lib/mysql', '/dev/tcp/$host/3309', '/etc/systemd/system', '/usr/local/bin', '/etc/mysql', '/etc/my.cnf.d'], ["{$root}/work", "{$root}/lib", "{$root}/stream", "{$root}/systemd", "{$root}/local-bin", "{$root}/etc-mysql", "{$root}/etc-my"], $script), 'replica', ...$arguments]);
}

function mysqlReplicaHelper(string $call, bool $maria = false, string $shown = ''): ProcessResult
{
    return mysqlReplicaRun(MysqlReplicaScripts::START . 'shown=$1; ' . $call, $maria ? ['mariadbd' => 'exit 0'] : [], 'mysql', test()->root . '/conf', $shown);
}

/**
 * @param  array{int, int}  $runs
 */
function mysqlReplicaCopy(bool $maria, ?string $breaks = null, bool $aside = false, bool $tight = false, int $databases = 0, bool $moves = true, array $runs = [2, 1], ?string $starts = null): string
{
    $root = test()->root;
    $fill = fn(string $to): string => "mkdir -p {$to}/mysql; echo new > {$to}/holds; " . ($maria ? "printf 'binlog.000012\\t4711\\t0-1-5\\n' > {$to}/mariadb_backup_binlog_info" : "mkdir -p '{$to}/#clone'; printf '1\\n2\\n./binlog.000012\\n4711\\n\\n' > '{$to}/#clone/#status_recovery'");
    $copies = $breaks === null ? $fill("{$root}/lib-files/coresmith-replica") : "echo '{$breaks}' >&2; exit 1";
    $stubs = [
        'mysql' => "case \"\$*\" in *SCHEMATA*) echo {$databases} ;; *global.server_id*) echo {$runs[0]} ;; *global.read_only*) echo {$runs[1]} ;; *'SELECT 1'*) ;; *) said=\$(cat); case \"\$said\" in CLONE*) echo \"\$said\" >> {$root}/said; {$copies} ;; *) echo \"\$said\" >> {$root}/said ;; esac ;; esac",
        'systemctl' => "echo \"\$*\" >> {$root}/said; [ \"\$1\" != is-failed ]",
        'systemd-run' => "echo \"\$*\" >> {$root}/started; echo 'ready for connections' >> {$root}/lib-files/coresmith-puller/log.err",
        'mysqladmin' => 'echo mysqld is alive',
        'runuser' => 'shift 3; exec "$@"',
        'chown' => 'exit 0',
        'install' => 'shift; while [ $# -gt 0 ]; do case "$1" in -o | -g | -m) shift 2 ;; *) mkdir -p "$1"; shift ;; esac; done',
        ...($maria ? ['mariadbd' => 'exit 0', 'mbstream' => "cat > {$root}/heard; {$copies}", 'mariadb-backup' => 'exit 0'] : ['mysqld' => $starts === null ? 'exit 0' : "for each; do case \"\$each\" in --log-error=*) printf '%b' '{$starts}' > \"\${each#*=}\" ;; esac; done; exit 1"]),
        ...($moves ? [] : ['mv' => 'case "$1" in *.next) exec /bin/mv "$@" ;; esac; exit 1']),
    ];
    File::put("{$root}/said", '');
    File::put("{$root}/stream", '');
    File::put("{$root}/work/word", "a-word\n");
    File::put("{$root}/work/settings", "innodb_page_size = \"8192\"\nlower_case_table_names = \"1\"\ninnodb_data_file_path = \"ibdata1:12M:autoextend\"\nsql_mode = \"ANSI,TRADITIONAL\"\n");
    File::put("{$root}/work/client", "[client]\nuser=coresmith_replica\npassword=\"secret\"\n");
    $moves && File::delete("{$root}/bin/mv");
    mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::COPY, $stubs, 'mysql', "{$root}/conf", '10.206.0.1', $aside ? '1' : '0', $tight ? '1' : '0', '2', 'ON', '1000', "{$root}/carried");

    return trim(File::get("{$root}/work/said"));
}

function mysqlReplicaStop(int $reads = 0, int $applied = 157, bool $busy = false, bool $stops = true): ProcessResult
{
    $root = test()->root;
    File::put("{$root}/work/other", "10.206.0.2\n");
    File::put("{$root}/said", '');
    $stubs = [
        'flock' => 'exit 0',
        'mysql' => "case \"\$*\" in *'read_only IN'*) echo {$reads} ;; *'event_scheduler IN'*) echo ON ;; *'MASTER STATUS'*) printf 'binlog.000003\\t157\\n' ;; *'REPLICA STATUS'*) printf '  Relay_Source_Log_File: binlog.000003\\n  Exec_Source_Log_Pos: {$applied}\\n' ;; *'read_only = ON'*) echo \"\$*\" >> {$root}/said; " . ($busy ? 'exit 1' : 'exit 0') . " ;; *) echo \"\$*\" >> {$root}/said ;; esac",
        'systemctl' => "echo \"\$*\" >> {$root}/said; " . ($stops ? '[ "$1" != is-active ]' : 'exit 0'),
    ];

    return mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::STOP, $stubs, 'mysql', "{$root}/conf", "{$root}/locks/one", "{$root}/locks/two", '5');
}

function mysqlReplicaPromote(string $status, string $after = '', string $enabled = '-', string $patience = '1200', bool $answers = true, bool $flushes = true, string $stopped = ''): ProcessResult
{
    $root = test()->root;
    File::put("{$root}/conf", "[mysqld]\nserver_id = 2\nread_only = ON\n");
    File::put("{$root}/status", $status);
    File::put("{$root}/status-after", $after === '' ? $status : $after);
    File::put("{$root}/status-stopped", $stopped === '' ? ($after === '' ? $status : $after) : $stopped);
    File::put("{$root}/said", '');
    $stubs = [
        'mysql' => "case \"\$*\" in *'SELECT 1'*) " . ($answers ? 'exit 0' : 'exit 1') . " ;; *'FLUSH BINARY LOGS'*) echo \"\$*\" >> {$root}/said; " . ($flushes ? 'exit 0' : 'exit 1') . " ;; *--force*) cat >> {$root}/said ;; *'MASTER STATUS'*) printf 'binlog.000003\\t157\\n' ;; *'REPLICA STATUS'*) if [ -e {$root}/stopped ]; then cat {$root}/status-stopped; elif [ -e {$root}/restarted ]; then cat {$root}/status-after; else cat {$root}/status; fi ;; *'STOP REPLICA') touch {$root}/stopped; echo \"\$*\" >> {$root}/said ;; *SQL_THREAD*) touch {$root}/restarted; echo \"\$*\" >> {$root}/said ;; *applier_status_by_worker*) echo 0 ;; *CONCAT*) echo \"\$*\" >> {$root}/said; echo 'ALTER EVENT one ENABLE;' ;; *) echo \"\$*\" >> {$root}/said ;; esac",
        'systemctl' => "echo \"\$*\" >> {$root}/said",
    ];

    return mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::PROMOTE, $stubs, 'mysql', "{$root}/conf", '-', $enabled, $patience);
}

function mysqlReplicaHolds(string $what, bool $replica = false): void
{
    $root = test()->root;
    File::ensureDirectoryExists("{$root}/lib/mysql");
    File::put("{$root}/lib/holds", $what);
    File::put("{$root}/conf", "[mysqld]\nserver_id = 2\n" . ($replica ? "read_only = ON\n" : ''));
}

test('a server stays off where another one took over, and starts everywhere else', function (?string $answer, string $settings, string $follows, bool $starts) {
    File::put("{$this->root}/conf", $settings);
    $run = mysqlReplicaRun(MysqlReplicaScripts::GUARD, ['mysql' => $answer === null ? 'exit 1' : "case \"\$*\" in *SHOW*) printf '{$follows}' ;; *) printf '{$answer}\\n' ;; esac"], "{$this->root}/conf", '10.206.0.2', '3');

    expect($run->exitCode())->toBe($starts ? 0 : PostgresReplicaScripts::STAY_OFF);
})->with([
    'the other one took over' => ['3\t0', "[mysqld]\nserver_id = 2\n", '', false],
    'the other one took over, with many switches behind them' => ['11\t0', "[mysqld]\nserver_id = 9\n", '', false],
    'someone made the replica take writes by hand' => ['3\t0', "[mysqld]\nserver_id = 2\n", 'Replica_IO_Running: Yes', true],
    'the other one follows this one' => ['3\t1', "[mysqld]\nserver_id = 2\n", '', true],
    'this one took over last' => ['2\t0', "[mysqld]\nserver_id = 3\n", '', true],
    'nobody answers' => [null, "[mysqld]\nserver_id = 2\n", '', true],
    'this one is the replica' => ['9\t0', "[mysqld]\nserver_id = 2\nread_only = ON\n", '', true],
    'no settings of ours' => ['9\t0', '', '', true],
]);

test('what stopped a replica is said in words someone can use', function (string $status, string $said) {
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::LOOK_AT_REPLICA, ['systemctl' => 'exit 3', 'mysql' => "case \"\$*\" in *read_only*) echo 1 ;; *STATUS*) cat <<'S'\n{$status}\nS\n;; esac"], 'mysql', "{$this->root}/conf");

    expect(CopyReading::from($run->output())->said)->toBe($said);
})->with([
    'out of reach' => ["  Slave_IO_Running: Connecting\n  Last_IO_Errno: 2013\n  Last_IO_Error: error reconnecting to master 'coresmith_replica@10.206.0.1:3306'\n  Last_SQL_Error: ", "it can't reach the server with the live databases"],
    'its place in the log is gone' => ["  Slave_IO_Running: No\n  Last_IO_Errno: 1236\n  Last_IO_Error: Could not find first log file name\n  Last_SQL_Error: ", 'Could not find first log file name'],
    'a change that does not fit' => ["  Slave_IO_Running: Yes\n  Last_IO_Errno: 0\n  Last_IO_Error: \n  Last_SQL_Error: Duplicate entry '7' for key 'PRIMARY'", "Duplicate entry '7' for key 'PRIMARY'"],
]);

test('a replica notes the moment it had all the live server had written, never more', function (bool $maria, ?string $wanted, string $file, int $at, string $applying, int $before, int $notes) {
    File::put("{$this->root}/conf", "[mysqld]\nserver_id = 2\nread_only = ON\n");
    File::put("{$this->root}/work/current", "{$before}\n");
    [$word, $source] = $maria ? ['Slave', 'Master'] : ['Replica', 'Source'];
    $state = "  {$word}_IO_Running: Yes\n  {$word}_SQL_Running: {$applying}\n  Relay_{$source}_Log_File: {$file}\n  {$source}_Log_File: {$file}\n  Read_{$source}_Log_Pos: {$at}\n";
    $live = $wanted === null ? 'exit 1' : "printf '{$wanted}\\t0\\n'";
    mysqlReplicaRun(MysqlReplicaScripts::GUARD, ['date' => 'echo 1000', 'mysql' => "case \"\$*\" in *--host=*) {$live} ;; *STATUS*G*) cat <<'S'\n{$state}S\n;; esac"], "{$this->root}/conf", '10.206.0.1', '1');

    expect((int) trim(File::get("{$this->root}/work/current")))->toBe($notes);
})->with([
    'MySQL, it has all of it' => [false, 'binlog.000012\\t500', 'binlog.000012', 500, 'Yes', 900, 1000],
    'MariaDB, it has all of it and more' => [true, 'coresmith-log.000012\\t500', 'coresmith-log.000013', 4, 'Yes', 900, 1000],
    'it is behind' => [false, 'binlog.000012\\t500', 'binlog.000012', 499, 'Yes', 900, 900],
    'the live server does not answer' => [true, null, 'coresmith-log.000012', 500, 'Yes', 900, 900],
    'it stopped applying' => [false, 'binlog.000012\\t500', 'binlog.000012', 500, 'No', 900, 900],
    'nothing newer than what it noted' => [false, 'binlog.000012\\t500', 'binlog.000012', 500, 'Yes', 1000, 1000],
]);

test('both ways of saying the same thing are read alike', function (string $status, bool $maria) {
    $read = fn(string $name): string => trim(mysqlReplicaHelper("field {$name}", $maria, $status)->output());

    expect([$read('IO_Running'), $read('SQL_Running'), $read('Relay_Master_Log_File'), $read('Exec_Master_Log_Pos'), $read('Last_IO_Error')])->toBe(['Yes', 'No', 'binlog.000012', '4711', 'Got fatal error 1236: gone: really'])
        ->and(trim(mysqlReplicaHelper('applied', $maria, $status)->output()))->toBe('binlog.000012:4711');
})->with([
    'MySQL' => ["             Replica_IO_Running: Yes\n            Replica_SQL_Running: No\n          Relay_Source_Log_File: binlog.000012\n            Exec_Source_Log_Pos: 4711\n                  Last_IO_Error: Got fatal error 1236: gone: really", false],
    'MariaDB' => ["              Slave_IO_Running: Yes\n             Slave_SQL_Running: No\n         Relay_Master_Log_File: binlog.000012\n           Exec_Master_Log_Pos: 4711\n                 Last_IO_Error: Got fatal error 1236: gone: really", true],
]);

test('one place in the log is told from a later one', function (string $at, string $wanted, bool $reached) {
    expect(mysqlReplicaHelper("reached '{$at}' '{$wanted}'")->successful())->toBe($reached);
})->with([
    'the same place' => ['binlog.000012:4711', 'binlog.000012:4711', true],
    'further in the same file' => ['binlog.000012:9', 'binlog.000012:10', false],
    'a later file' => ['binlog.000013:4', 'binlog.000012:4711', true],
    'an earlier file' => ['binlog.000009:99999', 'binlog.000010:4', false],
    'nothing read yet' => [':', 'binlog.000012:4711', false],
    'no answer' => ['', 'binlog.000012:4711', false],
]);

test('a copy takes its place and follows from where it ends', function (bool $maria) {
    expect(mysqlReplicaCopy($maria))->toStartWith('done ')
        ->and(trim(File::get("{$this->root}/lib/holds")))->toBe('new')
        ->and(File::get("{$this->root}/conf"))->toContain("server_id = 2\n", "read_only = ON\n")
        ->and(File::get("{$this->root}/said"))->toContain(...($maria ? ["SET GLOBAL gtid_slave_pos = '0-1-5'; CHANGE MASTER TO MASTER_HOST = '10.206.0.1'", 'MASTER_USE_GTID = slave_pos'] : ["CLONE INSTANCE FROM 'coresmith_replica'@'10.206.0.1':3306 IDENTIFIED BY 'secret'", "SOURCE_LOG_FILE = 'binlog.000012', SOURCE_LOG_POS = 4711"]))
        ->and(File::exists("{$this->root}/lib-files/coresmith-replica"))->toBeFalse()
        ->and(File::get("{$this->root}/carried"))->toBe("[mysqld]\ninnodb_page_size = \"8192\"\nlower_case_table_names = \"1\"\ninnodb_data_file_path = \"ibdata1:12M:autoextend\"\nsql_mode = \"ANSI,TRADITIONAL\"\n");
})->with(['MySQL' => false, 'MariaDB' => true]);

test('a copy that breaks off leaves the replica before it running', function (bool $maria) {
    mysqlReplicaHolds('old', replica: true);

    expect(mysqlReplicaCopy($maria, breaks: 'ERROR 3862 (HY000): Clone Donor Error: connection lost'))->toBe('failed kept Clone Donor Error: connection lost')
        ->and(File::get("{$this->root}/lib/holds"))->toBe('old')
        ->and(File::get("{$this->root}/said"))->toEndWith("start mysql\n");
})->with(['MySQL' => false, 'MariaDB' => true]);

test('MySQL that cannot start its copy says the first thing that went wrong', function () {
    $log = '2026-12-17T19:37:47Z 0 [System] [MY-013169] [Server] initializing\\n2026-12-17T19:37:47Z 0 [ERROR] [MY-010174] [Server] No space left on device\\n2026-12-17T19:37:47Z 0 [ERROR] [MY-010119] [Server] Aborting\\n';

    expect(mysqlReplicaCopy(false, starts: $log))->toBe('failed No space left on device');
});

test('where both do not fit, the old copy goes first', function (bool $maria) {
    mysqlReplicaHolds('old', replica: true);

    expect(mysqlReplicaCopy($maria, breaks: 'ERROR: connection lost', tight: true))->toStartWith('failed ERROR: connection lost')->and(File::exists("{$this->root}/lib"))->toBeFalse()
        ->and(mysqlReplicaCopy($maria, tight: true))->toStartWith('done ');
})->with(['MySQL' => false, 'MariaDB' => true]);

test('data from before a switch is set aside, and nothing is deleted if that fails', function (bool $maria) {
    mysqlReplicaHolds('before the switch');
    $kept = fn(): array => glob("{$this->root}/lib.coresmith-*") ?: [];

    expect(mysqlReplicaCopy($maria, breaks: 'ERROR: connection lost', aside: true))->toBe('failed ERROR: connection lost')->and(File::get("{$this->root}/lib/holds"))->toBe('before the switch')->and($kept())->toBe([])
        ->and(mysqlReplicaCopy($maria, aside: true, moves: false))->toBe('failed the data from before the switch could not be set aside')->and(File::get("{$this->root}/lib/holds"))->toBe('before the switch')
        ->and(mysqlReplicaCopy($maria, aside: true))->toStartWith('done ')
        ->and(File::get($kept()[0] . '/holds'))->toBe('before the switch')
        ->and(trim(File::get("{$this->root}/lib/holds")))->toBe('new');
})->with(['MySQL' => false, 'MariaDB' => true]);

test('databases Coresmith did not put there are never touched', function (bool $maria) {
    mysqlReplicaHolds('precious');

    expect(mysqlReplicaCopy($maria, databases: 1))->toContain('holds databases by now')->and(File::get("{$this->root}/lib/holds"))->toBe('precious');
})->with(['MySQL' => false, 'MariaDB' => true]);

test('a replica that took over does not wait for the half of a transaction it never got', function (string $state, string $busy, bool $drained) {
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . 'shown=$1; drained', ['mysql' => $busy === '' ? 'exit 1' : "echo {$busy}"], 'mysql', "{$this->root}/conf", "  Slave_SQL_Running_State: {$state}");

    expect($run->successful())->toBe($drained);
})->with([
    'MariaDB, done' => ['Slave has read all relay log; waiting for more updates', '', true],
    'MySQL, done' => ['Replica has read all relay log; waiting for more updates', '0', true],
    'MySQL, still writing' => ['Replica has read all relay log; waiting for more updates', '2', false],
    'still reading' => ['Reading event from the relay log', '0', false],
]);

test('the settings of a live server and a replica differ only in what makes one follow', function (bool $maria) {
    mysqlReplicaHelper('writes 7 replica', $maria);
    $replica = File::get("{$this->root}/conf");
    mysqlReplicaHelper('writes 7 live', $maria);
    $live = File::get("{$this->root}/conf");

    expect($live)->toContain("server_id = 7\n")->not->toContain('read_only')
        ->and($replica)->toStartWith((string) Str::before($live, '[coresmith-replica]'))->toContain("\nread_only = ON\nevent_scheduler = OFF\n")
        ->and(str_contains($replica, 'super_read_only = ON'))->toBe(!$maria)
        ->and(str_contains($live, 'log_bin = coresmith-log'))->toBe($maria);
})->with(['MySQL' => false, 'MariaDB' => true]);

test('what cannot be followed safely is refused with the way to fix it', function (string $said, string $engine, ?string $refusal) {
    $facts = EngineFacts::from("@@facts x86_64 2.41\n@@disk 100 10\n@@engine 800 0 1000 0 ROW\n{$said}");

    expect(app(MysqlReplica::class)->refusal($facts, 'db-01', $engine))->toBe($refusal);
})->with([
    'nothing wrong' => ['', 'MySQL', null],
    'MariaDB without its log' => ["@@engine 1108 0 1000 0 off\n", 'MariaDB', null],
    'a table that is not InnoDB' => ["@@note table shop.old_posts MyISAM\n", 'MySQL', 'shop.old_posts uses MyISAM, and a replica can\'t follow that kind of table safely. Change it to InnoDB (ALTER TABLE shop.old_posts ENGINE=InnoDB), then try again.'],
    'a setting that wins over ours' => ["@@note late server_id\n", 'MySQL', "MySQL on db-01 gets server_id from a settings file that overrules Coresmith's, so a switch to the replica wouldn't be safe. Take that line out, then try again."],
    'our settings are not read' => ["@@note late unread\n", 'MySQL', "MySQL on db-01 doesn't read Coresmith's settings, because its own settings file leaves their folder out. Put MySQL's usual settings file back, then try again."],
    'half a log' => ["@@note partial 1\n", 'MySQL', 'MySQL on db-01 leaves some databases out of its binary log (binlog-do-db or binlog-ignore-db), so a replica would miss changes. Take that out, then try again.'],
    'no clone plugin' => ["@@note bare 1\n", 'MySQL', 'MySQL on db-01 came without mysql_clone, the plugin that copies it while it runs. Install MySQL from its usual packages, then try again.'],
]);

test('what the servers say is read', function () {
    $live = ReplicaReading::from("@@live 1 804\n@@follows streaming 2048 3\n");
    $copy = CopyReading::from("@@copying\n@@copied 500 1000\n");
    $broken = CopyReading::from("@@copy done 1766000000\n@@replica 1 1766000100 0\n@@said ERROR: Could not execute Write_rows\n");

    expect([$live->live, $live->major, $live->follows, $live->behind, $live->seconds])->toBe([true, 804, true, 2048, 3.0])
        ->and([$copy->copying, $copy->copied, $copy->total])->toBe([true, 500, 1000])
        ->and([$broken->done, $broken->replica, $broken->receives, $broken->said, $broken->lastChange->getTimestamp()])->toBe([true, true, false, 'Could not execute Write_rows', 1766000100]);
});

test('a copy whose own settings win over ours is stopped, so there are never two that take writes', function (bool $maria, array $runs) {
    expect(mysqlReplicaCopy($maria, runs: $runs))->toBe('failed its own settings overrule the ones a replica needs')
        ->and(File::get("{$this->root}/said"))->toEndWith("stop mysql\nstop coresmith-replica-puller\n");
})->with(['MySQL' => false, 'MariaDB' => true])->with(['another number' => [[1, 1]], 'it takes writes' => [[2, 0]]]);

test('a setting that would win over ours is found before anything changes', function (string $printed, string $found) {
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . 'overruled', ['mysql' => 'echo 8.0.44', 'my_print_defaults' => "printf -- '{$printed}'"], 'mysql', "{$this->root}/conf");

    expect(trim($run->output()))->toBe($found)->and(File::exists("{$this->root}/conf"))->toBeFalse();
})->with([
    'nothing' => ['--server-id=5\n--place=1\n--max_connections=10\n', ''],
    'a number of its own' => ['--place=1\n--max_connections=10\n--server-id=5\n', 'server_id'],
    'events' => ['--place=1\n--loose-event_scheduler=ON\n', 'event_scheduler'],
    'our folder is not read' => ['--server-id=5\n', 'unread'],
]);

test('MySQL reads the copy with the settings the data was written with', function () {
    mysqlReplicaCopy(false);
    $arguments = File::get("{$this->root}/started");

    expect($arguments)->toContain('--innodb-page-size=8192 --lower-case-table-names=1', "--datadir={$this->root}/lib-files/coresmith-replica --innodb-data-file-path=ibdata1:12M:autoextend");
});

test('the settings to bring along are read from the live server, whatever each engine calls them', function () {
    $said = 'lower_case_table_names\\t1\\ntime_zone\\tSYSTEM\\ntx_isolation\\tREAD-COMMITTED\\nevent_scheduler\\tON\\nsql_mode\\t\\n';
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::FACTS, ['mysql' => "case \"\$*\" in *'GLOBAL VARIABLES'*) printf '{$said}' ;; *global.version*) echo 11.8.3-MariaDB ;; esac", 'base64' => PHP_OS_FAMILY === 'Linux' ? 'exec /usr/bin/base64 "$@"' : 'exec /usr/bin/base64', 'readlink' => 'echo /tmp', 'getconf' => 'echo glibc 2.41', 'mountpoint' => 'exit 1', 'mariadbd' => 'exit 0', 'df' => 'exit 0', 'du' => 'exit 0'], 'mysql', "{$this->root}/conf");

    expect(base64_decode(EngineFacts::from($run->output())->notes['settings'] ?? ''))->toBe("lower_case_table_names = \"1\"\ntransaction_isolation = \"READ-COMMITTED\"\nevent_scheduler = \"ON\"\nsql_mode = \"\"\n");
});

test('a live server stops taking writes only once its replica has everything, and takes them again otherwise', function (int $reads, int $applied, bool $busy, bool $stops, int $exit, string $says, bool $stopping) {
    $run = mysqlReplicaStop($reads, $applied, $busy, $stops);
    $said = File::get("{$this->root}/said");

    expect([$run->exitCode(), trim($run->output())])->toBe([$exit, "coresmith-replica: {$says}"])
        ->and(str_contains($said, 'SET GLOBAL read_only = OFF; SET GLOBAL event_scheduler = ON'))->toBe($exit !== 0 && $reads === 0)
        ->and(str_contains($said, 'stop --no-block mysql'))->toBe($stopping);
})->with([
    'the replica has everything' => [0, 157, false, true, 0, 'stopped binlog.000003:157', true],
    'a long transaction holds on' => [0, 157, true, true, 76, 'busy', false],
    'the replica is behind' => [0, 100, false, true, 3, 'behind', false],
    'the database server does not stop' => [0, 157, false, false, 3, 'unclean', true],
    'it takes no writes already' => [1, 157, false, true, 3, 'elsewhere', false],
]);

test('a replica that takes over starts a new log file before it takes writes, and says where it got to in the old server\'s log once it has stopped', function (bool $flushes, string $says) {
    $run = mysqlReplicaPromote("  Replica_SQL_Running: Yes\n  Relay_Source_Log_File: binlog.000009\n  Exec_Source_Log_Pos: 500\n  Source_Log_File: binlog.000009\n  Read_Source_Log_Pos: 500\n", flushes: $flushes, stopped: "  Replica_SQL_Running: No\n  Relay_Source_Log_File: binlog.000009\n  Exec_Source_Log_Pos: 640\n  Source_Log_File: binlog.000009\n  Read_Source_Log_Pos: 640\n");
    $said = File::get("{$this->root}/said");

    expect([$run->exitCode(), trim($run->output())])->toBe([0, "coresmith-replica: {$says}"])
        ->and(strpos($said, 'STOP REPLICA'))->toBeLessThan(strpos($said, 'RESET REPLICA ALL'))
        ->and(strpos($said, 'RESET REPLICA ALL'))->toBeLessThan(strpos($said, 'FLUSH BINARY LOGS'))
        ->and(strpos($said, 'FLUSH BINARY LOGS'))->toBeLessThan(strpos($said, 'SET GLOBAL read_only = OFF'));
})->with(['it does' => [true, 'live 0 binlog.000003:157 binlog.000009:640'], 'it cannot' => [false, 'live 0 binlog.000003:157 -']]);

test('a replica takes over once it has applied all it received, and says what stops it', function (string $status, string $after, string $patience, bool $answers, int $exit, string $says) {
    $run = mysqlReplicaPromote($status, $after, '-', $patience, $answers);

    expect([$run->exitCode(), trim($run->output())])->toBe([$exit, "coresmith-replica: {$says}"])
        ->and(str_contains(File::get("{$this->root}/said"), 'RESET REPLICA ALL'))->toBe($exit === 0);
})->with([
    'it has everything' => ["  Replica_SQL_Running: Yes\n  Relay_Source_Log_File: binlog.000009\n  Exec_Source_Log_Pos: 500\n  Source_Log_File: binlog.000009\n  Read_Source_Log_Pos: 500\n", '', '1200', true, 0, 'live 0 binlog.000003:157 binlog.000009:500'],
    'its applier stopped on its own' => ["  Replica_SQL_Running: No\n  Last_SQL_Error: \n  Relay_Source_Log_File: binlog.000009\n  Exec_Source_Log_Pos: 400\n  Source_Log_File: binlog.000009\n  Read_Source_Log_Pos: 500\n", "  Replica_SQL_Running: Yes\n  Relay_Source_Log_File: binlog.000009\n  Exec_Source_Log_Pos: 500\n  Source_Log_File: binlog.000009\n  Read_Source_Log_Pos: 500\n", '1200', true, 0, 'live 0 binlog.000003:157 binlog.000009:500'],
    'a change it cannot apply' => ["  Replica_SQL_Running: No\n  Last_SQL_Error: Could not execute Write_rows event on table shop.orders\n  Relay_Source_Log_File: binlog.000009\n  Exec_Source_Log_Pos: 400\n  Source_Log_File: binlog.000009\n  Read_Source_Log_Pos: 500\n", '', '1200', true, 3, 'stuck Could not execute Write_rows event on table shop.orders'],
    'it runs out of time' => ["  Replica_SQL_Running: Yes\n  Replica_SQL_Running_State: Reading event from the relay log\n  Relay_Source_Log_File: binlog.000009\n  Exec_Source_Log_Pos: 400\n  Source_Log_File: binlog.000009\n  Read_Source_Log_Pos: 500\n", '', '0', true, 3, 'stalled'],
    'it will not start' => ['', '', '1200', false, 3, 'down'],
]);

test('a replica that takes over turns on the events that were on before, and only those', function (string $enabled, ?string $asked) {
    mysqlReplicaPromote("  Replica_SQL_Running: Yes\n  Relay_Source_Log_File: binlog.000009\n  Exec_Source_Log_Pos: 500\n  Source_Log_File: binlog.000009\n  Read_Source_Log_Pos: 500\n", enabled: $enabled);
    $said = File::get("{$this->root}/said");

    expect(str_contains($said, 'SIDE_DISABLED'))->toBe($asked !== null)
        ->and(str_contains($said, 'ALTER EVENT one ENABLE;'))->toBe($asked !== null);
    $asked === null || expect($said)->toContain($asked);
})->with([
    'the ones that were on' => [base64_encode("shop\tnightly\nblog\tit's\nold\tback\\slash\n"), "STATUS LIKE '%SIDE_DISABLED' AND (EVENT_SCHEMA, EVENT_NAME) IN (('shop', 'nightly'), ('blog', 'it''s'), ('old', 'back\\\\slash'))"],
    'none were on' => ['', null],
    'nobody looked' => ['-', "STATUS LIKE '%SIDE_DISABLED'\n"],
]);

test('a replica follows MariaDB by its transaction numbers, from what its own log holds, and MySQL by its place in the log', function (bool $maria, bool $replica, string $at, int $exit, array $asked) {
    $root = $this->root;
    File::put("{$root}/conf", '');
    File::put("{$root}/said", '');
    File::put("{$root}/work/client", "[client]\nuser=coresmith_replica\npassword=\"secret\"\n");
    $word = $maria ? 'Slave' : 'Replica';
    $before = $replica ? "printf '  {$word}_IO_Running: No\\n  {$word}_SQL_Running: No\\n'" : ':';
    $stubs = [
        'mysql' => "case \"\$*\" in *server_id*) echo 3 ;; *'read_only IN'*) echo 1 ;; *gtid_binlog_pos*) echo 0-3-865 ;; *'SELECT 1'*) ;; *STATUS*) if [ -e {$root}/pointed ]; then printf '  {$word}_IO_Running: Yes\\n  {$word}_SQL_Running: Yes\\n'; else {$before}; fi ;; *) cat >> {$root}/said; touch {$root}/pointed ;; esac",
        'systemctl' => 'exit 0',
        ...($maria ? ['mariadbd' => 'exit 0'] : []),
    ];
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::FOLLOW, $stubs, 'mysql', "{$root}/conf", '10.206.0.1', $at);
    $said = File::get("{$root}/said");

    expect($run->exitCode())->toBe($exit);
    foreach ($asked as $part => $there) {
        expect(str_contains($said, $part))->toBe($there);
    }
})->with([
    'MariaDB that was the live server' => [true, false, 'coresmith-log.000012:4711', 0, ["SET GLOBAL gtid_slave_pos = '0-3-865';" => true, 'MASTER_USE_GTID = slave_pos' => true, 'current_pos' => false, 'MASTER_LOG_FILE' => false]],
    'MariaDB that already followed' => [true, true, '-', 0, ['MASTER_USE_GTID = slave_pos' => true, 'gtid_slave_pos =' => false]],
    'MySQL' => [false, false, 'binlog.000012:4711', 0, ["SOURCE_LOG_FILE = 'binlog.000012', SOURCE_LOG_POS = 4711" => true]],
    'MySQL with nowhere to start' => [false, false, '-', 3, []],
]);

test('a server keeps a replica only where Coresmith installed its database server and nothing is in it yet', function (string $ours, string $settings, bool $marked, string $answers, bool $clear) {
    File::put("{$this->root}/conf", $settings);
    $marked && File::put("{$this->root}/work/ours", '');
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::CLEAR, ['mysqld' => 'exit 0', 'mysql' => $answers], 'mysql', "{$this->root}/conf", $ours);

    expect([$run->exitCode(), str_contains($run->output(), 'taken')])->toBe([$clear ? 0 : 3, !$clear]);
})->with([
    'installed by Coresmith, empty' => ['1', '', false, 'case "$*" in *SCHEMATA*) echo 0 ;; esac', true],
    'installed by Coresmith, holding databases' => ['1', '', false, 'case "$*" in *SCHEMATA*) echo 2 ;; esac', false],
    'installed by Coresmith, not answering' => ['1', '', false, 'exit 1', false],
    'installed by someone else' => ['0', '', false, 'case "$*" in *SCHEMATA*) echo 0 ;; esac', false],
    'a replica already' => ['0', "[mysqld]\nread_only = ON\n", false, 'exit 1', true],
    'set up for a replica before' => ['0', '', true, 'exit 1', true],
]);

test('a server checks the other one before its database server starts', function () {
    $root = $this->root;
    File::ensureDirectoryExists("{$root}/local-bin");
    File::put("{$root}/said", '');
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::WATCH, ['systemctl' => "case \"\$1\" in show) echo mysql.service ;; *) echo \"\$*\" >> {$root}/said ;; esac"], 'mysql', "{$root}/conf", '10.206.0.2');
    $guard = "{$root}/local-bin/coresmith-replica-mysql-guard";

    expect($run->successful())->toBeTrue()
        ->and(File::get("{$root}/systemd/mysql.service.d/coresmith-replica-mysql.conf"))->toBe("[Service]\nExecCondition=+/bin/bash -c \"[ ! -s {$guard} ] || exec /bin/bash {$guard} {$root}/conf 10.206.0.2 8\"\n")
        ->and(File::get("{$root}/said"))->toContain('enable --quiet --now coresmith-replica-mysql-guard.timer');
});

test('a replica taken away leaves the settings of going back in time where they are', function (bool $maria) {
    $root = $this->root;
    File::ensureDirectoryExists("{$root}/systemd/mysql.service.d");
    File::put("{$root}/systemd/mysql.service.d/coresmith-replica-mysql.conf", "[Service]\n");
    File::put("{$root}/systemd/mysql.service.d/coresmith-history.conf", "[Service]\n");
    File::put("{$root}/conf", "[mysqld]\nserver_id = 2\n");
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::FORBID, ['mysql' => 'exit 0', 'systemctl' => 'exit 0', ...($maria ? ['mariadbd' => 'exit 0'] : [])], 'mysql', "{$root}/conf", "{$root}/history.cnf");

    expect($run->successful())->toBeTrue()
        ->and(File::exists("{$root}/systemd/mysql.service.d/coresmith-replica-mysql.conf"))->toBeFalse()
        ->and(File::exists("{$root}/systemd/mysql.service.d/coresmith-history.conf"))->toBeTrue()
        ->and(File::exists("{$root}/conf"))->toBeFalse()
        ->and(File::exists("{$root}/history.cnf"))->toBe($maria);
})->with(['MySQL' => false, 'MariaDB' => true]);

test('removing a replica takes away only what Coresmith put on the server', function (string $left, string $settings, bool $marked, bool $removes) {
    $root = $this->root;
    File::ensureDirectoryExists("{$root}/lib/shop");
    File::ensureDirectoryExists("{$root}/lib-files/coresmith-replica");
    File::ensureDirectoryExists("{$root}/systemd");
    File::put("{$root}/systemd/coresmith-replica-stream.socket", "[Socket]\n");
    File::put("{$root}/conf", $settings);
    $marked && File::put("{$root}/work/ours", '');
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::FORGET, ['systemctl' => "echo \"\$*\" >> {$root}/said", 'apt-get' => "echo \"apt-get \$*\" >> {$root}/said"], 'mysql', "{$root}/conf", $left, 'mysql-server', 'mysql-client');
    $said = File::get("{$root}/said");

    expect($run->successful())->toBeTrue()
        ->and($said)->toStartWith("stop coresmith-replica-mysql coresmith-replica-puller\n")
        ->and(str_contains($said, 'purge -y mysql-server mysql-client'))->toBe($removes)
        ->and(File::isDirectory("{$root}/lib/shop"))->toBe(!$removes)
        ->and(File::isDirectory("{$root}/lib-files/coresmith-replica"))->toBeFalse()
        ->and(File::exists("{$root}/systemd/coresmith-replica-stream.socket"))->toBeFalse()
        ->and(File::exists("{$root}/conf"))->toBeFalse();
})->with([
    'a replica that still follows' => ['0', "[mysqld]\nread_only = ON\n", false, true],
    'one Coresmith installed for its replica' => ['0', '', true, true],
    'one a switch left behind' => ['1', '', false, true],
    'one that was there before' => ['0', "[mysqld]\nserver_id = 2\n", false, false],
]);

test('a live server lets its replica in, and says what stops it', function (bool $maria, string $logs, bool $socket, string $signs, int $exit, string $says, array $sql) {
    $root = $this->root;
    File::ensureDirectoryExists("{$root}/systemd/mariadb.service.d");
    File::put("{$root}/systemd/mariadb.service.d/coresmith-history.conf", "[Service]\n");
    File::put("{$root}/said", '');
    $stubs = [
        'mysql' => "case \"\$*\" in *--host=127.0.0.1*) {$signs} ;; *global.log_bin_basename*) echo {$logs} ;; *global.log_bin*) echo 1 ;; *global.server_id*) echo 0 ;; *PLUGINS*) echo 0 ;; *-e*) echo \"\$*\" >> {$root}/said ;; *) cat > /dev/null ;; esac",
        'systemctl' => 'case "$1" in start) ' . ($socket ? 'exit 0' : 'exit 1') . ' ;; esac',
        'df' => "printf 'Filesystem 1G-blocks Used Available Capacity Mounted\\n/dev/vda1 100 10 90 10%% /\\n'",
        ...($maria ? ['mariadbd' => 'exit 0'] : []),
    ];
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::ALLOW, $stubs, 'mysql', "{$root}/conf");
    $said = File::get("{$root}/said");

    expect([$run->exitCode(), trim($run->output())])->toBe([$exit, "coresmith-replica: {$says}"])
        ->and(File::exists("{$root}/systemd/mariadb.service.d/coresmith-history.conf"))->toBeFalse()
        ->and(File::exists("{$root}/work/own-log"))->toBe($maria && $logs === '/var/lib/mysql/mysql-bin');
    foreach ($sql as $asked => $there) {
        expect(str_contains($said, $asked))->toBe($there);
    }
})->with([
    'MySQL' => [false, '/var/lib/mysql/binlog', true, 'echo 1', 0, 'allowed 1', ["INSTALL PLUGIN clone SONAME 'mysql_clone.so'" => true, 'SET GLOBAL server_id = 1' => true, 'binlog_expire_logs_seconds = 172800' => true]],
    'MariaDB with a log of its own' => [true, '/var/lib/mysql/mysql-bin', true, 'echo 1', 0, 'allowed 1', ['INSTALL PLUGIN' => false, 'binlog_expire_logs_seconds' => false]],
    'MariaDB whose stream port is taken' => [true, '/var/lib/mysql/coresmith-log', false, 'echo 1', 3, 'refused port 3309 on it is taken by another program', []],
    'the replica user cannot sign in' => [false, '/var/lib/mysql/binlog', true, 'exit 1', 3, 'refused it could not sign in', []],
]);

test('a live server says how far its replica has got, and which events were on', function () {
    $root = $this->root;
    File::put("{$root}/work/other", "10.206.0.2\n");
    File::put("{$root}/work/word", "a-word\n");
    File::put("{$root}/said", '');
    $status = "  Replica_IO_Running: Yes\n  Replica_SQL_Running: Yes\n  Relay_Source_Log_File: binlog.000012\n  Exec_Source_Log_Pos: 1500\n  Seconds_Behind_Source: 3\n  Last_IO_Errno: 0\n";
    $stubs = [
        'mysql' => "case \"\$*\" in *global.version*) echo 8.0.44 ;; *'read_only IN'*) echo 0 ;; *EVENTS*) printf 'shop\\tnightly\\n' ;; *'REPLICA STATUS'*) printf '{$status}' ;; *'BINARY LOGS'*) printf 'binlog.000011\\t1000\\nbinlog.000012\\t2000\\nbinlog.000013\\t500\\n' ;; esac",
        'systemctl' => "echo \"\$*\" >> {$root}/said",
        'base64' => PHP_OS_FAMILY === 'Linux' ? 'exec /usr/bin/base64 "$@"' : 'exec /usr/bin/base64',
    ];
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::LOOK, $stubs, 'mysql', "{$root}/conf");
    $reading = ReplicaReading::from($run->output());

    expect([$reading->live, $reading->major, $reading->follows, $reading->behind, $reading->seconds])->toBe([true, 800, true, 1000, 3.0])
        ->and(base64_decode((string) $reading->events))->toBe("shop\tnightly\n")
        ->and(File::get("{$root}/said"))->toContain('disable --now coresmith-replica-stream.socket')
        ->and(File::exists("{$root}/work/word"))->toBeFalse();
});

test('a replica whose place in the live log is gone says so', function () {
    File::put("{$this->root}/work/other", "10.206.0.2\n");
    $stubs = [
        'mysql' => "case \"\$*\" in *global.version*) echo 8.0.44 ;; *'read_only IN'*) echo 0 ;; *'REPLICA STATUS'*) printf '  Replica_IO_Running: No\\n  Last_IO_Errno: 1236\\n' ;; esac",
        'base64' => PHP_OS_FAMILY === 'Linux' ? 'exec /usr/bin/base64 "$@"' : 'exec /usr/bin/base64',
    ];

    expect(mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::LOOK, $stubs, 'mysql', "{$this->root}/conf")->output())->toContain('@@slot lost')->not->toContain('@@follows');
});

test('a server that is told to stay off says so only once its database server is down', function (bool $stops, string $says) {
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::FENCE, ['systemctl' => 'case "$1" in is-active) ' . ($stops ? 'exit 3' : 'exit 0') . ' ;; esac'], 'mysql', "{$this->root}/conf");

    expect(trim($run->output()))->toBe($says);
})->with(['it stops' => [true, 'coresmith-replica: fenced'], 'it keeps running' => [false, '']]);

test('a server started again takes writes only if it is the live one', function (string $settings, bool $answers, int $exit, array $sql) {
    $root = $this->root;
    File::put("{$root}/conf", $settings);
    File::put("{$root}/work/events", "OFF\n");
    File::put("{$root}/said", '');
    $run = mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::AGAIN, ['systemctl' => 'exit 0', 'mysql' => "case \"\$*\" in *'SELECT 1'*) " . ($answers ? 'exit 0' : 'exit 1') . " ;; *) echo \"\$*\" >> {$root}/said ;; esac"], 'mysql', "{$root}/conf");
    $said = File::get("{$root}/said");

    expect($run->exitCode())->toBe($exit);
    foreach ($sql as $asked => $there) {
        expect(str_contains($said, $asked))->toBe($there);
    }
})->with([
    'the live one' => ["[mysqld]\nserver_id = 3\n", true, 0, ['SET GLOBAL super_read_only = OFF' => true, 'SET GLOBAL read_only = OFF; SET GLOBAL event_scheduler = OFF' => true]],
    'the replica' => ["[mysqld]\nserver_id = 2\nread_only = ON\n", true, 0, ['read_only = OFF' => false]],
    'one that does not start' => ["[mysqld]\nserver_id = 3\n", false, 3, ['read_only = OFF' => false]],
]);

test('data set aside by a switch goes after the days it is kept, and nothing else does', function () {
    $root = $this->root;
    foreach (['lib' => 0, 'lib.coresmith-1765000000' => 8, 'lib.coresmith-1766000000' => 1, 'lib-other' => 30] as $folder => $days) {
        File::ensureDirectoryExists("{$root}/{$folder}");
        touch("{$root}/{$folder}", time() - $days * 86400);
    }

    mysqlReplicaRun(MysqlReplicaScripts::START . MysqlReplicaScripts::SWEEP, [], 'mysql', "{$root}/conf", '7');

    expect([File::isDirectory("{$root}/lib"), File::isDirectory("{$root}/lib.coresmith-1765000000"), File::isDirectory("{$root}/lib.coresmith-1766000000"), File::isDirectory("{$root}/lib-other")])->toBe([true, false, true, true]);
});

test('the scripts parse', function (string $script) {
    expect(Process::input($script)->run(['bash', '-n'])->errorOutput())->toBe('');
})->with(fn(): array => array_filter((new ReflectionClass(MysqlReplicaScripts::class))->getConstants(), fn(mixed $value): bool => is_string($value) && str_contains($value, "\n")));
