<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

function uninstallerPath(): string
{
    return base_path('scripts/uninstall.sh');
}

function uninstallerBody(): string
{
    return (string) file_get_contents(uninstallerPath());
}

function uninstallerTree(): string
{
    $base = realpath(sys_get_temp_dir()) . '/csx-' . bin2hex(random_bytes(4));
    test()->scratchFolders = [...test()->scratchFolders, $base];
    $files = [
        'opt/coresmith/shared/.env' => "APP_URL=https://panel.example.test\nDB_CONNECTION=sqlite\nDB_DATABASE={$base}/var/lib/coresmith/database.sqlite\nCORESMITH_REPOSITORY=\"https://git.example.test/coresmith.git\"\n",
        'opt/coresmith/shared/storage/app/private/backups/panel-20261101.sql.gz' => 'backup',
        'opt/coresmith/releases/1.0.0-abcdef0/VERSION' => "1.0.0\n",
        'etc/systemd/system/caddy.service.d/coresmith.conf' => "[Service]\n",
        'etc/systemd/system/coresmith-app-shop-web.service' => "[Service]\n",
        'etc/caddy/Caddyfile' => "{\n    admin localhost:2019\n}\n\nimport {$base}/etc/caddy/coresmith/panel.caddy\n",
        'etc/caddy/coresmith/panel.caddy' => "panel.example.test {\n}\n",
        'etc/caddy/caddy-config.json' => '{"apps":{}}',
        'etc/tmpfiles.d/coresmith-caddy.conf' => "d /run/caddy-admin 0750 caddy coresmith -\n",
        'run/caddy-admin/admin.sock' => '',
        'etc/php/8.5/fpm/pool.d/coresmith-panel.conf' => "[coresmith-panel]\n",
        'etc/php/8.5/fpm/pool.d/www.conf' => "[www]\n",
        'etc/fail2ban/jail.d/coresmith.conf' => "[coresmith]\n",
        'etc/fail2ban/filter.d/coresmith-login.conf' => "[Definition]\n",
        'etc/coresmith/env/.keep' => '',
        'var/log/coresmith-horizon.log' => 'log',
        'var/log/coresmith-install.log' => 'log',
        'var/log/syslog' => 'log',
        'var/coresmith/apps/.keep' => '',
        'root/.keep' => '',
        'usr/local/libexec/coresmith/this-machine' => "#!/bin/bash\n",
        'usr/local/libexec/coresmith/persist-caddy-config' => "#!/bin/bash\n",
        'var/lib/coresmith-this-machine/.keep' => '',
        'etc/systemd/system/coresmith-apps.slice' => "[Slice]\n",
        'etc/needrestart/conf.d/coresmith.conf' => "\$nrconf{override_rc}{qr(^redis-server\\.service\$)} = 0;\n",
        'etc/needrestart/conf.d/README.needrestart' => "Files ending with .conf\n",
    ];

    foreach (['coresmith-horizon.service', 'coresmith-reverb.service', 'coresmith-scheduler.service', 'coresmith-scheduler.timer', 'coresmith-update.service', 'coresmith-update.path', 'coresmith-address.service', 'coresmith-address.path', 'coresmith-this-machine.service', 'coresmith-this-machine.path'] as $unit) {
        $files["etc/systemd/system/{$unit}"] = "[Unit]\n";
    }

    foreach ($files as $path => $contents) {
        File::ensureDirectoryExists(dirname("{$base}/{$path}"));
        file_put_contents("{$base}/{$path}", $contents);
    }

    unlink("{$base}/var/coresmith/apps/.keep");
    unlink("{$base}/var/lib/coresmith-this-machine/.keep");
    chmod("{$base}/usr/local/libexec/coresmith/this-machine", 0755);
    File::ensureDirectoryExists("{$base}/var/lib/coresmith");
    (new Process(['sqlite3', "{$base}/var/lib/coresmith/database.sqlite", "create table users (email text); insert into users values ('owner@example.test');"]))->mustRun();

    return $base;
}

function runUninstaller(string $base, array $arguments, ?string $input = null, string $stubs = '', ?Closure $rewrite = null): Process
{
    preg_match('/^set -Eeuo pipefail\n(.*?)^if \[ -t 1 \]/ms', uninstallerBody(), $settings);
    preg_match_all('/^[a-z0-9_]+\(\) \{\n.*?^\}$/ms', uninstallerBody(), $functions);

    $variables = preg_replace(['#="/#', '# /(?=[a-z])#'], ['="' . $base . '/', ' ' . $base . '/'], $settings[1]);
    $calls = escapeshellarg("{$base}/calls.log");
    $script = "set -Eeuo pipefail\n{$variables}\n"
        . "RED=''; GREEN=''; YELLOW=''; CYAN=''; NC=''\n"
        . "log() { printf '%s\\n' \"\$1\"; }\nsuccess() { printf '%s\\n' \"\$1\"; }\nwarn() { printf '%s\\n' \"\$1\"; }\n"
        . "systemctl() { printf 'systemctl %s\\n' \"\$*\" >>{$calls}; if [ \"\$*\" = 'start coresmith-this-machine.service' ]; then printf '{\"id\":\"uninstall\",\"ok\":true}\\n' >\"\$THIS_MACHINE_DIR/result.json\"; fi; }\n"
        . "git() { printf 'git %s\\n' \"\$*\" >>{$calls}; }\n"
        . "userdel() { printf 'userdel %s\\n' \"\$*\" >>{$calls}; }\n"
        . "id() { if [ \"\$1\" = \"-u\" ]; then printf '0\\n'; fi; }\n"
        . $stubs . "\n"
        . implode("\n", $functions[0]) . "\nmain \"\$@\"\n";

    $process = new Process(['bash', '-c', $rewrite === null ? $script : $rewrite($script), 'uninstall.sh', ...$arguments], null, null, $input);
    $process->run();

    return $process;
}

function uninstallerCalls(string $base): array
{
    return array_values(array_filter(explode("\n", (string) @file_get_contents("{$base}/calls.log")), fn(string $line) => $line !== ''));
}

function uninstallerSaved(string $base): ?string
{
    return glob("{$base}/root/coresmith-uninstalled-*")[0] ?? null;
}

beforeEach(function () {
    $this->scratchFolders = [];
});

afterEach(function () {
    foreach ($this->scratchFolders as $folder) {
        File::deleteDirectory($folder);
    }
});

test('the uninstaller exists and is executable', function () {
    expect(is_executable(uninstallerPath()))->toBeTrue()
        ->and(uninstallerBody())->toStartWith("#!/usr/bin/env bash\n# Copyright 2026 Monoven Ltd. All rights reserved.\n");
});

test('the uninstaller is valid bash', function () {
    $process = new Process(['/bin/bash', '-n', uninstallerPath()]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});

test('the uninstaller passes shellcheck', function () {
    if ((new ExecutableFinder)->find('shellcheck') === null) {
        $this->markTestSkipped('shellcheck is not installed on this machine; CI installs it.');
    }

    $process = new Process(['shellcheck', '-S', 'style', uninstallerPath()]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput());
});

test('help is printed without touching the machine', function () {
    $process = new Process(['bash', uninstallerPath(), '--help']);
    $process->run();

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toContain('--yes')
        ->and($process->getOutput())->toContain('--purge');
});

test('it refuses an option it does not understand', function () {
    $process = new Process(['bash', uninstallerPath(), '--everything']);
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('Unknown option: --everything.');
});

test('it stops before doing anything when not run as root', function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('This test asserts the non-root path and cannot run as root.');
    }

    $process = new Process(['bash', uninstallerPath(), '--yes']);
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('Run the uninstaller as root: sudo bash uninstall.sh');
});

test('everything the installer creates, the uninstaller removes', function () {
    $installer = (string) file_get_contents(base_path('scripts/install.sh'));
    $pairs = [
        'coresmith-horizon.service' => 'coresmith-horizon.service',
        'coresmith-reverb.service' => 'coresmith-reverb.service',
        'coresmith-scheduler.service' => 'coresmith-scheduler.service',
        'coresmith-scheduler.timer' => 'coresmith-scheduler.timer',
        'coresmith-update.service' => 'coresmith-update.service',
        'coresmith-update.path' => 'coresmith-update.path',
        'coresmith-address.service' => 'coresmith-address.service',
        'coresmith-address.path' => 'coresmith-address.path',
        'coresmith-this-machine.service' => 'coresmith-this-machine.service',
        'coresmith-this-machine.path' => 'coresmith-this-machine.path',
        '/usr/local/libexec/coresmith/this-machine' => '/usr/local/libexec/coresmith/this-machine',
        '/usr/local/libexec/coresmith/persist-caddy-config' => '/usr/local/libexec/coresmith/persist-caddy-config',
        '/var/lib/coresmith-this-machine' => '/var/lib/coresmith-this-machine',
        '/usr/local/libexec/coresmith/uninstall' => '/usr/local/libexec/coresmith/uninstall',
        '/var/lib/coresmith-uninstall' => '/var/lib/coresmith-uninstall',
        '/etc/systemd/system/coresmith-apps.slice' => '/etc/systemd/system/coresmith-apps.slice',
        'caddy.service.d/coresmith.conf' => 'caddy.service.d/coresmith.conf',
        '/etc/caddy/coresmith' => '/etc/caddy/coresmith',
        '/etc/caddy/panel.caddy' => '/etc/caddy/panel.caddy',
        '/etc/tmpfiles.d/coresmith-caddy.conf' => '/etc/tmpfiles.d/coresmith-caddy.conf',
        '/run/caddy-admin' => '/run/caddy-admin',
        'coresmith-panel.conf' => 'coresmith-panel.conf',
        '/etc/fail2ban/jail.d/coresmith.conf' => '/etc/fail2ban/jail.d/coresmith.conf',
        '/etc/fail2ban/filter.d/coresmith-login.conf' => '/etc/fail2ban/filter.d/coresmith-login.conf',
        '/etc/needrestart/conf.d/coresmith.conf' => '/etc/needrestart/conf.d/coresmith.conf',
        'safe.directory' => 'safe.directory',
        '/opt/coresmith' => '/opt/coresmith',
        '/var/lib/coresmith' => '/var/lib/coresmith',
        '/var/log/coresmith-' => '/var/log/coresmith-',
        'useradd' => 'userdel',
    ];

    foreach ($pairs as $created => $removed) {
        expect($installer)->toContain($created)
            ->and(uninstallerBody())->toContain($removed);
    }
});

test('every unit file the installer writes is one the uninstaller stops', function () {
    preg_match_all('#/etc/systemd/system/(coresmith-[a-z-]+\.(?:service|timer|path))#', (string) file_get_contents(base_path('scripts/install.sh')), $written);
    preg_match('/^UNITS="([^"]+)"$/m', uninstallerBody(), $stopped);

    expect(array_unique($written[1]))->not->toBeEmpty()
        ->and(array_diff(array_unique($written[1]), explode(' ', $stopped[1] ?? '')))->toBe([]);
});

test('the uninstaller never touches the units of deployed apps', function () {
    foreach (['coresmith-*.service', 'coresmith-*.timer', 'coresmith-*.path', 'coresmith-app-'] as $glob) {
        expect(uninstallerBody())->not->toContain($glob);
    }
});

test('the uninstaller removes the panel and keeps a copy of its data', function () {
    $base = uninstallerTree();

    $process = runUninstaller($base, ['--yes']);
    $saved = uninstallerSaved($base);
    $calls = uninstallerCalls($base);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($saved)->not->toBeNull()
        ->and(substr(sprintf('%o', fileperms((string) $saved)), -3))->toBe('700')
        ->and(file_get_contents("{$saved}/.env"))->toContain('CORESMITH_REPOSITORY=')
        ->and(file_get_contents("{$saved}/backups/panel-20261101.sql.gz"))->toBe('backup')
        ->and(trim((new Process(['sqlite3', "{$saved}/database.sqlite", 'select email from users']))->mustRun()->getOutput()))->toBe('owner@example.test')
        ->and(file_get_contents("{$saved}/Caddyfile"))->toContain('import ')
        ->and(file_get_contents("{$base}/etc/caddy/Caddyfile"))->toBe("{\n    admin localhost:2019\n}\n")
        ->and(is_file("{$base}/etc/php/8.5/fpm/pool.d/www.conf"))->toBeTrue()
        ->and(is_file("{$base}/var/log/syslog"))->toBeTrue()
        ->and(is_file("{$base}/etc/systemd/system/coresmith-app-shop-web.service"))->toBeTrue()
        ->and(is_file("{$base}/etc/needrestart/conf.d/README.needrestart"))->toBeTrue();

    foreach ([
        'opt/coresmith', 'var/lib/coresmith', 'var/coresmith', 'etc/coresmith', 'etc/caddy/coresmith', 'etc/caddy/caddy-config.json',
        'etc/tmpfiles.d/coresmith-caddy.conf', 'run/caddy-admin',
        'etc/systemd/system/caddy.service.d', 'etc/php/8.5/fpm/pool.d/coresmith-panel.conf', 'etc/fail2ban/jail.d/coresmith.conf',
        'etc/fail2ban/filter.d/coresmith-login.conf', 'var/log/coresmith-horizon.log', 'var/log/coresmith-install.log',
        'etc/systemd/system/coresmith-horizon.service', 'etc/systemd/system/coresmith-reverb.service', 'etc/systemd/system/coresmith-scheduler.service',
        'etc/systemd/system/coresmith-scheduler.timer', 'etc/systemd/system/coresmith-update.service', 'etc/systemd/system/coresmith-update.path',
        'etc/systemd/system/coresmith-address.service', 'etc/systemd/system/coresmith-address.path',
        'etc/systemd/system/coresmith-this-machine.service', 'etc/systemd/system/coresmith-this-machine.path',
        'etc/systemd/system/coresmith-apps.slice', 'usr/local/libexec/coresmith', 'var/lib/coresmith-this-machine',
        'etc/needrestart/conf.d/coresmith.conf',
    ] as $path) {
        expect(file_exists("{$base}/{$path}"))->toBeFalse("{$path} is still there");
    }

    expect(array_slice($calls, 0, 2))->toBe(['systemctl stop coresmith-update.path', 'systemctl disable coresmith-update.path'])
        ->and($calls)->toContain('systemctl stop coresmith-horizon.service')
        ->and($calls)->toContain('systemctl disable coresmith-scheduler.timer')
        ->and($calls)->toContain('systemctl daemon-reload')
        ->and($calls)->toContain('systemctl start coresmith-this-machine.service')
        ->and($process->getOutput())->toContain("Took Coresmith's key and sshd rule off this machine")
        ->and($calls)->toContain('systemctl reload caddy')
        ->and($calls)->toContain('systemctl restart php8.5-fpm')
        ->and($calls)->toContain('systemctl restart fail2ban')
        ->and($calls)->toContain('git config --system --fixed-value --unset-all safe.directory https://git.example.test/coresmith.git')
        ->and($calls)->toContain('git config --system --fixed-value --unset-all safe.directory https://git.example.test/coresmith.git/.git')
        ->and($calls)->toContain("git config --system --fixed-value --unset-all safe.directory {$base}/opt/coresmith/app")
        ->and(end($calls))->toBe('userdel coresmith')
        ->and($process->getOutput())->toContain('Coresmith is removed from this server.')
        ->and($process->getOutput())->toContain("A copy of its .env, backups and database is in {$saved}.")
        ->and($process->getOutput())->toContain('Caddy, Redis, PHP, Node.js, Bun, Composer and any database server are still installed, as other software may use them.')
        ->and($process->getOutput())->toContain('Firewall rules for SSH, 80 and 443 are unchanged.')
        ->and($process->getOutput())->toContain('Servers Coresmith managed keep running. Its public key stays in their authorized_keys until you remove it.')
        ->and($process->getOutput())->not->toContain('—');
});

test('an install from before the site moved into its own directory is cleaned up too', function () {
    $base = uninstallerTree();
    File::deleteDirectory("{$base}/etc/caddy/coresmith");
    file_put_contents("{$base}/etc/caddy/panel.caddy", "panel.example.test {\n}\n");
    file_put_contents("{$base}/etc/caddy/Caddyfile", "{\n    admin localhost:2019\n}\n\nimport {$base}/etc/caddy/panel.caddy\n");

    $process = runUninstaller($base, ['--yes']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(file_exists("{$base}/etc/caddy/panel.caddy"))->toBeFalse()
        ->and(file_get_contents("{$base}/etc/caddy/Caddyfile"))->toBe("{\n    admin localhost:2019\n}\n");
});

test('apps deployed on this machine keep running', function () {
    $base = uninstallerTree();
    mkdir("{$base}/var/coresmith/apps/shop");

    $process = runUninstaller($base, ['--yes']);
    $calls = uninstallerCalls($base);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(is_dir("{$base}/var/coresmith/apps/shop"))->toBeTrue()
        ->and(is_dir("{$base}/etc/coresmith/env"))->toBeTrue()
        ->and(is_file("{$base}/etc/caddy/caddy-config.json"))->toBeTrue()
        ->and(is_file("{$base}/etc/systemd/system/caddy.service.d/coresmith.conf"))->toBeTrue()
        ->and(is_file("{$base}/etc/tmpfiles.d/coresmith-caddy.conf"))->toBeTrue()
        ->and(is_file("{$base}/etc/systemd/system/coresmith-apps.slice"))->toBeTrue()
        ->and(file_get_contents("{$base}/etc/caddy/Caddyfile"))->toBe("{\n    admin unix/{$base}/run/caddy-admin/admin.sock|0222\n}\n")
        ->and(file_exists("{$base}/opt/coresmith"))->toBeFalse()
        ->and(file_exists("{$base}/etc/caddy/coresmith"))->toBeFalse()
        ->and($calls)->toContain('systemctl restart caddy')
        ->and($calls)->not->toContain('systemctl reload caddy')
        ->and($calls)->not->toContain('userdel coresmith')
        ->and($process->getOutput())->toContain("Apps are still deployed on this machine under {$base}/var/coresmith/apps (shop). They are left running; remove them yourself if you no longer need them.")
        ->and($process->getOutput())->toContain('Kept for the apps still deployed here:');
});

test('--purge keeps no copy', function () {
    $base = uninstallerTree();

    $process = runUninstaller($base, ['--yes', '--purge']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(uninstallerSaved($base))->toBeNull()
        ->and(file_exists("{$base}/opt/coresmith"))->toBeFalse()
        ->and($process->getOutput())->not->toContain('A copy of its');
});

test('a Caddyfile that does not import the panel is left alone', function () {
    $base = uninstallerTree();
    file_put_contents("{$base}/etc/caddy/Caddyfile", "shop.example.test {\n}\n");

    $process = runUninstaller($base, ['--yes']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(file_get_contents("{$base}/etc/caddy/Caddyfile"))->toBe("shop.example.test {\n}\n");
});

test('nothing is removed until uninstall is typed', function () {
    $base = uninstallerTree();

    $process = runUninstaller($base, [], "yes\n");

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain("This removes Coresmith from this server: its services, its Caddy site, PHP-FPM pool and fail2ban jail, {$base}/opt/coresmith, {$base}/var/lib/coresmith, its logs and the coresmith user.\nCoresmith's key comes off each server it can reach. The servers, and everything on them, keep running.\nA copy of its .env, backups and database is saved under {$base}/root first.\n")
        ->and($process->getOutput())->toContain('Type uninstall to remove Coresmith from this server:')
        ->and($process->getErrorOutput())->toContain('Nothing was removed.')
        ->and(is_dir("{$base}/opt/coresmith"))->toBeTrue()
        ->and(uninstallerCalls($base))->toBe([]);

    $confirmed = runUninstaller($base, [], "uninstall\n");

    expect($confirmed->getExitCode())->toBe(0, $confirmed->getErrorOutput() . $confirmed->getOutput())
        ->and(file_exists("{$base}/opt/coresmith"))->toBeFalse();
});

test('a panel on PostgreSQL is told its database stays on its server', function () {
    $base = uninstallerTree();
    file_put_contents("{$base}/opt/coresmith/shared/.env", "DB_CONNECTION=pgsql\nDB_DATABASE=coresmith\n");

    $process = runUninstaller($base, ['--yes']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($process->getOutput())->toContain('Its PostgreSQL database coresmith is still on its database server. Drop it if you no longer need it.')
        ->and(uninstallerCalls($base))->toContain('git config --system --fixed-value --unset-all safe.directory https://github.com/monoventech/coresmith.git');
});

test('a coresmith user that cannot be removed is reported, not fatal', function () {
    preg_match('/^remove_user\(\) \{\n.*?^\}$/ms', uninstallerBody(), $function);
    $script = "set -Eeuo pipefail\nAPPS=''\nid() { return 0; }\n"
        . "userdel() { printf 'userdel: user coresmith is currently used by process 42' >&2; return 1; }\n"
        . "success() { printf '%s\\n' \"\$1\"; }\nwarn() { printf '%s\\n' \"\$1\"; }\n"
        . "{$function[0]}\nremove_user\nprintf 'carried on\\n'\n";
    $process = new Process(['bash', '-c', $script]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("Couldn't remove the coresmith user: userdel: user coresmith is currently used by process 42.\ncarried on\n");
});

test('the question says the coresmith user stays while apps deployed here use it', function () {
    $base = uninstallerTree();
    mkdir("{$base}/var/coresmith/apps/shop");

    $process = runUninstaller($base, [], "no\n");

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain("This removes Coresmith from this server: its services, its Caddy site, PHP-FPM pool and fail2ban jail, {$base}/opt/coresmith, {$base}/var/lib/coresmith and its logs.\n")
        ->and($process->getOutput())->toContain("Apps deployed here (shop) keep running, with {$base}/var/coresmith, {$base}/etc/coresmith and the coresmith user.\n")
        ->and(is_dir("{$base}/opt/coresmith"))->toBeTrue();
});

test('with --purge the question promises no copy', function () {
    $base = uninstallerTree();

    $process = runUninstaller($base, ['--purge'], "no\n");

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain('its logs and the coresmith user.')
        ->and($process->getOutput())->not->toContain('A copy of its');
});

test('saying no gives the panel back anything a root run left in its storage', function () {
    $base = uninstallerTree();
    $calls = escapeshellarg("{$base}/calls.log");
    $uid = posix_geteuid();

    $process = runUninstaller($base, [], "no\n", "chown() { printf 'chown %s\\n' \"\$*\" >>{$calls}; }", fn(string $script): string => str_replace(' -uid 0 ', " -uid {$uid} ", $script));
    $storage = "{$base}/opt/coresmith/shared/storage";

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('Nothing was removed.')
        ->and(uninstallerCalls($base))->toBe([
            "chown -h coresmith:coresmith {$storage}",
            "chown -h coresmith:coresmith {$storage}/app",
            "chown -h coresmith:coresmith {$storage}/app/private",
            "chown -h coresmith:coresmith {$storage}/app/private/backups",
            "chown -h coresmith:coresmith {$storage}/app/private/backups/panel-20261101.sql.gz",
        ])
        ->and(is_dir("{$base}/opt/coresmith"))->toBeTrue();
});

test('only files root owns are given back to the panel', function () {
    $base = uninstallerTree();
    $calls = escapeshellarg("{$base}/calls.log");

    $process = runUninstaller($base, [], "no\n", "chown() { printf 'chown %s\\n' \"\$*\" >>{$calls}; }");

    expect($process->getExitCode())->toBe(1)
        ->and(uninstallerCalls($base))->toBe([]);
});

test('the app and config folders older installers created are still removed, unless apps are deployed there', function () {
    expect(preg_replace("/<<-'UNINSTALLER'\n.*?\n\tUNINSTALLER\n/s", '', (string) file_get_contents(base_path('scripts/install.sh'))))->not->toContain('/var/coresmith')
        ->and(uninstallerBody())->toContain('APPS_DIR="/var/coresmith"')
        ->and(uninstallerBody())->toContain('CONFIG_DIR="/etc/coresmith"')
        ->and(uninstallerBody())->toContain('rm -rf "${APPS_DIR:?}" "${CONFIG_DIR:?}"');
});

test('the key Coresmith used on this machine comes off through the helper, after its services stop and before the helper goes', function () {
    $base = uninstallerTree();
    $stubs = "systemctl() { printf 'systemctl %s\\n' \"\$*\" >>" . escapeshellarg("{$base}/calls.log") . "; if [ \"\$*\" = 'start coresmith-this-machine.service' ]; then printf 'request %s\\n' \"\$(cat \"\$THIS_MACHINE_DIR/request\")\" >>" . escapeshellarg("{$base}/calls.log") . "; printf '{\"id\":\"uninstall\",\"ok\":true}\\n' >\"\$THIS_MACHINE_DIR/result.json\"; fi; }";

    $process = runUninstaller($base, ['--yes'], null, $stubs);
    $calls = uninstallerCalls($base);
    $asked = array_search('systemctl start coresmith-this-machine.service', $calls, true);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($asked)->toBeInt()
        ->and($calls[$asked + 1] ?? null)->toBe('request uninstall remove')
        ->and(array_search('systemctl stop coresmith-this-machine.path', $calls, true))->toBeLessThan($asked)
        ->and(array_search('systemctl daemon-reload', $calls, true))->toBeGreaterThan($asked)
        ->and(file_exists("{$base}/usr/local/libexec/coresmith/this-machine"))->toBeFalse();
});

test("a helper that couldn't take the key off says what to take off by hand, and the uninstall carries on", function () {
    $base = uninstallerTree();
    $stubs = "systemctl() { printf 'systemctl %s\\n' \"\$*\" >>" . escapeshellarg("{$base}/calls.log") . "; if [ \"\$*\" = 'start coresmith-this-machine.service' ]; then printf '{\"id\":\"uninstall\",\"ok\":false,\"error\":\"sshd refused the new settings.\"}\\n' >\"\$THIS_MACHINE_DIR/result.json\"; fi; }";

    $process = runUninstaller($base, ['--yes'], null, $stubs);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($process->getOutput())->toContain("Couldn't take Coresmith's key off this machine. Remove the coresmith-this-machine lines from /root/.ssh/authorized_keys and /etc/ssh/sshd_config, and delete /etc/ssh/sshd_config.d/00-coresmith-local.conf.")
        ->and($process->getOutput())->not->toContain("Took Coresmith's key and sshd rule off this machine")
        ->and($process->getOutput())->toContain('Coresmith is removed from this server.');
});

test('an install from before the helper has no key on this machine to take off', function () {
    $base = uninstallerTree();
    unlink("{$base}/usr/local/libexec/coresmith/this-machine");

    $process = runUninstaller($base, ['--yes']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(uninstallerCalls($base))->not->toContain('systemctl start coresmith-this-machine.service')
        ->and($process->getOutput())->not->toContain('off this machine');
});

test('the request to take the key off replaces a link planted in its place rather than writing through it', function () {
    $base = uninstallerTree();
    file_put_contents("{$base}/target", "untouched\n");
    symlink("{$base}/target", "{$base}/var/lib/coresmith-this-machine/request");
    $stubs = "systemctl() { printf 'systemctl %s\\n' \"\$*\" >>" . escapeshellarg("{$base}/calls.log") . "; if [ \"\$*\" = 'start coresmith-this-machine.service' ]; then { [ -L \"\$THIS_MACHINE_DIR/request\" ] && echo 'request link'; printf 'request %s\\n' \"\$(cat \"\$THIS_MACHINE_DIR/request\")\"; } >>" . escapeshellarg("{$base}/calls.log") . '; fi; }';

    $process = runUninstaller($base, ['--yes'], null, $stubs);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(file_get_contents("{$base}/target"))->toBe("untouched\n")
        ->and(uninstallerCalls($base))->toContain('request uninstall remove')
        ->and(uninstallerCalls($base))->not->toContain('request link');
});

test("Coresmith's settings for the services it relied on go with it, but Caddy still restarts after a crash while it serves apps", function (bool $apps, array $kept) {
    $base = uninstallerTree();

    if ($apps) {
        mkdir("{$base}/var/coresmith/apps/shop");
    }

    $units = "{$base}/etc/systemd/system";

    foreach (['caddy', 'php-fpm', 'valkey'] as $service) {
        File::ensureDirectoryExists("{$units}/{$service}.service.d");
        file_put_contents("{$units}/{$service}.service.d/coresmith-selinux.conf", "[Service]\n");
        file_put_contents("{$units}/{$service}.service.d/coresmith-restart.conf", "[Service]\nRestart=always\n");
    }

    $process = runUninstaller($base, ['--yes']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(array_map(fn(string $file): string => str($file)->after("{$units}/")->toString(), [...glob("{$units}/*.service.d/coresmith-selinux.conf"), ...glob("{$units}/*.service.d/coresmith-restart.conf")]))->toBe($kept);
})->with([
    'apps left' => [true, ['caddy.service.d/coresmith-restart.conf']],
    'none left' => [false, []],
]);

function uninstallerManagedCaddy(string $base): string
{
    mkdir("{$base}/var/coresmith/apps/shop");
    file_put_contents("{$base}/etc/systemd/system/caddy.service.d/coresmith.conf", "[Service]\nExecStart=\nExecStart=/usr/bin/caddy run --environ --config /etc/caddy/caddy-config.json\n");
    File::ensureDirectoryExists("{$base}/usr/local/libexec/coresmith");
    file_put_contents("{$base}/usr/local/libexec/coresmith/persist-caddy-config", "#!/bin/sh\nprintf 'persist\\n' >>" . escapeshellarg("{$base}/calls.log") . "\n");
    chmod("{$base}/usr/local/libexec/coresmith/persist-caddy-config", 0755);

    return "curl() { printf 'curl %s\\n' \"\$*\" >>" . escapeshellarg("{$base}/calls.log") . "; case \"\$*\" in *automation/policies) printf '[{\"@id\":\"app-01-tls\",\"subjects\":[\"shop.example.com\"]},{\"@id\":\"coresmith-site-tls\"},{\"@id\":\"coresmith-site-tls-2\"},{\"@id\":\"coresmith-any-tls\",\"on_demand\":true}]' ;; esac; }";
}

test("on Coresmith's own machine, uninstalling takes only Coresmith out of Caddy and saves the rest, so the apps keep serving", function () {
    $base = uninstallerTree();
    $stubs = uninstallerManagedCaddy($base);

    $process = runUninstaller($base, ['--yes'], null, $stubs);
    $calls = uninstallerCalls($base);
    $socket = "--unix-socket {$base}/run/caddy-admin/admin.sock";
    $deleted = collect($calls)->filter(fn(string $call) => str_contains($call, '-X DELETE'))->map(fn(string $call) => preg_replace('#^.*http://localhost#', '', $call))->values()->all();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($deleted)->toBe([
            '/id/coresmith-site', '/id/coresmith-any', '/id/coresmith-site-tls', '/id/coresmith-site-tls-2', '/id/coresmith-any-tls',
            '/config/apps/http/servers/coresmith-internal', '/config/apps/tls/automation/on_demand', '/config/logging/logs/coresmith',
        ])
        ->and($calls)->toContain("curl -fsS --max-time 30 {$socket} -X DELETE http://localhost/id/coresmith-site")
        ->and(array_search('persist', $calls, true))->toBeGreaterThan(array_search("curl -fsS --max-time 30 {$socket} -X DELETE http://localhost/config/logging/logs/coresmith", $calls, true))
        ->and(array_search('systemctl restart caddy', $calls, true))->toBeGreaterThan(array_search('persist', $calls, true))
        ->and($process->getOutput())->toContain("Took Coresmith's routes out of Caddy, which keeps serving the apps");
});

test("a Caddy config that couldn't be saved after Coresmith left it says how to save it", function () {
    $base = uninstallerTree();
    $stubs = uninstallerManagedCaddy($base);
    file_put_contents("{$base}/usr/local/libexec/coresmith/persist-caddy-config", "#!/bin/sh\nexit 1\n");

    $process = runUninstaller($base, ['--yes'], null, $stubs);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($process->getOutput())->toContain("Took Coresmith's routes out of Caddy, but couldn't save its config. Run curl --unix-socket {$base}/run/caddy-admin/admin.sock http://localhost/config/ > {$base}/etc/caddy/caddy-config.json so a restart keeps it.");
});

test("where Caddy runs Coresmith's own Caddyfile, or nothing is left for apps, the uninstaller never takes routes out through Caddy's API", function (bool $apps, string $dropIn) {
    $base = uninstallerTree();
    $stubs = uninstallerManagedCaddy($base);

    if (!$apps) {
        rmdir("{$base}/var/coresmith/apps/shop");
    }

    file_put_contents("{$base}/etc/systemd/system/caddy.service.d/coresmith.conf", $dropIn);

    $process = runUninstaller($base, ['--yes'], null, $stubs);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(collect(uninstallerCalls($base))->filter(fn(string $call) => str_contains($call, '-X DELETE'))->all())->toBe([]);
})->with([
    'apps, Caddyfile' => [true, "[Service]\n"],
    'no apps, managed config' => [false, "[Service]\nExecStart=\nExecStart=/usr/bin/caddy run --environ --config /etc/caddy/caddy-config.json\n"],
]);

function uninstallerRequest(string $base, string $line): string
{
    $folder = "{$base}/var/lib/coresmith-uninstall";
    File::ensureDirectoryExists($folder);
    file_put_contents("{$folder}/request", $line);

    return $folder;
}

function uninstallerAnswer(string $base): ?array
{
    $answer = json_decode((string) @file_get_contents("{$base}/run/coresmith-uninstall/result.json"), true);

    return is_array($answer) ? $answer : null;
}

function uninstallerReleasing(string $base, int $exit = 0): string
{
    File::ensureDirectoryExists("{$base}/opt/coresmith/app");
    file_put_contents("{$base}/opt/coresmith/app/artisan", "<?php\n");
    $calls = escapeshellarg("{$base}/calls.log");

    return "runuser() { printf 'runuser %s\\n' \"\$*\" >>{$calls}; "
        . "if [ -f \"\$ANSWER_DIR/status.json\" ]; then printf 'status %s %s\\n' \"\$(ls -l \"\$ANSWER_DIR/status.json\" | cut -c1-10)\" \"\$(cat \"\$ANSWER_DIR/status.json\")\" >>{$calls}; fi; "
        . "printf '%s\\n' \"Took Coresmith's key off anvil-01.\" \"Couldn't reach outpost-02. Remove the line ending in coresmith@outpost-02 from /root/.ssh/authorized_keys there.\" \"Took Coresmith's key off 1 of 2 servers.\"; return {$exit}; }";
}

test('a ping is answered without removing anything, in a folder only root can write', function () {
    $base = uninstallerTree();
    $folder = uninstallerRequest($base, "abc123 ping\n");
    File::ensureDirectoryExists("{$base}/elsewhere");
    symlink("{$base}/elsewhere", "{$folder}/result.json");

    $process = runUninstaller($base, ['--request', $folder]);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(uninstallerAnswer($base))->toBe(['id' => 'abc123', 'ok' => true])
        ->and(substr(sprintf('%o', fileperms("{$base}/run/coresmith-uninstall")), -3))->toBe('755')
        ->and(glob("{$base}/elsewhere/{,.}*", GLOB_BRACE) ?: [])->toBe(["{$base}/elsewhere/.", "{$base}/elsewhere/.."])
        ->and(is_dir("{$base}/opt/coresmith"))->toBeTrue()
        ->and(uninstallerCalls($base))->toBe([])
        ->and(file_exists("{$folder}/request"))->toBeFalse();
});

test('anything but a ping or an uninstall request is refused and answered', function (string $request) {
    $base = uninstallerTree();
    $folder = uninstallerRequest($base, $request);

    $process = runUninstaller($base, ['--request', $folder]);

    expect($process->getExitCode())->toBe(1)
        ->and(uninstallerAnswer($base)['ok'] ?? null)->toBeFalse()
        ->and(uninstallerAnswer($base)['error'] ?? null)->toBe("The request wasn't one Coresmith's uninstaller accepts, so nothing changed.")
        ->and(is_dir("{$base}/opt/coresmith"))->toBeTrue()
        ->and(uninstallerCalls($base))->toBe([])
        ->and(file_exists("{$folder}/request"))->toBeFalse();
})->with([
    'an extra option' => ["abc123 uninstall --purge\n"],
    'a command' => ["abc123 rm -rf /\n"],
    'a path for an id' => ["../x ping\n"],
    'nothing' => [''],
    'two spaces' => ["abc123  ping\n"],
    'an id too long' => [str_repeat('a', 65) . " ping\n"],
]);

test('a request that is a link is refused and never read', function () {
    $base = uninstallerTree();
    $folder = "{$base}/var/lib/coresmith-uninstall";
    File::ensureDirectoryExists($folder);
    file_put_contents("{$base}/secret", "abc123 uninstall\n");
    symlink("{$base}/secret", "{$folder}/request");

    $process = runUninstaller($base, ['--request', $folder]);

    expect($process->getExitCode())->toBe(1)
        ->and(uninstallerAnswer($base))->toBe(['id' => '', 'ok' => false, 'error' => "The request wasn't one Coresmith's uninstaller accepts, so nothing changed."])
        ->and(is_link("{$folder}/request"))->toBeFalse()
        ->and(file_get_contents("{$base}/secret"))->toBe("abc123 uninstall\n")
        ->and(is_dir("{$base}/opt/coresmith"))->toBeTrue();
});

test('requests are only taken from the folder the installer made for them', function () {
    $base = uninstallerTree();
    File::ensureDirectoryExists("{$base}/tmp/elsewhere");
    file_put_contents("{$base}/tmp/elsewhere/request", "abc123 uninstall\n");

    $process = runUninstaller($base, ['--request', "{$base}/tmp/elsewhere"]);

    expect($process->getExitCode())->toBe(1)
        ->and(is_dir("{$base}/opt/coresmith"))->toBeTrue()
        ->and(file_exists("{$base}/tmp/elsewhere/request"))->toBeTrue();
});

test('an uninstall request removes Coresmith without asking, writing its progress where only root can write and Coresmith can read', function () {
    $base = uninstallerTree();
    $folder = uninstallerRequest($base, "abc123 uninstall\n");
    File::ensureDirectoryExists("{$base}/outside");
    symlink("{$base}/outside", "{$folder}/status.json");
    symlink("{$base}/outside", "{$folder}/result.json");

    $process = runUninstaller($base, ['--request', $folder], stubs: uninstallerReleasing($base));
    $calls = uninstallerCalls($base);
    $status = collect($calls)->first(fn(string $call): bool => str_starts_with($call, 'status '));
    $saved = uninstallerSaved($base);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($status)->toBe('status -rw-r--r-- {"id":"abc123","stage":"releasing","saved":"' . $saved . '"}')
        ->and(glob("{$base}/outside/*") ?: [])->toBe([])
        ->and(glob("{$base}/outside/.*") ?: [])->toBe(["{$base}/outside/.", "{$base}/outside/.."])
        ->and(is_dir("{$base}/opt/coresmith"))->toBeFalse()
        ->and($saved)->not->toBeNull();
});

test('the key step runs as the coresmith user after the copy is saved and before anything stops', function () {
    $base = uninstallerTree();

    $process = runUninstaller($base, ['--yes'], stubs: uninstallerReleasing($base));
    $calls = uninstallerCalls($base);
    $release = array_search("runuser -u coresmith -- php {$base}/opt/coresmith/app/artisan coresmith:release-servers --no-interaction", $calls, true);
    $stop = array_search('systemctl stop coresmith-update.path', $calls, true);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($release)->toBeInt()
        ->and($stop)->toBeInt()
        ->and($release)->toBeLessThan($stop)
        ->and($process->getOutput())->toContain("Took Coresmith's key off 1 of 2 servers.")
        ->and($process->getOutput())->toContain("Couldn't reach outpost-02. Remove the line ending in coresmith@outpost-02 from /root/.ssh/authorized_keys there.")
        ->and($process->getOutput())->not->toContain('Its public key stays in their authorized_keys');
});

test('a request writes what Coresmith released where Coresmith can read it', function () {
    $base = uninstallerTree();
    $folder = uninstallerRequest($base, "abc123 uninstall\n");

    runUninstaller($base, ['--request', $folder], stubs: uninstallerReleasing($base));

    expect(uninstallerCalls($base))->toContain("runuser -u coresmith -- php {$base}/opt/coresmith/app/artisan coresmith:release-servers --no-interaction --report={$folder}/released.json");
});

test('when the key step cannot run, removal carries on and says the keys stayed', function () {
    $base = uninstallerTree();

    $process = runUninstaller($base, ['--yes'], stubs: uninstallerReleasing($base, exit: 1));

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($process->getOutput())->toContain("Couldn't take Coresmith's key off its servers.")
        ->and($process->getOutput())->toContain('Servers Coresmith managed keep running. Its public key stays in their authorized_keys until you remove it.')
        ->and(is_dir("{$base}/opt/coresmith"))->toBeFalse();
});

test('the uninstaller never stops its own service, takes its path unit down first and removes both', function () {
    $base = uninstallerTree();
    file_put_contents("{$base}/etc/systemd/system/coresmith-uninstall.service", "[Unit]\n");
    file_put_contents("{$base}/etc/systemd/system/coresmith-uninstall.path", "[Unit]\n");

    runUninstaller($base, ['--yes']);
    $calls = uninstallerCalls($base);

    expect($calls)->toContain('systemctl stop coresmith-uninstall.path')
        ->and($calls)->toContain('systemctl disable coresmith-uninstall.path')
        ->and($calls)->not->toContain('systemctl stop coresmith-uninstall.service')
        ->and(file_exists("{$base}/etc/systemd/system/coresmith-uninstall.service"))->toBeFalse()
        ->and(file_exists("{$base}/etc/systemd/system/coresmith-uninstall.path"))->toBeFalse();
});

test('the request folder and the uninstall helper are removed', function () {
    $base = uninstallerTree();
    $folder = uninstallerRequest($base, "abc123 uninstall\n");
    file_put_contents("{$base}/usr/local/libexec/coresmith/uninstall", "#!/bin/bash\n");

    runUninstaller($base, ['--request', $folder]);

    expect(file_exists($folder))->toBeFalse()
        ->and(file_exists("{$base}/usr/local/libexec/coresmith/uninstall"))->toBeFalse();
});
