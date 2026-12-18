<?php

declare(strict_types=1);

use App\Models\Server;
use App\Models\Team;
use App\Services\Database\MysqlUpgrade;
use Illuminate\Support\Str;

function mysqlFlowSandbox(string $system = 'ubuntu'): array
{
    $root = sys_get_temp_dir() . '/coresmith-flow-' . Str::lower(Str::random(8));
    $state = "{$root}/state";
    array_map(fn(string $folder): bool => mkdir("{$root}/{$folder}", 0777, true), ['bin', 'state', 'apt/sources.list.d', 'apt/preferences.d', 'apt/apt.conf.d', 'keyrings', 'lists', 'log', 'etc/mysql/mysql.conf.d', 'etc/apparmor.d', 'etc/my.cnf.d', 'var/lib/mysql']);
    file_put_contents("{$root}/os-release", "VERSION_CODENAME=noble\nVERSION_ID=24.04\n");
    $tools = [
        'systemctl' => "case \"\$1\" in\n  stop) rm -f {$state}/running ;;\n  start) if [ -e {$state}/new-will-not-start ] && grep -q '^8.4' {$state}/installed; then echo '2026-12-18T20:00:00Z 0 [ERROR] [MY-000067] [Server] unknown variable query_cache_size=0.' >> {$root}/log/error.log; touch {$state}/failed; exit 1; fi; cp {$state}/installed {$state}/runs; touch {$state}/running; rm -f {$state}/failed ;;\n  is-failed) [ -e {$state}/failed ] ;;\n  is-active) [ -e {$state}/running ] ;;\n  disable) touch {$state}/disabled ;;\nesac",
        'mysql' => "[ -e {$state}/running ] || exit 1\nq=\nwhile [ \$# -gt 0 ]; do [ \"\$1\" != -e ] || q=\$2; shift; done\ncase \"\$q\" in\n  *VERSION*) cat {$state}/runs ;;\n  *information_schema.FILES*) echo 0 ;;\n  *innodb_log_group_home_dir*) echo ./ ;;\n  *log_bin_basename*) echo ;;\nesac",
        'mysqladmin' => "[ -e {$state}/running ]",
        'timeout' => "shift\nexec \"\$@\"",
        'flock' => 'exit 0',
        'mountpoint' => 'exit 1',
        'aa-enabled' => 'exit 1',
        'apt-mark' => 'exit 0',
        'apt-cache' => "printf 'mysql-community-server:\\n  Candidate: 8.4.13.1-1ubuntu24.04\\n'",
        'dpkg-query' => "v=\$(cat {$state}/installed)\nshift 3\nfor p in \"\$@\"; do case \"\$p:\$v\" in mysql-community-server-core:8.4* | mysql-server-core-8.0:8.0*) echo \"ii  \$v\" ;; esac; done",
        'dnf' => "echo \"\$*\" >> {$state}/dnf\ncase \"\$*\" in\n  *'module enable'*) echo 8.4 > {$state}/stream ;;\n  *'module reset'*) rm -f {$state}/stream ;;\n  *distro-sync*)\n    if [ -e {$state}/dnf-sticks ]; then [ ! -e {$state}/stream ] || echo 8.4.13 > {$state}/installed; echo 'Error: dnf said no'; exit 1; fi\n    if [ -e {$state}/stream ]; then echo 8.4.13 > {$state}/installed; echo 'from 8.4' > {$root}/var/lib/mysql/marker; else echo 8.0.46 > {$state}/installed; fi ;;\nesac\nexit 0",
        'rpm' => "cat {$state}/installed",
        'apt-get' => "echo \"\$*\" >> {$state}/apt\ncase \"\$*\" in\n  *' install '*mysql-community-server=*)\n    [ ! -e {$state}/oracle-fails ] || { echo 'E: Oracle said no'; exit 100; }\n    echo 8.4.13.1-1ubuntu24.04 > {$state}/installed; echo oracle > {$root}/etc/mysql/mysql.conf.d/mysqld.cnf; echo oracle > {$root}/etc/apparmor.d/usr.sbin.mysqld; echo 'from 8.4' > {$root}/var/lib/mysql/marker\n    [ ! -e {$state}/oracle-locks-folders ] || { chmod 555 {$root}/var/lib; echo 'E: Sub-process /usr/bin/dpkg returned an error code (1)'; exit 100; }
    [ ! -e {$state}/oracle-breaks ] || { echo 'E: Sub-process /usr/bin/dpkg returned an error code (1)'; exit 100; } ;;\n  *' install '*mysql-server-8.0*)\n    [ ! -e {$state}/ubuntu-fails ] || { echo 'E: Ubuntu said no'; exit 100; }\n    [ ! -e {$state}/ubuntu-removes ] || { echo none > {$state}/installed; echo 'E: Sub-process /usr/bin/dpkg returned an error code (1)'; exit 100; }\n    echo 8.0.46-0ubuntu0.24.04.6 > {$state}/installed\n    [ ! -e {$state}/ubuntu-breaks ] || { echo 'E: Sub-process /usr/bin/dpkg returned an error code (1)'; exit 100; } ;;\nesac\nexit 0",
    ];

    foreach ($tools as $tool => $body) {
        file_put_contents("{$root}/bin/{$tool}", "#!/bin/sh\n{$body}\n");
        chmod("{$root}/bin/{$tool}", 0755);
    }

    $server = Server::factory()->for(Team::factory())->make($system === 'rocky' ? ['os_name' => 'rocky', 'os_version' => '9.8'] : ['os_name' => 'ubuntu', 'os_version' => '24.04']);
    $paths = ['/var/lib/mysql' => "{$root}/var/lib/mysql", '/etc/my.cnf.d/' => "{$root}/etc/my.cnf.d/", '/etc/mysql/' => "{$root}/etc/mysql/", '/etc/apparmor.d/' => "{$root}/etc/apparmor.d/", '/etc/apt/' => "{$root}/apt/", '/usr/share/keyrings/' => "{$root}/keyrings/", '/var/lib/apt/lists/' => "{$root}/lists/", '/etc/os-release' => "{$root}/os-release", '/var/log/mysql/' => "{$root}/log/"];
    $flavor = strtr(MysqlUpgrade::START . MysqlUpgrade::flavor($server), $paths);
    $run = function (string $script, string ...$arguments) use ($root, $flavor, $paths): string {
        exec('PATH=' . escapeshellarg("{$root}/bin:" . getenv('PATH')) . ' bash -c ' . implode(' ', array_map(escapeshellarg(...), [$flavor . strtr($script, $paths), 'flow', ...$arguments, "{$root}/lock", "{$root}/load", '5'])) . ' 2>&1', $said);

        return implode("\n", $said);
    };

    return [$root, $run];
}

function mysqlFlowAt(string $root, string $version, string $data, array $flags = []): void
{
    file_put_contents("{$root}/state/installed", $version);
    file_put_contents("{$root}/state/runs", $version);
    touch("{$root}/state/running");
    file_put_contents("{$root}/var/lib/mysql/marker", $data);
    file_put_contents("{$root}/etc/mysql/mysql.conf.d/mysqld.cnf", "ubuntu\n");
    file_put_contents("{$root}/etc/apparmor.d/usr.sbin.mysqld", "ubuntu\n");
    array_map(fn(string $flag): bool => touch("{$root}/state/{$flag}"), $flags);
}

function mysqlFlowRead(string $root, string $file): ?string
{
    return is_file("{$root}/{$file}") ? trim((string) file_get_contents("{$root}/{$file}")) : null;
}

test('an upgrade on Ubuntu keeps a copy with the settings, runs 8.4 with the old settings and leaves Oracle in charge only of MySQL', function () {
    [$root, $run] = mysqlFlowSandbox();
    mysqlFlowAt($root, '8.0.46-0ubuntu0.24.04.6', 'from 8.0');

    $said = $run(MysqlUpgrade::UPGRADE, '800', '804');

    expect($said)->toContain('coresmith-upgrade: done 8.4.13')
        ->and(mysqlFlowRead($root, 'var/lib/mysql-upgrade-800/marker'))->toBe('from 8.0')
        ->and(mysqlFlowRead($root, 'etc/mysql/mysql.conf.d/mysqld.cnf'))->toBe('ubuntu')
        ->and(mysqlFlowRead($root, 'etc/apparmor.d/usr.sbin.mysqld'))->toBe('oracle')
        ->and(mysqlFlowRead($root, 'etc/apparmor.d/local/usr.sbin.mysqld'))->toBe('capability dac_read_search,')
        ->and(is_file("{$root}/apt/sources.list.d/coresmith-mysql.list"))->toBeTrue();
    exec('rm -rf ' . escapeshellarg($root));
});

test("an upgrade Oracle's packages refuse puts 8.0 back as it was and leaves nothing of the repository", function () {
    [$root, $run] = mysqlFlowSandbox();
    mysqlFlowAt($root, '8.0.46-0ubuntu0.24.04.6', 'from 8.0', ['oracle-fails']);

    $said = $run(MysqlUpgrade::UPGRADE, '800', '804');

    expect($said)->toContain('coresmith-upgrade: install E: Oracle said no')->not->toContain('stuck')->not->toContain('down')
        ->and(mysqlFlowRead($root, 'var/lib/mysql/marker'))->toBe('from 8.0')
        ->and(mysqlFlowRead($root, 'state/runs'))->toStartWith('8.0.')
        ->and(glob("{$root}/var/lib/mysql-upgrade-*"))->toBe([])
        ->and(glob("{$root}/apt/*/*coresmith-mysql*"))->toBe([]);
    exec('rm -rf ' . escapeshellarg($root));
});

test("an upgrade whose packages stay on 8.4 puts 8.4's data and settings back with them, keeps the copy from 8.0, stops and says what apt said", function () {
    [$root, $run] = mysqlFlowSandbox();
    mysqlFlowAt($root, '8.0.46-0ubuntu0.24.04.6', 'from 8.0', ['oracle-breaks', 'ubuntu-fails']);

    $said = $run(MysqlUpgrade::UPGRADE, '800', '804');

    expect($said)->toContain('coresmith-upgrade: stuck 804 E: Ubuntu said no')->toContain('coresmith-upgrade: down')
        ->and(mysqlFlowRead($root, 'var/lib/mysql/marker'))->toBe('from 8.4')
        ->and(mysqlFlowRead($root, 'var/lib/mysql-upgrade-800/marker'))->toBe('from 8.0')
        ->and(glob("{$root}/var/lib/mysql-upgrade-804*"))->toBe([])
        ->and(mysqlFlowRead($root, 'etc/apparmor.d/usr.sbin.mysqld'))->toBe('oracle')
        ->and(is_file("{$root}/state/running"))->toBeFalse()
        ->and(is_file("{$root}/state/disabled"))->toBeFalse();
    exec('rm -rf ' . escapeshellarg($root));
});

test('an upgrade that leaves no MySQL package installed keeps the data from before in place, keeps MySQL from starting by itself and says so', function () {
    [$root, $run] = mysqlFlowSandbox();
    mysqlFlowAt($root, '8.0.46-0ubuntu0.24.04.6', 'from 8.0', ['oracle-breaks', 'ubuntu-removes']);

    $said = $run(MysqlUpgrade::UPGRADE, '800', '804');

    expect($said)->toContain('coresmith-upgrade: stuck 0 E: Sub-process')->toContain('coresmith-upgrade: down')
        ->and(mysqlFlowRead($root, 'var/lib/mysql/marker'))->toBe('from 8.0')
        ->and(mysqlFlowRead($root, 'var/lib/mysql-upgrade-804/marker'))->toBe('from 8.4')
        ->and(is_file("{$root}/state/disabled"))->toBeTrue()
        ->and(is_file("{$root}/state/running"))->toBeFalse();
    exec('rm -rf ' . escapeshellarg($root));
});

test('an upgrade that installs but whose 8.4 would not start goes back to 8.0', function () {
    [$root, $run] = mysqlFlowSandbox();
    mysqlFlowAt($root, '8.0.46-0ubuntu0.24.04.6', 'from 8.0', ['new-will-not-start']);

    $said = $run(MysqlUpgrade::UPGRADE, '800', '804');

    expect($said)->toContain('coresmith-upgrade: refused unknown variable query_cache_size=0.')->not->toContain('stuck')
        ->and(mysqlFlowRead($root, 'state/runs'))->toStartWith('8.0.')
        ->and(mysqlFlowRead($root, 'var/lib/mysql/marker'))->toBe('from 8.0')
        ->and(glob("{$root}/var/lib/mysql-upgrade-*"))->toBe([]);
    exec('rm -rf ' . escapeshellarg($root));
});

function mysqlFlowUpgraded(string $root, array $flags = []): void
{
    mysqlFlowAt($root, '8.4.13.1-1ubuntu24.04', 'from 8.4', $flags);
    file_put_contents("{$root}/etc/apparmor.d/usr.sbin.mysqld", "oracle\n");
    mkdir("{$root}/var/lib/mysql-upgrade-800", 0777, true);
    file_put_contents("{$root}/var/lib/mysql-upgrade-800/marker", 'from 8.0');
    $etc = "{$root}/var/lib/mysql-upgrade-800.etc{$root}";
    array_map(fn(string $folder): bool => mkdir("{$etc}/{$folder}", 0777, true), ['etc/mysql/mysql.conf.d', 'etc/apparmor.d']);
    file_put_contents("{$etc}/etc/mysql/mysql.conf.d/mysqld.cnf", "ubuntu\n");
    file_put_contents("{$etc}/etc/apparmor.d/usr.sbin.mysqld", "ubuntu\n");
    touch("{$root}/apt/sources.list.d/coresmith-mysql.list");
}

test("going back on Ubuntu puts 8.0's data and settings in first, then Ubuntu's 8.0, and keeps 8.4's data for its week", function () {
    [$root, $run] = mysqlFlowSandbox();
    mysqlFlowUpgraded($root);

    $said = $run(MysqlUpgrade::GO_BACK, '804', '800');

    expect($said)->toContain('coresmith-upgrade: done 8.0.46')
        ->and(mysqlFlowRead($root, 'var/lib/mysql/marker'))->toBe('from 8.0')
        ->and(mysqlFlowRead($root, 'var/lib/mysql-upgrade-804/marker'))->toBe('from 8.4')
        ->and(mysqlFlowRead($root, 'etc/apparmor.d/usr.sbin.mysqld'))->toBe('ubuntu')
        ->and(glob("{$root}/var/lib/mysql-upgrade-800*"))->toBe([])
        ->and(glob("{$root}/apt/*/*coresmith-mysql*"))->toBe([]);
    exec('rm -rf ' . escapeshellarg($root));
});

test("going back that Ubuntu's packages refuse starts 8.4 again on its own data, with the copy from 8.0 still kept", function () {
    [$root, $run] = mysqlFlowSandbox();
    mysqlFlowUpgraded($root, ['ubuntu-fails']);

    $said = $run(MysqlUpgrade::GO_BACK, '804', '800');

    expect($said)->toContain('coresmith-upgrade: install E: Ubuntu said no')->not->toContain('stuck')->not->toContain('down')
        ->and(mysqlFlowRead($root, 'state/runs'))->toStartWith('8.4.')
        ->and(mysqlFlowRead($root, 'var/lib/mysql/marker'))->toBe('from 8.4')
        ->and(mysqlFlowRead($root, 'var/lib/mysql-upgrade-800/marker'))->toBe('from 8.0')
        ->and(mysqlFlowRead($root, 'etc/apparmor.d/usr.sbin.mysqld'))->toBe('oracle');
    exec('rm -rf ' . escapeshellarg($root));
});

test("going back that leaves Ubuntu's 8.0 installed while Oracle's can't come back puts 8.0's data and settings with it, keeps 8.4's, stops and says so", function () {
    [$root, $run] = mysqlFlowSandbox();
    mysqlFlowUpgraded($root, ['ubuntu-breaks', 'oracle-fails']);

    $said = $run(MysqlUpgrade::GO_BACK, '804', '800');

    expect($said)->toContain('coresmith-upgrade: stuck 800 E: Oracle said no')->toContain('coresmith-upgrade: down')
        ->and(mysqlFlowRead($root, 'var/lib/mysql/marker'))->toBe('from 8.0')
        ->and(mysqlFlowRead($root, 'var/lib/mysql-upgrade-804/marker'))->toBe('from 8.4')
        ->and(mysqlFlowRead($root, 'etc/apparmor.d/usr.sbin.mysqld'))->toBe('ubuntu')
        ->and(is_file("{$root}/state/running"))->toBeFalse();
    exec('rm -rf ' . escapeshellarg($root));
});

test("on Rocky, an upgrade whose packages stay on 8.4 puts 8.4's data back with them, keeps the copy from 8.0, stops and says what dnf said", function () {
    [$root, $run] = mysqlFlowSandbox('rocky');
    mysqlFlowAt($root, '8.0.46', 'from 8.0', ['dnf-sticks']);

    $said = $run(MysqlUpgrade::UPGRADE, '800', '804');

    expect($said)->toContain('coresmith-upgrade: stuck 804 Error: dnf said no')->toContain('coresmith-upgrade: down')
        ->and(mysqlFlowRead($root, 'var/lib/mysql-upgrade-800/marker'))->toBe('from 8.0')
        ->and(glob("{$root}/var/lib/mysql-upgrade-804*"))->toBe([])
        ->and(is_file("{$root}/state/running"))->toBeFalse();
    exec('rm -rf ' . escapeshellarg($root));
});

test('on Rocky, an upgrade and going back still work end to end, with nothing of the copy left but what the week keeps', function () {
    [$root, $run] = mysqlFlowSandbox('rocky');
    mysqlFlowAt($root, '8.0.46', 'from 8.0');

    $up = $run(MysqlUpgrade::UPGRADE, '800', '804');
    $back = $run(MysqlUpgrade::GO_BACK, '804', '800');

    expect($up)->toContain('coresmith-upgrade: done 8.4.13')->and($back)->toContain('coresmith-upgrade: done 8.0.46')
        ->and(mysqlFlowRead($root, 'var/lib/mysql/marker'))->toBe('from 8.0')
        ->and(mysqlFlowRead($root, 'var/lib/mysql-upgrade-804/marker'))->toBe('from 8.4')
        ->and(glob("{$root}/var/lib/mysql-upgrade-800*"))->toBe([]);
    exec('rm -rf ' . escapeshellarg($root));
});

test("an upgrade whose data can't be moved back leaves both copies where they are and keeps MySQL from starting by itself", function () {
    [$root, $run] = mysqlFlowSandbox();
    mysqlFlowAt($root, '8.0.46-0ubuntu0.24.04.6', 'from 8.0', ['oracle-locks-folders']);

    $said = $run(MysqlUpgrade::UPGRADE, '800', '804');
    chmod("{$root}/var/lib", 0755);

    expect($said)->toContain('coresmith-upgrade: stuck data')->toContain('coresmith-upgrade: down')
        ->and(mysqlFlowRead($root, 'var/lib/mysql/marker'))->toBe('from 8.4')
        ->and(mysqlFlowRead($root, 'var/lib/mysql-upgrade-800/marker'))->toBe('from 8.0')
        ->and(is_file("{$root}/state/disabled"))->toBeTrue()
        ->and(is_file("{$root}/state/running"))->toBeFalse();
    exec('rm -rf ' . escapeshellarg($root));
});
