<?php

declare(strict_types=1);

use App\Http\Middleware\ContentSecurityPolicy;
use App\Services\Install\SetupToken;
use App\Services\Network\ProcStableAddresses;
use App\Services\Process\PhpSockets;
use App\Services\Server\OsDetector;
use App\Services\Updates\PanelServices;
use App\Services\Updates\Release;
use App\Services\Updates\ReleaseLayout;
use App\Services\VaultEncryptor;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

function installScript(): string
{
    return base_path('scripts/install.sh');
}

function installScriptBody(): string
{
    return (string) file_get_contents(installScript());
}

function installSiteTemplate(): string
{
    return (string) file_get_contents(base_path('resources/caddy/panel.caddy'));
}

function runInstaller(array $arguments): Process
{
    $process = new Process(array_merge(['bash', installScript()], $arguments), base_path());
    $process->run();

    return $process;
}

test('the installer exists and is executable', function () {
    expect(is_file(installScript()))->toBeTrue()
        ->and(is_executable(installScript()))->toBeTrue()
        ->and(installScriptBody())->toStartWith('#!/usr/bin/env bash');
});

test('the installer is valid bash', function () {
    $process = new Process(['bash', '-n', installScript()]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});

test('the installer passes shellcheck', function () {
    $shellcheck = (new Process(['which', 'shellcheck']));
    $shellcheck->run();

    if ($shellcheck->getExitCode() !== 0) {
        $this->markTestSkipped('shellcheck is not installed on this machine; CI installs it.');
    }

    $process = new Process(['shellcheck', '-S', 'style', installScript()]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput());
});

test('it refuses a database driver it cannot configure', function () {
    $process = runInstaller(['--db', 'oracle']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain("oracle isn't a database Coresmith runs on. Pass --db sqlite, pgsql or mysql.");
});

test('it refuses a domain that is not a domain', function (string $domain) {
    $process = runInstaller(['--domain', $domain, '--unattended']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain("isn't a domain name. Pass one like coresmith.example.com.");
})->with([
    'not a domain',
    'panel.example.com/../etc',
    '-flag.example.com',
    'http://panel.example.com',
]);

test('it refuses an option it does not understand rather than ignoring it', function () {
    $process = runInstaller(['--databse', 'sqlite']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('Unknown option');
});

test('it stops before doing anything when not run as root', function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('This test asserts the non-root path and cannot run as root.');
    }

    $process = runInstaller(['--unattended']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('Run the installer as root: sudo bash install.sh');
});

test('help is printed without touching the machine', function () {
    $process = runInstaller(['--help']);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toContain('--domain')
        ->and($process->getOutput())->toContain('--unattended');
});

test('the token path the installer writes is the one the panel reads', function () {
    config(['coresmith.setup_token_path' => '/var/lib/coresmith/setup-token']);

    expect(installScriptBody())->toContain('SETUP_TOKEN_FILE="/var/lib/coresmith/setup-token"')
        ->and(installScriptBody())->toContain('update_env CORESMITH_SETUP_TOKEN_PATH "$SETUP_TOKEN_FILE"')
        ->and(app(SetupToken::class)->path())->toBe('/var/lib/coresmith/setup-token');
});

test('the setup token lives where the sandboxed php-fpm can delete it once used', function () {
    $body = installScriptBody();

    expect($body)->toContain('readonly DATA_DIR="/var/lib/coresmith"')
        ->and($body)->toContain('SETUP_TOKEN_FILE="/var/lib/coresmith/setup-token"')
        ->and($body)->toContain("chown -R coresmith:coresmith \"\$DATA_DIR\"\n")
        ->and(installScriptBasedir())->toContain('${DATA_DIR}')
        ->and($body)->not->toContain('SETUP_TOKEN_FILE="/etc/');
});

test('too little disk stops the install and a little is a warning', function () {
    expect(installScriptBody())
        ->toContain('[ "${disk_gb:-0}" -ge 5 ] || fatal "Only ${disk_gb} GB of disk is free, and Coresmith needs 5 GB. Free some space, then run the installer again."')
        ->toContain('warn "Only ${disk_gb} GB of disk is free. Leave 10 GB or more for apps and their backups."')
        ->not->toContain('Coresmith needs at least 10GB');
});

test('the installer turns off public registration, which the holding page depends on', function () {
    expect(installScriptBody())->toContain('update_env CORESMITH_ALLOW_REGISTRATION "false"');
});

test('the installer issues the token through artisan rather than minting its own', function () {
    expect(installScriptBody())->toContain('php artisan coresmith:setup-token --force');
});

test('a link the installer could not issue comes with the command that prints one', function () {
    expect(installScriptBody())
        ->toContain('warn "Coresmith could not issue the link that creates the owner account. Run this on the server, then open the link it prints:"')
        ->toContain('warn "  cd ${INSTALL_DIR} && sudo -u coresmith php artisan coresmith:setup-token --force"')
        ->not->toContain('followed by the token it prints');
});

test('the installer only takes a link to its own address that carries a whole token, and prints it as it is', function (string $output, string $link) {
    $process = new Process(['bash', '-c', "set -euo pipefail\n" . installScriptFunctions('setup_link_from') . "\nsetup_link_from \"\$1\"", 'setup', $output]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(trim($process->getOutput()))->toBe($link)
        ->and(installScriptFunctions('print_summary'))->toContain("printf '  %s%s%s\\n\\n' \"\$BOLD\" \"\$setup_link\" \"\$NC\"");
})->with([
    'the link the command prints' => ["Open this link to create the owner account. It works once:\nhttps://coresmith.example.com/install?token=" . str_repeat('a', 64), 'https://coresmith.example.com/install?token=' . str_repeat('a', 64)],
    'an address without a domain' => ["Open this link to create the owner account. It works once:\nhttps://203.0.113.40/install?token=" . str_repeat('B', 64), 'https://203.0.113.40/install?token=' . str_repeat('B', 64)],
    'setup already done' => ['This instance already has an account. Setup is closed.', ''],
    'a link with more after it' => ['https://coresmith.example.com/install?token=' . str_repeat('a', 64) . '; reboot', ''],
    'a short token' => ['https://coresmith.example.com/install?token=abc', ''],
]);

test('secrets are written with restrictive permissions', function () {
    $body = installScriptBody();

    expect($body)->toContain('chmod 600 "$SHARED_DIR/.env"')
        ->and($body)->toContain('chmod 600 "$DATA_DIR/database.sqlite"');
});

test('the vault key is generated rather than left at a default', function () {
    expect(installScriptBody())->toContain('vault_key_is_valid || update_env CORESMITH_VAULT_KEY "$(openssl rand -base64 32)"');
});

test('debug mode is off in the installed environment', function () {
    expect(installScriptBody())->toContain('update_env APP_DEBUG "false"')
        ->and(installScriptBody())->toContain('update_env APP_ENV "production"');
});

test('the firewall keeps the detected ssh port open rather than assuming 22', function () {
    $body = installScriptBody();

    expect($body)->toContain('ufw allow "${SSH_PORT}/tcp"')
        ->and($body)->toContain("awk '/sshd/ {print \$4}'");
});

function installErrorTrap(): string
{
    preg_match('/^on_failure\(\) \{\n.*?^\}$/ms', installScriptBody(), $failure);

    return "set -Eeuo pipefail\nerror() { printf '%s\\n' \"\$1\" >&2; }\nLOG_FILE=/dev/null\n" . $failure[0] . "\ntrap on_failure ERR\n";
}

/**
 * @param  array<string, string>  $fakes
 * @return array{0: list<string>, 1: string}
 */
function installFirewallRun(array $fakes, bool $strict = false): array
{
    preg_match('/^configure_firewall\(\) \{\n.*?^\}$/ms', installScriptBody(), $function);
    $bin = sys_get_temp_dir() . '/install-firewall-' . bin2hex(random_bytes(4));
    mkdir($bin);
    $log = $bin . '/calls';

    foreach ($fakes as $command => $answer) {
        file_put_contents("{$bin}/{$command}", "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> " . escapeshellarg($log) . "\n{$answer}\n");
        chmod("{$bin}/{$command}", 0755);
    }

    $process = new Process(['bash', '-c', ($strict ? installErrorTrap() : '') . $function[0] . "\nrun() { \"\$@\"; }\nsuccess() { printf '%s\\n' \"\$1\"; }\nwarn() { printf '%s\\n' \"\$1\"; }\nSSH_PORT=2222\nconfigure_firewall\n"], null, ['PATH' => $bin . ':/usr/bin:/bin']);
    $process->run();
    $calls = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];

    array_map(unlink(...), glob($bin . '/*') ?: []);
    rmdir($bin);

    return [$calls, trim($process->getOutput() . $process->getErrorOutput())];
}

test('a ufw firewall that is already on keeps its own ssh rules, and only the web ports are opened', function () {
    [$calls, $output] = installFirewallRun(['ufw' => "[ \"\$1\" = status ] && printf 'Status: active\\n\\n22/tcp ALLOW IN 192.168.0.0/24\\n'\nexit 0"]);

    expect($calls)->toBe(['status', 'allow 80/tcp', 'allow 443/tcp', 'allow 443/udp'])
        ->and($output)->toContain('left its SSH rules as they were');
});

test('a ufw that cannot say its status leaves the installer quiet under its own error trap, and gets turned on', function () {
    [$calls, $output] = installFirewallRun(['ufw' => "[ \"\$1\" = status ] && exit 1\nexit 0"], strict: true);

    expect($output)->not->toContain('The installer stopped')
        ->and($calls)->toContain('allow 2222/tcp');
});

/**
 * @return array{0: list<string>, 1: string}
 */
function installPostgresChecksRun(string $answer): array
{
    preg_match('/fatal "The installer has no password for PostgreSQL[^\n]*\n(.*?)\n\s*success "PostgreSQL database/s', installScriptBody(), $block);
    $bin = sys_get_temp_dir() . '/install-postgres-' . bin2hex(random_bytes(4));
    mkdir($bin);
    $log = $bin . '/calls';
    file_put_contents("{$bin}/sudo", "#!/bin/sh\nshift 2\nexec \"\$@\"\n");
    file_put_contents("{$bin}/psql", "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> " . escapeshellarg($log) . "\n{$answer}\n");
    chmod("{$bin}/sudo", 0755);
    chmod("{$bin}/psql", 0755);

    $process = new Process(['bash', '-c', installErrorTrap() . "DB_USER=coresmith\nDB_NAME=coresmith\nDB_PASSWORD=secret\n" . $block[1] . "\n"], null, ['PATH' => $bin . ':/usr/bin:/bin']);
    $process->run();
    $calls = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];

    array_map(unlink(...), glob($bin . '/*') ?: []);
    rmdir($bin);

    return [$calls, trim($process->getOutput() . $process->getErrorOutput())];
}

test('the PostgreSQL role and database are made when missing and left alone when they exist', function () {
    [$missing] = installPostgresChecksRun("[ \"\$1\" = -tAc ] && exit 0\nexit 0");
    [$present] = installPostgresChecksRun("[ \"\$1\" = -tAc ] && { printf '1\\n'; exit 0; }\nexit 0");

    expect(array_values(array_filter($missing, fn(string $call): bool => str_starts_with($call, '-c '))))->toBe([
        "-c CREATE ROLE \"coresmith\" WITH LOGIN PASSWORD 'secret';",
        '-c CREATE DATABASE "coresmith" OWNER "coresmith";',
    ])->and(array_filter($present, fn(string $call): bool => str_starts_with($call, '-c ')))->toBe([]);
});

test('a PostgreSQL check that fails makes what it checked and leaves the installer quiet under its own error trap', function () {
    [$calls, $output] = installPostgresChecksRun("[ \"\$1\" = -tAc ] && exit 2\nexit 0");

    expect($output)->not->toContain('The installer stopped')
        ->and(count(array_filter($calls, fn(string $call): bool => str_starts_with($call, '-c '))))->toBe(2);
});

test('a ufw firewall that was off is turned on with ssh kept open, so the install locks nobody out', function () {
    [$calls] = installFirewallRun(['ufw' => "[ \"\$1\" = status ] && printf 'Status: inactive\\n'\nexit 0"]);

    expect($calls)->toBe(['status', 'allow 2222/tcp', 'allow 80/tcp', 'allow 443/tcp', 'allow 443/udp', '--force enable']);
});

test('a running firewalld keeps its own ssh rules, and only the web services are opened', function () {
    [$calls, $output] = installFirewallRun(['firewall-cmd' => 'exit 0']);

    expect($calls)->toBe(['--state', '--permanent --add-service=http', '--permanent --add-service=https', '--permanent --add-port=443/udp', '--reload'])
        ->and($output)->toContain('left its SSH rules as they were');
});

test('a firewalld that is not running is left alone and the installer says what to open', function () {
    [$calls, $output] = installFirewallRun(['firewall-cmd' => '[ "$1" = --state ] && exit 252' . "\nexit 0"]);

    expect($calls)->toBe(['--state'])
        ->and($output)->toContain('No firewall is running. Before exposing this host, open 80 and 443 over TCP and 443 over UDP for HTTP/3, and keep 2222 open.');
});

test('caddy comes from its own repository, even where an ubuntu pro mirror ranks its older build higher', function () {
    $body = installScriptBody();
    $pin = strpos($body, 'Package: caddy\\nPin: origin dl.cloudsmith.io\\nPin-Priority: 1001');
    $install = strpos($body, 'run apt-get install -y -qq caddy');

    expect($pin)->toBeInt()
        ->and($install)->toBeInt()
        ->and($pin)->toBeLessThan($install);
});

test('only a caddy new enough for the panel config counts as already installed', function (string $version, bool $enough) {
    preg_match('/^caddy_new_enough\(\) \{\n.*?^\}$/ms', installScriptBody(), $function);
    $bin = sys_get_temp_dir() . '/install-caddy-' . bin2hex(random_bytes(4));
    mkdir($bin);
    file_put_contents($bin . '/caddy', "#!/bin/sh\nprintf '%s\\n' " . escapeshellarg($version) . "\n");
    chmod($bin . '/caddy', 0755);

    $process = new Process(['bash', '-c', $function[0] . "\ncaddy_new_enough && echo enough || echo old\n"], null, ['PATH' => $bin . ':/usr/bin:/bin']);
    $process->run();

    unlink($bin . '/caddy');
    rmdir($bin);

    expect(trim($process->getOutput()))->toBe($enough ? 'enough' : 'old');
})->with([
    'the ubuntu pro build' => ['2.6.2', false],
    'one release short' => ['v2.7.6 h1:Bzqu0f5uTGAnCGn6YQOzzK6MdyNtF4F3KR5y1DmamUs=', false],
    'the first with permission' => ['v2.8.0 h1:abc=', true],
    'a current release' => ['v2.11.9 h1:abc=', true],
    'a future major' => ['v3.0.0', true],
]);

test('a caddy still too old after installing stops the install with the version it found', function () {
    expect(installScriptBody())->toContain('is too old: Coresmith needs 2.8 or newer');
});

test('the php version the installer installs satisfies what the project requires', function () {
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
    $required = (string) ($composer['require']['php'] ?? '');

    preg_match('/readonly PHP_VERSION="([0-9.]+)"/', installScriptBody(), $matches);
    $installs = $matches[1] ?? '';

    $minimum = ltrim((string) preg_replace('/^[^0-9]*/', '', $required), 'v');

    expect($installs)->not->toBeEmpty()
        ->and(version_compare($installs . '.0', $minimum . (substr_count($minimum, '.') < 2 ? '.0' : ''), '>='))
        ->toBeTrue("The installer installs PHP {$installs}, which is older than composer.json's \"{$required}\".");
});

test('every phase the installer announces is actually defined', function () {
    $body = installScriptBody();

    preg_match_all('/Phase (\d)\/8/', $body, $matches);

    expect(array_unique($matches[1]))->toHaveCount(8);

    foreach (
        [
            'install_system_packages',
            'install_caddy',
            'create_user_and_dirs',
            'install_coresmith_app',
            'configure_environment',
            'configure_caddy',
            'create_systemd_services',
            'finalize',
        ] as $function
    ) {
        expect($body)->toContain($function . '() {')
            ->and($body)->toContain("\n    {$function}\n");
    }
});

test('writing the environment survives a password full of shell metacharacters', function () {
    $directory = sys_get_temp_dir() . '/coresmith-env-' . getmypid();
    @mkdir($directory, 0700, true);

    file_put_contents($directory . '/.env', "APP_ENV=local\nDB_PASSWORD=\nKEEP=me\n");

    $function = installScriptFunctions('refuse_link', 'update_env');

    expect($function)->not->toBeEmpty();

    $password = 'p|ss&w"rd$with\\slashes/and|pipes';
    $script = 'SHARED_DIR=' . escapeshellarg($directory) . "\n{$function}\n"
        . "update_env APP_ENV 'production'\n"
        . 'update_env DB_PASSWORD ' . escapeshellarg($password) . "\n"
        . "update_env NEW_KEY 'added'\n";

    $process = new Process(['bash', '-c', $script]);
    $process->run();

    $result = (string) file_get_contents($directory . '/.env');

    @unlink($directory . '/.env');
    @rmdir($directory);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($result)->toContain('APP_ENV=production')
        ->and($result)->toContain('DB_PASSWORD=' . $password)
        ->and($result)->toContain('KEEP=me')
        ->and($result)->toContain('NEW_KEY=added')
        ->and(substr_count($result, 'APP_ENV='))->toBe(1);
});

test('the continuous integration workflows are present and valid', function () {
    foreach (['ci.yml', 'installer.yml'] as $workflow) {
        expect(is_file(base_path('.github/workflows/' . $workflow)))->toBeTrue("{$workflow} is missing");
    }

    $ci = (string) file_get_contents(base_path('.github/workflows/ci.yml'));

    foreach (['pint --test', 'lint:check', 'lint:sh', 'format:check', 'types:check', 'bun run build', 'php artisan test', 'test:e2e'] as $gate) {
        expect($ci)->toContain($gate);
    }
});

test('continuous integration runs the feature tests on every database the panel supports', function (string $job, string $image, string $driver) {
    $definition = Yaml::parseFile(base_path('.github/workflows/ci.yml'))['jobs'][$job] ?? null;

    expect($definition)->toBeArray()
        ->and($definition)->not->toHaveKey('if')
        ->and(array_column($definition['services'] ?? [], 'image'))->toBe([$image])
        ->and($definition['env']['DB_CONNECTION'] ?? null)->toBe($driver)
        ->and(array_map(trim(...), array_column($definition['steps'] ?? [], 'run')))->toContain('php artisan test --parallel');
})->with([
    'PostgreSQL' => ['tests-pgsql', 'postgres:17', 'pgsql'],
    'MySQL' => ['tests-mysql', 'mysql:8.0', 'mysql'],
]);

test('the MySQL job runs the feature tests as a user that can create a database for each parallel worker', function () {
    $definition = Yaml::parseFile(base_path('.github/workflows/ci.yml'))['jobs']['tests-mysql'] ?? [];

    expect($definition['env']['DB_USERNAME'] ?? null)->toBe('root')
        ->and($definition['env']['DB_PASSWORD'] ?? null)->toBe($definition['services']['mysql']['env']['MYSQL_ROOT_PASSWORD'] ?? false);
});

test('the installer clones from a directory the coresmith user can enter', function () {
    $body = installScriptBody();
    $clone = preg_match('/sudo -u coresmith git [^\n]*\bclone\b/', $body, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : false;
    $leaves = strrpos(substr($body, 0, (int) $clone), "\n    cd /\n");

    expect($clone)->not->toBeFalse()
        ->and($leaves)->not->toBeFalse()
        ->and(substr_count(substr($body, (int) $leaves, (int) $clone - (int) $leaves), "\n    cd "))->toBe(1);
});

test("fetching a release prints nothing, though checking out its tag leaves git's checkout on a detached head", function () {
    preg_match('/^\s*sudo -u coresmith (git [^\n]*\bclone\b[^\n]*"\$incoming") \|\|$/m', installScriptBody(), $clone);

    expect($clone)->toHaveCount(2);

    $root = sys_get_temp_dir() . '/install-clone-' . bin2hex(random_bytes(4));
    $git = ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1'];
    (new Process(['bash', '-c', 'git init -q -b main "$1/origin" && git -C "$1/origin" -c user.name=Release -c user.email=release@example.com commit -q --allow-empty -m release && git -C "$1/origin" tag v9.9.9', 'origin', $root], null, $git))->mustRun();

    $process = new Process(['bash', '-c', "set -euo pipefail\nref=v9.9.9\nCORESMITH_REPO=\"file://\$1/origin\"\nincoming=\"\$1/incoming\"\n{$clone[1]}", 'clone', $root], null, $git);
    $process->run();
    $cloned = is_dir("{$root}/incoming/.git");
    (new Process(['rm', '-rf', $root]))->run();

    expect($process->isSuccessful())->toBeTrue()
        ->and($cloned)->toBeTrue()
        ->and($process->getOutput() . $process->getErrorOutput())->toBe('');
});

test('the local run checks everything continuous integration does', function () {
    $script = (string) file_get_contents(base_path('scripts/ci-local.sh'));
    $package = json_decode((string) file_get_contents(base_path('package.json')), true);

    foreach (['pint', '--test', 'composer audit --locked', 'bun audit --audit-level=critical', 'lint:check', 'lint:sh', 'format:check', 'lint:tailwind', 'types:check', 'run build', 'pest --parallel', 'DB_CONNECTION=pgsql', 'DB_CONNECTION=mysql', 'e2e:refresh', 'e2e:install-refresh', 'e2e:cloud-refresh', 'playwright test', '--shard='] as $step) {
        expect($script)->toContain($step);
    }

    expect($package['scripts']['ci'] ?? null)->toBe('bash scripts/ci-local.sh');
});

test('browser shards can run side by side, each server on its own address', function () {
    $config = (string) file_get_contents(base_path('playwright.config.ts'));

    expect($config)
        ->toContain('command: `php artisan serve --no-reload --port=${PORT} --env=e2e`,' . "\n            env: { APP_URL: baseURL },")
        ->toContain('command: `php artisan serve --no-reload --port=${INSTALL_PORT} --env=e2e-install`,' . "\n            env: { APP_URL: baseURL },")
        ->toContain('command: `php artisan serve --no-reload --port=${CLOUD_PORT} --env=e2e-cloud`,' . "\n" . '            env: { APP_URL: cloudBaseURL, CORESMITH_STRIPE_API_BASE: `http://127.0.0.1:${STRIPE_PORT}` },');
});

test('continuous integration splits the browser suite across parallel shards that cover all of it', function () {
    $jobs = Yaml::parseFile(base_path('.github/workflows/ci.yml'))['jobs'];
    $shards = $jobs['browser']['strategy']['matrix']['shard'] ?? [];
    $count = count($shards);
    $steps = collect($jobs['browser']['steps'] ?? []);

    expect($count)->toBeGreaterThan(1)
        ->and($shards)->toBe(range(1, $count))
        ->and($jobs['browser']['strategy']['fail-fast'] ?? null)->toBeFalse()
        ->and($steps->firstWhere('name', 'Run Playwright')['run'] ?? null)->toBe('bun run test:e2e --shard=${{ matrix.shard }}/' . $count)
        ->and($steps->firstWhere('name', 'Upload failure report')['with']['name'] ?? null)->toBe('playwright-report-${{ matrix.shard }}');
});

test('continuous integration keeps a browser shard report when any attempt failed, even one a retry passed', function () {
    $upload = collect(Yaml::parseFile(base_path('.github/workflows/ci.yml'))['jobs']['browser']['steps'] ?? [])->firstWhere('name', 'Upload failure report');

    expect($upload['if'] ?? null)->toBe("failure() || hashFiles('test-results/**/error-context.md') != ''")
        ->and($upload['with']['path'] ?? null)->toBe("playwright-report\ntest-results\n")
        ->and((string) file_get_contents(base_path('playwright.config.ts')))->toContain("reporter: [[process.env.CI ? 'github' : 'list'], ['html', { open: 'never' }]],");
});

test('continuous integration reports one browser result, whatever the shards did', function () {
    $result = Yaml::parseFile(base_path('.github/workflows/ci.yml'))['jobs']['browser-result'] ?? null;

    expect($result['name'] ?? null)->toBe('Browser tests')
        ->and($result['needs'] ?? null)->toBe('browser')
        ->and($result['if'] ?? null)->toBe('always()')
        ->and(array_column($result['steps'] ?? [], 'run'))->toBe(['test "${{ needs.browser.result }}" = "success"']);
});

test('continuous integration fetches Ubuntu packages from Azure when a runner is given an AWS mirror', function () {
    $mirror = null;

    foreach (Yaml::parseFile(base_path('.github/workflows/ci.yml'))['jobs'] as $name => $job) {
        $runs = array_map(fn(array $step): string => $step['run'] ?? '', $job['steps'] ?? []);
        $installs = array_keys(array_filter($runs, fn(string $run): bool => str_contains($run, 'apt-get install') || str_contains($run, '--with-deps')));

        if ($installs === []) {
            continue;
        }

        $switch = array_search("Use Azure's Ubuntu mirror", array_map(fn(array $step): string => $step['name'] ?? '', $job['steps']), true);

        expect($switch)->not->toBeFalse("{$name} installs Ubuntu packages before switching mirrors")
            ->and($switch)->toBeLessThan(min($installs));

        $mirror ??= $runs[$switch];

        expect($runs[$switch])->toBe($mirror);
    }

    expect($mirror)->not->toBeNull();

    $list = (string) tempnam(sys_get_temp_dir(), 'apt-mirrors-');
    $script = "sudo() { \"\$@\"; }\n" . str_replace('/etc/apt/apt-mirrors.txt', $list, (string) $mirror);
    $fallbacks = "https://archive.ubuntu.com/ubuntu/\tpriority:2\nhttps://security.ubuntu.com/ubuntu/\tpriority:3\n";
    $rewrite = function (string $first) use ($list, $script, $fallbacks): string {
        file_put_contents($list, "{$first}\tpriority:1\n{$fallbacks}");
        (new Process(['bash', '-c', $script]))->mustRun();

        return (string) file_get_contents($list);
    };
    $azure = "http://azure.archive.ubuntu.com/ubuntu/\tpriority:1\n{$fallbacks}";

    expect($rewrite('http://us-west-2.ec2.archive.ubuntu.com/ubuntu/'))->toBe($azure)
        ->and($rewrite('http://us-east-1.ec2.archive.ubuntu.com/ubuntu/'))->toBe($azure)
        ->and($rewrite('http://azure.archive.ubuntu.com/ubuntu/'))->toBe($azure);

    unlink($list);

    expect((new Process(['bash', '-c', $script]))->run())->toBe(0)
        ->and(file_exists($list))->toBeFalse();
});

test('continuous integration drops Microsoft\'s apt repository before it installs Ubuntu packages, and keeps every other source', function () {
    $drop = null;

    foreach (Yaml::parseFile(base_path('.github/workflows/ci.yml'))['jobs'] as $name => $job) {
        $runs = array_map(fn(array $step): string => $step['run'] ?? '', $job['steps'] ?? []);
        $installs = array_keys(array_filter($runs, fn(string $run): bool => str_contains($run, 'apt-get') || str_contains($run, '--with-deps')));

        if ($installs === []) {
            continue;
        }

        $step = array_search("Drop Microsoft's apt repository", array_map(fn(array $step): string => $step['name'] ?? '', $job['steps']), true);

        expect($step)->not->toBeFalse("{$name} runs apt before dropping Microsoft's repository")
            ->and($step)->toBeLessThan(min($installs));

        $drop ??= $runs[$step];

        expect($runs[$step])->toBe($drop);
    }

    expect($drop)->not->toBeNull();

    $sources = sys_get_temp_dir() . '/apt-sources-' . bin2hex(random_bytes(6));
    mkdir($sources);
    $script = "sudo() { \"\$@\"; }\n" . str_replace('/etc/apt/sources.list.d', $sources, (string) $drop);
    $files = [
        'microsoft-prod.list' => "deb [arch=amd64] https://packages.microsoft.com/ubuntu/24.04/prod noble main\n",
        'microsoft-edge.sources' => "Types: deb\nURIs: https://packages.microsoft.com/repos/edge\nSuites: stable\n",
        'ubuntu.sources' => "Types: deb\nURIs: http://azure.archive.ubuntu.com/ubuntu/\nSuites: noble\n",
        'ondrej-php.list' => "deb https://ppa.launchpadcontent.net/ondrej/php/ubuntu noble main\n",
    ];

    try {
        expect((new Process(['bash', '-c', $script]))->run())->toBe(0);

        foreach ($files as $file => $contents) {
            file_put_contents("{$sources}/{$file}", $contents);
        }

        (new Process(['bash', '-c', $script]))->mustRun();
        $left = array_values(array_diff((array) scandir($sources), ['.', '..']));
        sort($left);

        expect($left)->toBe(['ondrej-php.list', 'ubuntu.sources']);
    } finally {
        array_map('unlink', (array) glob("{$sources}/*"));
        rmdir($sources);
    }
});

test('the installer workflow proves the instance it built actually works', function () {
    $workflow = (string) file_get_contents(base_path('.github/workflows/installer.yml'));
    $script = (string) file_get_contents(base_path('tests/Machine/install.sh'));

    expect((string) file_get_contents(base_path('tests/Machine/container.sh')))->toContain('tests/Machine/install.sh /srv/coresmith-under-test.git "$DATABASE"')
        ->and($script)->toContain('scripts/install.sh')
        ->and($script)->toContain('expect_mode "$DATA/setup-token" 600')
        ->and($script)->toContain('expect_answer /install 403')
        ->and($script)->toContain('expect_answer /dashboard 503')
        ->and($script)->toContain('php artisan coresmith:health')
        ->and($workflow . $script)->not->toContain('/etc/coresmith');
});

test('the installer workflow installs on every system a server may run', function () {
    $jobs = Yaml::parseFile(base_path('.github/workflows/installer.yml'))['jobs'];
    $images = ['ubuntu' => 'ubuntu', 'debian' => 'debian', 'rocky' => 'rockylinux/rockylinux', 'almalinux' => 'almalinux', 'fedora' => 'fedora', 'amzn' => 'amazonlinux'];
    $tested = collect(OsDetector::TESTED)->flatMap(fn(array $system, string $os): array => array_map(fn(string $version): string => "{$images[$os]}:{$version}", $system[1]))->values()->all();

    expect([...$jobs['install']['strategy']['matrix']['image'], ...$jobs['systems']['strategy']['matrix']['image']])->toEqualCanonicalizing($tested)
        ->and($jobs['systems']['strategy']['matrix']['database'])->toBe(['sqlite', 'pgsql', 'mysql'])
        ->and(last($jobs['systems']['steps'])['run'])->toBe("bash tests/Machine/container.sh '\${{ matrix.image }}' /srv/coresmith-under-test.git \${{ matrix.database }}");
});

test('the installer workflow updates, rolls back and uninstalls the instance it built', function () {
    $workflow = (string) file_get_contents(base_path('.github/workflows/installer.yml'));
    $container = (string) file_get_contents(base_path('tests/Machine/container.sh'));
    $updates = (string) file_get_contents(base_path('tests/Machine/updates.sh'));

    expect(last(Yaml::parse($workflow)['jobs']['install']['steps'])['run'])->toBe("bash tests/Machine/container.sh '\${{ matrix.image }}' /srv/coresmith-under-test.git sqlite updates")
        ->and($container)->toContain('tests/Machine/updates.sh /srv/coresmith-under-test.git')
        ->and($workflow)->toContain('timeout-minutes: 90')
        ->and($workflow)->toContain("'app/Services/Updates/**'")
        ->and($workflow)->toContain("'tests/Machine/**'")
        ->and($workflow)->toContain("'scripts/**'")
        ->and($updates)->toContain('journalctl -u "$service" -n 80')
        ->and($updates)->toContain('cat "$UPDATES/status.json"');
});

test('the machine test checks each scenario it promises', function () {
    $script = (string) @file_get_contents(base_path('tests/Machine/updates.sh'));

    foreach ([
        'the machine test is set up',
        'a signed update is installed',
        'a broken release is rolled back',
        'an unsigned release is refused before anything changes',
        "the panel's request starts the update service",
        'an interrupted update recovers on its own',
        'an update interrupted past the switch is rolled back from the scheduler',
        'the uninstaller leaves the machine clean',
    ] as $scenario) {
        expect($script)->toContain("ok \"{$scenario}\"");
    }

    expect($script)->toContain("printf 'ok %s\\n'")
        ->and($script)->toContain('$APP/VERSION')
        ->and($script)->not->toMatch('/(tag_release|feed|succeeded_on) \d/');
});

test('the machine tests are valid bash that the shell lint covers', function () {
    foreach (glob(base_path('tests/Machine/*.sh')) as $script) {
        $process = new Process(['bash', '-n', $script]);
        $process->run();

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(is_executable($script))->toBeTrue($script);
    }

    expect(glob(base_path('tests/Machine/*.sh')))->toHaveCount(3)
        ->and((string) file_get_contents(base_path('package.json')))->toContain('"lint:sh": "shellcheck -S style scripts/*.sh tests/Machine/*.sh tests/Packages/*.sh"');
});

test('caddy only issues certificates for hosts the panel approves, asked over loopback', function () {
    expect(installScriptBody())->toContain("printf '    skip_install_trust\\n'")
        ->and(installScriptBody())->toContain('permission http http://127.0.0.1:8484/api/caddy/ask')
        ->and(installSiteTemplate())->toContain("http://127.0.0.1:8484 {\n    bind 127.0.0.1")
        ->and(installSiteTemplate())->toContain("https:// {\n    tls {\n        on_demand\n");
});

test('the updater checks the new release over the loopback site, never through tls', function () {
    $site = str(installSiteTemplate())->after("http://127.0.0.1:8484 {\n")->before("\n}\n")->toString();

    expect($site)->toContain("@release path /api/up/release\n    handle @release {\n        php_fastcgi unix//run/php/coresmith-panel-fpm.sock {\n            resolve_root_symlink\n        }\n    }")
        ->and(config('coresmith.updates.probe_url'))->toBe('http://127.0.0.1:8484/api/up/release');
});

test('team domains get hsts for themselves only, never for the customer subdomains', function () {
    $site = str(installSiteTemplate())->after("https:// {\n")->before("\n}\n__REDIRECTS__")->toString();

    expect($site)->toContain('Strict-Transport-Security "max-age=31536000"')
        ->and($site)->not->toContain('includeSubDomains')
        ->and($site)->not->toContain('preload');
});

test('the site Caddy serves comes from the template Coresmith also writes, which only coresmith may change', function () {
    $body = installScriptBody();

    expect($body)->toContain('readonly CADDY_SITE="$CADDY_SITE_DIR/panel.caddy"')
        ->and($body)->toContain("printf 'import %s\\n' \"\$CADDY_SITE\"")
        ->and($body)->toContain("chown coresmith:caddy \"\$CADDY_SITE_DIR\"\n    chmod 2750 \"\$CADDY_SITE_DIR\"")
        ->and($body)->toContain('render_site "$PANEL_HOST" >"$CADDY_SITE"')
        ->and($body)->toContain("chown coresmith:caddy \"\$CADDY_SITE\"\n    chmod 0640 \"\$CADDY_SITE\"")
        ->and($body)->toContain('rm -f "$LEGACY_CADDY_SITE"')
        ->and($body)->toContain('update_env CORESMITH_CADDY_SITE "$CADDY_SITE"')
        ->and($body)->not->toContain('SITECONF');
});

test('Coresmith comes back by itself after the machine restarts', function () {
    $body = installScriptBody();
    $container = (string) file_get_contents(base_path('tests/Machine/container.sh'));

    expect($body)->toContain('readonly PHP_TMPFILES="' . PhpSockets::RULE . '"')
        ->and($body)->toContain("printf 'd " . PhpSockets::FOLDER . " 0755 root root -\\n' >\"\$PHP_TMPFILES\"")
        ->and($body)->toContain('run systemctl enable "$fpm_service"')
        ->and($container)->toContain("docker restart \"\$NAME\" >/dev/null\nwait_until_it_boots\ndocker exec \"\$NAME\" bash /srv/coresmith/tests/Machine/install.sh --restarted");
});

test('the site template serves the release the installer installs, through the pool it configures', function () {
    $body = installScriptBody();

    expect($body)->toContain('readonly CORESMITH_ROOT="/opt/coresmith"')
        ->and($body)->toContain('readonly INSTALL_DIR="$CORESMITH_ROOT/app"')
        ->and($body)->toContain('local fpm_sock="/run/php/coresmith-panel-fpm.sock"')
        ->and($body)->toContain('listen = ${fpm_sock}')
        ->and(substr_count(installSiteTemplate(), 'root * /opt/coresmith/app/public'))->toBe(3)
        ->and(substr_count(installSiteTemplate(), 'php_fastcgi unix//run/php/coresmith-panel-fpm.sock {'))->toBe(4);
});

test('an address change runs in its own service that may write only the caddy site', function () {
    $body = installScriptBody();
    $unit = str($body)->after("cat >/etc/systemd/system/coresmith-address.service <<UNIT\n")->before("\nUNIT\n")->toString();

    expect($unit)->toContain("Type=oneshot\nUser=coresmith\nGroup=coresmith\n")
        ->and($unit)->toContain('ExecStartPre=-/bin/mv -f ${ADDRESS_DIR}/request.json ${ADDRESS_DIR}/request.taken.json')
        ->and($unit)->toContain('ExecStart=${UNCONFINED}/usr/bin/php artisan coresmith:address --no-interaction')
        ->and($unit)->toContain("NoNewPrivileges=true\nPrivateTmp=true\nProtectSystem=full\nReadWritePaths=\${CADDY_SITE_DIR}")
        ->and($body)->toContain("[Path]\nPathExists=\${ADDRESS_DIR}/request.json\nUnit=coresmith-address.service")
        ->and($body)->toContain('run systemctl enable --now coresmith-address.path')
        ->and($body)->toContain('chmod 700 "$UPDATES_DIR" "$ADDRESS_DIR"');
});

test('the summary names the address coresmith answers on, lined up with the rest', function () {
    $body = installScriptBody();

    expect($body)->toContain("printf '  %sAddress:%s      %s\\n' \"\$BOLD\" \"\$NC\" \"\$PANEL_URL\"")
        ->and($body)->toContain("printf '  %sDatabase:%s     %s\\n'")
        ->and($body)->not->toContain('Panel:');
});

test('the address requests the installer watches are where coresmith writes them', function () {
    $body = installScriptBody();

    expect($body)->toContain('readonly DATA_DIR="/var/lib/coresmith"')
        ->and($body)->toContain('readonly ADDRESS_DIR="$DATA_DIR/address"')
        ->and((require config_path('coresmith.php'))['address']['state_path'])->toBe('/var/lib/coresmith/address');
});

test('failed jobs and batches live on a connection the installer migrates', function () {
    $body = installScriptBody();
    $queue = (string) file_get_contents(base_path('config/queue.php'));
    $jobs = (string) file_get_contents(base_path('database/migrations/0001_01_01_000002_create_jobs_table.php'));

    expect($body)->toContain('update_env DB_QUEUE_CONNECTION "$DB_DRIVER"')
        ->and($body)->toContain('update_env DB_CACHE_CONNECTION "$DB_DRIVER"')
        ->and(substr_count($queue, "env('DB_QUEUE_CONNECTION', 'sqlite_queue')"))->toBe(3)
        ->and((string) file_get_contents(base_path('config/cache.php')))->toContain("env('DB_CACHE_CONNECTION', 'sqlite_cache')")
        ->and($jobs)->toContain("Schema::create('failed_jobs'")
        ->and($jobs)->toContain("Schema::create('job_batches'");
});

test('the application is installed without the composer scripts meant for a development checkout', function () {
    $body = installScriptBody();

    expect($body)->toContain('composer install --no-dev --optimize-autoloader --no-interaction --no-scripts')
        ->and($body)->toContain('run sudo -u coresmith php artisan package:discover --ansi')
        ->and($body)->toContain('run sudo -u coresmith php artisan vendor:publish --tag=laravel-assets --ansi --force');
});

test('the installer can install from a local checkout as well as a bare repository', function () {
    expect(installScriptBody())->toContain('git config --system --add safe.directory "$CORESMITH_REPO/.git"');
});

test('caddy is validated as itself and restarted so the panel config is actually served', function () {
    $body = installScriptBody();

    expect($body)->toContain('{ sudo -u caddy caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile; }')
        ->and($body)->toContain('chown -R caddy:caddy /var/log/caddy')
        ->and($body)->toContain("run systemctl enable caddy\n    run systemctl restart caddy")
        ->and($body)->not->toContain('systemctl enable --now caddy');
});

test('caddy can read what it serves without being able to read or change the rest of the panel', function () {
    $body = installScriptBody();

    expect($body)->toContain('setfacl -P -m u:caddy:x "$CORESMITH_ROOT" "$RELEASES_DIR" "$RELEASE_DIR"')
        ->and($body)->toContain('setfacl -R -P -m u:caddy:rX "$RELEASE_DIR/public"')
        ->and(substr_count($body, 'setfacl '))->toBe(2)
        ->and($body)->not->toContain('setfacl -R -d')
        ->and($body)->not->toMatch('/usermod\s+-aG\s+coresmith\s+caddy/');
});

test("Coresmith's Caddy admin API is a socket in a folder only Caddy, root and the coresmith group can enter", function () {
    $body = installScriptBody();

    expect($body)->toContain('readonly CADDY_ADMIN_DIR="/run/caddy-admin"')
        ->and($body)->toContain('readonly CADDY_ADMIN_SOCKET="$CADDY_ADMIN_DIR/admin.sock"')
        ->and($body)->toContain('readonly CADDY_ADMIN_TMPFILES="/etc/tmpfiles.d/coresmith-caddy.conf"')
        ->and($body)->toContain("printf 'd %s 0750 caddy coresmith -\\n' \"\$CADDY_ADMIN_DIR\" >\"\$CADDY_ADMIN_TMPFILES\"")
        ->and($body)->toContain('run systemd-tmpfiles --create "$CADDY_ADMIN_TMPFILES"')
        ->and($body)->toContain("printf '    admin unix/%s|0222\\n' \"\$CADDY_ADMIN_SOCKET\"")
        ->and($body)->toContain('update_env CORESMITH_CADDY_ADMIN_SOCKET "$CADDY_ADMIN_SOCKET"')
        ->and(preg_replace("/<<-'UNINSTALLER'\n.*?\n\tUNINSTALLER\n/s", '', $body))->not->toContain('localhost:2019');
});

test('the setup token is written by the panel user into a file it owns', function () {
    $body = installScriptBody();

    expect($body)->toContain('install -o coresmith -g coresmith -m 600 /dev/null "$SETUP_TOKEN_FILE"')
        ->and($body)->toContain('coresmith:setup-token --force 2>&1)" || true')
        ->and($body)->toContain("grep -q 'already has an account'")
        ->and($body)->toContain('Coresmith is already set up. Sign in at');
});

test('a failed step is named on the way out rather than ending the install silently', function () {
    $body = installScriptBody();

    expect($body)->toContain('set -Eeuo pipefail')
        ->and($body)->toContain('trap on_failure ERR')
        ->and($body)->toContain('error "The installer stopped (exit ${status}) at: ${step}"');
});

test('the content security policy comes from the panel, so caddy never sends a second one', function () {
    expect(installScriptBody())->not->toContain('Content-Security-Policy')
        ->and(class_exists(ContentSecurityPolicy::class))->toBeTrue();
});

function installScriptFunctions(string ...$names): string
{
    return collect($names)->map(function (string $name): string {
        preg_match('/^' . preg_quote($name, '/') . '\(\) \{.*?^\}$/ms', installScriptBody(), $matches);

        return $matches[0] ?? '';
    })->implode("\n");
}

function runInstallScriptFunctions(string $directory, string $body): Process
{
    $script = 'set -euo pipefail' . "\n" . 'SHARED_DIR=' . escapeshellarg($directory) . "\nlog() { :; }\n"
        . installScriptFunctions('env_value', 'vault_key_is_valid', 'refuse_link', 'ensure_env_secret', 'update_env', 'adopt_existing_install', 'ensure_database_password', 'use_daily_logs')
        . "\n" . $body;

    $process = new Process(['bash', '-c', $script]);
    $process->run();

    return $process;
}

test('a re-run keeps the database, password and domain the panel was installed with', function () {
    $directory = sys_get_temp_dir() . '/coresmith-rerun-' . getmypid();
    @mkdir($directory, 0700, true);
    file_put_contents($directory . '/.env', "APP_URL=https://panel.example.com\nACME_EMAIL=ops@example.com\nDB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_PORT=5432\nDB_DATABASE=coresmith\nDB_USERNAME=coresmith\nDB_PASSWORD=\"kept-secret\"\n");

    $process = runInstallScriptFunctions($directory, 'DOMAIN=""; ACME_EMAIL=""; DB_EXPLICITLY_SET=false; DB_DRIVER=sqlite; DB_HOST=""; DB_PORT=""; DB_NAME=""; DB_USER=""; DB_PASSWORD=""' . "\n"
        . 'adopt_existing_install; ensure_database_password' . "\n"
        . 'printf "%s|%s|%s|%s|%s|%s" "$DOMAIN" "$ACME_EMAIL" "$DB_DRIVER" "$DB_NAME" "$DB_USER" "$DB_PASSWORD"');

    @unlink($directory . '/.env');
    @rmdir($directory);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe('panel.example.com|ops@example.com|pgsql|coresmith|coresmith|kept-secret');
});

test('an unattended install on postgresql or mysql still gets a database password', function () {
    $directory = sys_get_temp_dir() . '/coresmith-fresh-' . getmypid();
    @mkdir($directory, 0700, true);

    $process = runInstallScriptFunctions($directory, 'DOMAIN=""; ACME_EMAIL=""; DB_EXPLICITLY_SET=true; DB_DRIVER=pgsql; DB_PASSWORD=""' . "\n"
        . 'adopt_existing_install; ensure_database_password; printf "%s" "$DB_PASSWORD"');

    @rmdir($directory);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toMatch('/^[0-9a-f]{32}$/');
});

test('a secret Laravel reads as empty, like the null the example environment ships, is generated', function (string $placeholder) {
    $directory = installScriptScratch();
    file_put_contents($directory . '/.env', "REDIS_PASSWORD={$placeholder}\nKEEP=me\n");

    $process = runInstallScriptFunctions($directory, "ensure_env_secret REDIS_PASSWORD generated\n");
    $result = (string) file_get_contents($directory . '/.env');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($result)->toContain('REDIS_PASSWORD=generated')
        ->and($result)->toContain('KEEP=me');
})->with(['null', '(null)', 'empty', '(empty)', '""', 'NULL', '(Null)', 'EMPTY', '(Empty)']);

test('an existing secret is never replaced and a missing one is created', function () {
    $directory = sys_get_temp_dir() . '/coresmith-secrets-' . getmypid();
    @mkdir($directory, 0700, true);
    file_put_contents($directory . '/.env', "CORESMITH_VAULT_KEY=original\nREVERB_APP_KEY=\n");

    $process = runInstallScriptFunctions($directory, "ensure_env_secret CORESMITH_VAULT_KEY replaced\nensure_env_secret REVERB_APP_KEY created\nensure_env_secret REVERB_APP_SECRET added\n");
    $result = (string) file_get_contents($directory . '/.env');

    @unlink($directory . '/.env');
    @rmdir($directory);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($result)->toContain('CORESMITH_VAULT_KEY=original')
        ->and($result)->not->toContain('replaced')
        ->and($result)->toContain('REVERB_APP_KEY=created')
        ->and($result)->toContain('REVERB_APP_SECRET=added');
});

test('re-running the installer keeps the keys that existing data was encrypted with', function () {
    $body = installScriptBody();

    expect($body)->toContain('[ -n "$(env_value APP_KEY)" ] || sudo -u coresmith php artisan key:generate')
        ->and($body)->toContain('ensure_env_secret REVERB_APP_KEY')
        ->and($body)->toContain('ensure_env_secret REVERB_APP_SECRET')
        ->and($body)->not->toContain('    update_env CORESMITH_VAULT_KEY "$(openssl rand')
        ->and($body)->toContain("preflight\n    refuse_linked_layout\n    adopt_legacy_layout\n    adopt_existing_install\n    interactive_prompts\n    choose_address\n    ensure_database_password");
});

test('the browser is given the reverb key so live updates use the socket', function () {
    expect(installScriptBody())->toContain('update_env VITE_REVERB_APP_KEY "$(env_value REVERB_APP_KEY)"');
});

test('the vault key the installer generates is one the vault accepts', function () {
    $process = new Process(['openssl', 'rand', '-base64', '32']);
    $process->run();
    $key = trim($process->getOutput());

    expect($process->getExitCode())->toBe(0)
        ->and(fn() => new VaultEncryptor($key))->not->toThrow(InvalidArgumentException::class)
        ->and(installScriptBody())->toContain('update_env CORESMITH_VAULT_KEY "$(openssl rand -base64 32)"');
});

test('a vault key that the vault would refuse is replaced, and a good one is kept', function (string $existing, bool $kept) {
    $directory = sys_get_temp_dir() . '/coresmith-vault-' . getmypid();
    @mkdir($directory, 0700, true);
    file_put_contents($directory . '/.env', "CORESMITH_VAULT_KEY={$existing}\n");

    $process = runInstallScriptFunctions($directory, 'vault_key_is_valid || update_env CORESMITH_VAULT_KEY "$(openssl rand -base64 32)"');
    preg_match('/^CORESMITH_VAULT_KEY=(.*)$/m', (string) file_get_contents($directory . '/.env'), $matches);

    @unlink($directory . '/.env');
    @rmdir($directory);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(($matches[1] ?? '') === $existing)->toBe($kept)
        ->and(fn() => new VaultEncryptor($matches[1] ?? ''))->not->toThrow(InvalidArgumentException::class);
})->with([
    'a valid key' => ['kwaPNVUnWP5zWso3XuetpQuqerZlJ5jX9rpFguOAepg=', true],
    'a hex key from older installers' => [str_repeat('ab', 32), false],
    'no key at all' => ['', false],
]);

test('a re-run restarts the queue workers and websockets so they run the new code', function () {
    $body = installScriptBody();

    expect($body)->toContain('horizon_pid="$(systemctl show -p MainPID --value coresmith-horizon)"')
        ->and($body)->toContain('run sudo -u coresmith php "$INSTALL_DIR/artisan" horizon:terminate')
        ->and($body)->toContain('run systemctl restart coresmith-reverb')
        ->and($body)->not->toContain('systemctl enable --now coresmith-horizon')
        ->and($body)->toContain('wait_for_service caddy || healthy=false')
        ->and($body)->toContain('wait_for_service coresmith-horizon "$horizon_pid" || healthy=false')
        ->and($body)->toContain('wait_for_service coresmith-reverb || healthy=false');
});

function installWaitForService(string $systemctl, string $arguments): array
{
    $steps = (string) tempnam(sys_get_temp_dir(), 'coresmith-wait-');
    file_put_contents($steps, '0');

    $stubs = <<<'BASH'
        set -euo pipefail
        log() { printf 'log: %s\n' "$1"; }
        success() { printf 'ok: %s\n' "$1"; }
        error() { printf 'error: %s\n' "$1"; }
        step() { cat "$STEPS"; }
        sleep() { echo $(($(step) + 1)) > "$STEPS"; }
        BASH;

    $process = new Process(['bash', '-c', $stubs . "\n" . $systemctl . "\n" . installScriptFunctions('wait_for_service') . "\nwait_for_service " . $arguments], null, ['STEPS' => $steps]);
    $process->run();
    $waited = (int) file_get_contents($steps);
    @unlink($steps);

    return [$process, $waited];
}

test('a re-run waits for the new horizon process before calling it running', function () {
    [$process, $waited] = installWaitForService(<<<'BASH'
        systemctl() {
            case "$1" in
                is-active) [ "$(step)" -lt 1 ] || [ "$(step)" -ge 3 ] ;;
                show) if [ "$(step)" -lt 3 ]; then echo 4242; else echo 5151; fi ;;
            esac
        }
        BASH, 'coresmith-horizon 4242');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("ok: coresmith-horizon is running\n")
        ->and($waited)->toBe(3);
});

test('a horizon still finishing its jobs is reported as moving over, not as failed', function () {
    [$process, $waited] = installWaitForService('systemctl() { case "$1" in is-active) return 0 ;; show) echo 4242 ;; esac; }', 'coresmith-horizon 4242');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("log: coresmith-horizon is finishing its current jobs and moves to the new version once they are done\n")
        ->and($waited)->toBe(60);
});

test('a service that never comes up fails the run and says where to look', function () {
    [$process, $waited] = installWaitForService('systemctl() { case "$1" in is-active) return 3 ;; show) echo 0 ;; esac; }', 'caddy');

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toBe("error: caddy did not start. Inspect it with: journalctl -u caddy -n 50\n")
        ->and($waited)->toBe(60);
});

test('a service that is already up is reported without waiting', function () {
    [$process, $waited] = installWaitForService('systemctl() { case "$1" in is-active) return 0 ;; show) echo 777 ;; esac; }', 'caddy');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("ok: caddy is running\n")
        ->and($waited)->toBe(0);
});

test('without a domain the panel answers on the address the server owns, not one a router owns', function () {
    $body = installScriptBody();

    expect($body)->toContain('SERVER_IP="$(ip -4 route get 1.1.1.1 2>/dev/null')
        ->and($body)->not->toContain('default_sni')
        ->and($body)->toContain('log "This server reaches the internet as ${PUBLIC_IP}, through NAT."');
});

test('the installer announces the version in the VERSION file', function () {
    expect(installScriptBody())->toContain('readonly CORESMITH_VERSION="' . trim((string) file_get_contents(base_path('VERSION'))) . '"');
});

function installScriptUnits(): string
{
    preg_match('/^create_systemd_services\(\) \{.*?^\}$/ms', installScriptBody(), $matches);

    return $matches[0] ?? '';
}

function installScriptBasedir(): array
{
    preg_match('/^php_admin_value\[open_basedir\] = (.+)$/m', installScriptBody(), $line);

    return explode(':', $line[1] ?? '');
}

test('php-fpm never reaches the release through the symlink', function () {
    expect(installScriptBasedir())->toContain('${RELEASES_DIR}')
        ->and(preg_match('/open_basedir.*\$\{INSTALL_DIR\}/', installScriptBody()))->toBe(0);
});

test("php-fpm may open only the releases, Coresmith's data, the helpers for this machine and for removal, the IPv6 address table and /tmp", function () {
    expect(installScriptBasedir())->toBe(['${RELEASES_DIR}', '${SHARED_DIR}', '${DATA_DIR}', '${THIS_MACHINE_DIR}', '${UNINSTALL_DIR}', '${UNINSTALL_ANSWERS}', ProcStableAddresses::PATH, '/tmp'])
        ->and(installScriptBody())->toContain('readonly THIS_MACHINE_DIR="/var/lib/coresmith-this-machine"')
        ->and((string) file_get_contents(config_path('coresmith.php')))->toContain("env('CORESMITH_THIS_MACHINE_STATE_PATH', '/var/lib/coresmith-this-machine')");
});

function installScriptNeedrestart(): string
{
    preg_match("/cat >\"\\\$NEEDRESTART_CONF\" <<'NEEDRESTART'\n(.*?)\nNEEDRESTART\n/s", installScriptBody(), $conf);

    return $conf[1] ?? '';
}

test("needrestart leaves Coresmith's queue, sockets and Redis running after a library update, and still restarts the rest", function () {
    $conf = tempnam(sys_get_temp_dir(), 'needrestart');
    file_put_contents($conf, installScriptNeedrestart());
    $needrestart = <<<'PERL'
        my ($conf, @units) = @ARGV;
        my %nrconf = (override_rc => {qr(^dbus) => 0});
        eval do { local(@ARGV, $/) = $conf; <> };
        die "Error parsing $conf: $@" if($@);
        foreach my $rc (@units) {
            my $restart = 1;
            foreach my $re (keys %{$nrconf{override_rc}}) {
                next unless($rc =~ /$re/);
                $restart = $nrconf{override_rc}->{$re};
                last;
            }
            print "$rc ", ($restart ? 'restarts' : 'deferred'), "\n";
        }
        PERL;

    $run = new Process(['perl', '-e', $needrestart, $conf, 'coresmith-horizon.service', 'coresmith-reverb.service', 'redis-server.service', 'dbus.service', 'php8.5-fpm.service', 'coresmith-app-shop-web.service', 'coresmith-redis-6380.service']);
    $run->run();
    unlink($conf);

    expect($run->getErrorOutput())->toBe('')
        ->and($run->getOutput())->toBe(implode("\n", [
            'coresmith-horizon.service deferred',
            'coresmith-reverb.service deferred',
            'redis-server.service deferred',
            'dbus.service deferred',
            'php8.5-fpm.service restarts',
            'coresmith-app-shop-web.service restarts',
            'coresmith-redis-6380.service restarts',
        ]) . "\n")
        ->and(installScriptBody())->toContain('readonly NEEDRESTART_CONF="/etc/needrestart/conf.d/coresmith.conf"')
        ->and(installScriptFunctions('defer_library_restarts'))->toContain('[ -d "${NEEDRESTART_CONF%/conf.d/*}" ] || return 0')
        ->and(installScriptUnits())->toContain("    defer_library_restarts\n");
});

test('the installer lays out the paths the updater reads', function () {
    $body = installScriptBody();
    $config = (string) file_get_contents(config_path('coresmith.php'));

    expect($body)->toContain('readonly CORESMITH_ROOT="/opt/coresmith"')
        ->and($body)->toContain('readonly RELEASES_DIR="$CORESMITH_ROOT/releases"')
        ->and($body)->toContain('readonly SHARED_DIR="$CORESMITH_ROOT/shared"')
        ->and($body)->toContain('readonly INSTALL_DIR="$CORESMITH_ROOT/app"')
        ->and($body)->toContain('readonly DATA_DIR="/var/lib/coresmith"')
        ->and($body)->toContain('readonly UPDATES_DIR="$DATA_DIR/updates"')
        ->and($body)->toContain('update_env CORESMITH_UPDATES_ENABLED "true"')
        ->and($body)->toContain('update_env CORESMITH_REPOSITORY "$CORESMITH_REPO"')
        ->and($body)->toContain(Release::SENTINEL)
        ->and($body)->toContain('name="${version:-0.0.0}-${commit:0:7}"')
        ->and($body)->toContain('chmod 700 "$UPDATES_DIR"')
        ->and($config)->toContain("env('CORESMITH_ROOT', '/opt/coresmith')")
        ->and($config)->toContain("env('CORESMITH_UPDATE_STATE_PATH', '/var/lib/coresmith/updates')");
});

test('the services the updater restarts are the ones the installer creates', function () {
    $units = installScriptUnits();

    expect($units)->toContain('/etc/systemd/system/' . PanelServices::HORIZON . '.service')
        ->and($units)->toContain('/etc/systemd/system/' . PanelServices::REVERB . '.service');
});

test('the update unit runs as the panel user and takes its request before it starts', function () {
    $units = installScriptUnits();
    preg_match('/coresmith-update\.service <<UNIT\n(.*?)\nUNIT/s', $units, $service);
    preg_match('/coresmith-update\.path <<UNIT\n(.*?)\nUNIT/s', $units, $path);
    $service = $service[1] ?? '';

    expect($service)->toContain('User=coresmith')
        ->and($service)->toContain('Type=oneshot')
        ->and($service)->toContain('WorkingDirectory=${INSTALL_DIR}')
        ->and($service)->toContain('ExecStartPre=-/bin/mv -f ${UPDATES_DIR}/request.json ${UPDATES_DIR}/request.taken.json')
        ->and($service)->toContain('ExecStart=${UNCONFINED}/usr/bin/php artisan coresmith:update --requested --no-interaction')
        ->and($service)->toContain('TimeoutStartSec=2h')
        ->and($service)->toContain('NoNewPrivileges=true')
        ->and($service)->toContain('ProtectSystem=full')
        ->and($service)->not->toContain('ProtectSystem=strict')
        ->and($path[1] ?? '')->toContain('PathExists=${UPDATES_DIR}/request.json')
        ->and($path[1] ?? '')->toContain('Unit=coresmith-update.service')
        ->and(installScriptBody())->toContain('run systemctl enable --now coresmith-update.path');
});

test('horizon and reverb write to the shared storage every release links to', function () {
    $units = installScriptUnits();

    expect(substr_count($units, 'ReadWritePaths=${SHARED_DIR}/storage'))->toBe(2)
        ->and($units)->not->toContain('ReadWritePaths=${INSTALL_DIR}/storage');
});

test('--version and --branch choose what is installed, and not both', function () {
    $both = runInstaller(['--version', '1.0.0', '--branch', 'main']);
    $junk = runInstaller(['--version', 'latest']);
    $help = runInstaller(['--help']);

    expect($both->getExitCode())->toBe(1)
        ->and($both->getErrorOutput() . $both->getOutput())->toContain('Pass --version or --branch, not both.')
        ->and($junk->getExitCode())->toBe(1)
        ->and($junk->getErrorOutput() . $junk->getOutput())->toContain('"latest" isn\'t a version like 1.2.3.')
        ->and($help->getOutput())->toContain('--version <x.y.z>')
        ->and($help->getOutput())->toContain('v' . trim((string) file_get_contents(base_path('VERSION'))))
        ->and($help->getOutput())->not->toContain('$CORESMITH_VERSION');
});

test('by default the installer installs the release it belongs to', function () {
    expect(installScriptBody())->toContain('"${CORESMITH_BRANCH:-v${INSTALL_VERSION:-$CORESMITH_VERSION}}"')
        ->and(installScriptBody())->toContain('CORESMITH_BRANCH=""');
});

function installScriptLegacyTree(string $version = "0.1.0\n"): array
{
    $base = realpath(sys_get_temp_dir()) . '/csl-' . bin2hex(random_bytes(4));
    $app = "{$base}/root/app";
    mkdir("{$app}/storage/app", 0755, true);
    file_put_contents("{$base}/gitconfig", '');
    file_put_contents("{$app}/VERSION", $version);
    file_put_contents("{$app}/.env", "APP_KEY=base64:keep\n");
    file_put_contents("{$app}/storage/app/kept.txt", 'kept');
    $env = ['GIT_CONFIG_GLOBAL' => "{$base}/gitconfig", 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_AUTHOR_NAME' => 'Coresmith', 'GIT_AUTHOR_EMAIL' => 'test@coresmith.test', 'GIT_COMMITTER_NAME' => 'Coresmith', 'GIT_COMMITTER_EMAIL' => 'test@coresmith.test'];

    foreach ([['git', 'init', '--quiet'], ['git', 'add', 'VERSION'], ['git', 'commit', '--quiet', '-m', 'Release'], ['git', 'tag', 'v0.1.0']] as $command) {
        (new Process($command, $app, $env))->mustRun();
    }

    return [$base, $env, trim((new Process(['git', 'rev-parse', 'HEAD'], $app, $env))->mustRun()->getOutput())];
}

function installScriptLegacyConvert(string $base, array $env, string $before = ''): Process
{
    $functions = installScriptFunctions('refuse_link', 'require_release_ref', 'valid_release_name', 'name_release', 'write_release_sentinel', 'switch_release', 'adopt_legacy_layout');
    $script = 'set -euo pipefail' . "\n"
        . 'CORESMITH_ROOT=' . escapeshellarg("{$base}/root") . "\n"
        . 'RELEASES_DIR="$CORESMITH_ROOT/releases"; SHARED_DIR="$CORESMITH_ROOT/shared"; INSTALL_DIR="$CORESMITH_ROOT/app"; RELEASE_DIR=""; PREVIOUS_RELEASE=""' . "\n"
        . 'CORESMITH_REPO="$INSTALL_DIR"; CORESMITH_BRANCH=""; INSTALL_VERSION=""; CORESMITH_VERSION="0.1.0"' . "\n"
        . "log() { printf '%s\\n' \"\$1\"; }\nsuccess() { :; }\nchown() { :; }\ntrust_repository() { :; }\n"
        . "fatal() { printf '%s\\n' \"\$1\" >&2; exit 1; }\n"
        . 'sudo() { if [ "$1" = "-u" ]; then shift 2; fi; "$@"; }' . "\n"
        . 'mv() { if [ "$1" = "-Tf" ]; then shift; command mv -f "$@"; else command mv "$@"; fi; }' . "\n"
        . 'git() { if [ "${3:-}" = rev-parse ] && [ "${4:-}" = --short=7 ]; then command git -C "$2" rev-parse HEAD | cut -c1-9; else command git "$@"; fi; }' . "\n"
        . "{$functions}\n{$before}\nadopt_legacy_layout\n";

    $process = new Process(['bash', '-c', $script], null, $env);
    $process->run();

    return $process;
}

function installScriptLegacyKept(string $base): bool
{
    return is_dir("{$base}/root/app") && !is_link("{$base}/root/app")
        && file_get_contents("{$base}/root/app/.env") === "APP_KEY=base64:keep\n"
        && file_get_contents("{$base}/root/app/storage/app/kept.txt") === 'kept'
        && !file_exists("{$base}/root/releases");
}

test('an install from before release directories is moved into them with its settings', function () {
    [$base, $env, $commit] = installScriptLegacyTree();

    $process = installScriptLegacyConvert($base, $env);

    $release = "{$base}/root/releases/0.1.0-" . substr($commit, 0, 7);
    $sentinel = json_decode((string) @file_get_contents("{$release}/.coresmith-release.json"), true);
    $link = @readlink("{$base}/root/app");

    try {
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($link)->toBe($release)
            ->and(file_get_contents("{$base}/root/shared/.env"))->toBe("APP_KEY=base64:keep\n")
            ->and(file_get_contents("{$base}/root/shared/storage/app/kept.txt"))->toBe('kept')
            ->and(readlink("{$release}/storage"))->toBe("{$base}/root/shared/storage")
            ->and(readlink("{$release}/.env"))->toBe("{$base}/root/shared/.env")
            ->and($sentinel['built_by'] ?? null)->toBe('installer')
            ->and($sentinel['version'] ?? null)->toBe('0.1.0')
            ->and(is_array($sentinel) && array_key_exists('tag', $sentinel) && $sentinel['tag'] === null)->toBeTrue()
            ->and(Release::fromDirectory($release)?->name)->toBe('0.1.0-' . substr($commit, 0, 7))
            ->and($process->getOutput())->toContain("Moved the existing install into {$release}; its settings and data are kept.");
    } finally {
        (new Process(['rm', '-rf', $base]))->run();
    }
});

test('an old install is not converted while the release it would move to cannot be fetched', function (string $before, string $error) {
    [$base, $env] = installScriptLegacyTree();

    $process = installScriptLegacyConvert($base, $env, $before);

    try {
        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toBe(str_replace('{base}', $base, $error) . "\n")
            ->and(installScriptLegacyKept($base))->toBeTrue()
            ->and(file_exists("{$base}/root/shared"))->toBeFalse();
    } finally {
        (new Process(['rm', '-rf', $base]))->run();
    }
})->with([
    'a release the repository does not have' => ['CORESMITH_VERSION="9.9.9"', '{base}/root/app has no v9.9.9, so nothing was changed. Pass --version <x.y.z> for a release it has, or --branch <name> for a branch.'],
    'a branch the repository does not have' => ['CORESMITH_BRANCH="nightly"', '{base}/root/app has no nightly, so nothing was changed. Pass --version <x.y.z> for a release it has, or --branch <name> for a branch.'],
    'a repository that cannot be reached' => ['CORESMITH_REPO=/nonexistent/coresmith.git', 'Could not reach /nonexistent/coresmith.git, so nothing was changed. Check the repository is reachable, then run the installer again.'],
]);

test('an old install whose VERSION cannot name a release is left where it is', function () {
    [$base, $env] = installScriptLegacyTree("../../x\n");

    $process = installScriptLegacyConvert($base, $env);

    try {
        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toBe("The install in {$base}/root/app has a VERSION Coresmith can't name a release after. Put a version like 1.2.3 in {$base}/root/app/VERSION, then run the installer again.\n")
            ->and(installScriptLegacyKept($base))->toBeTrue()
            ->and(glob("{$base}/x-*"))->toBe([]);
    } finally {
        (new Process(['rm', '-rf', $base]))->run();
    }
});

test('an old install is not converted into a linked shared directory', function () {
    [$base, $env] = installScriptLegacyTree();
    mkdir("{$base}/victim");
    symlink("{$base}/victim", "{$base}/root/shared");

    $process = installScriptLegacyConvert($base, $env);

    try {
        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toBe("{$base}/root/shared is a symbolic link, so the installer stopped rather than follow it as root. Put the real file or directory back, then run the installer again.\n")
            ->and(installScriptLegacyKept($base))->toBeTrue()
            ->and(scandir("{$base}/victim"))->toBe(['.', '..']);
    } finally {
        (new Process(['rm', '-rf', $base]))->run();
    }
});

test('an install that already uses release directories is left as it is', function () {
    $functions = installScriptFunctions('adopt_legacy_layout');
    $script = 'set -euo pipefail' . "\n" . 'INSTALL_DIR=/nonexistent/coresmith/app' . "\n{$functions}\nadopt_legacy_layout && echo untouched\n";
    $process = new Process(['bash', '-c', $script]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("untouched\n");
});

function installScriptScratch(): string
{
    $base = realpath(sys_get_temp_dir()) . '/csk-' . bin2hex(random_bytes(4));
    mkdir($base, 0700, true);

    return $base;
}

function installScriptRun(string $script, ?string $input = null, ?array $env = null): Process
{
    $process = new Process(['bash', '-c', "set -euo pipefail\nfatal() { printf '%s\\n' \"\$1\" >&2; exit 1; }\nlog() { printf '%s\\n' \"\$1\"; }\nsuccess() { :; }\n{$script}"], null, $env, $input);
    $process->run();

    return $process;
}

test('it stops before changing anything when something else has a web port, and says how to free it', function (string $sockets, string $refusal) {
    $process = installScriptRun("ss() { printf '%s\\n' " . escapeshellarg($sockets) . "; }\n" . installScriptFunctions('busy_web_port', 'refuse_busy_ports') . "\nrefuse_busy_ports\necho went on");

    expect(trim($process->getErrorOutput()))->toBe($refusal)
        ->and(trim($process->getOutput()))->toBe($refusal === '' ? 'went on' : '')
        ->and($process->getExitCode())->toBe($refusal === '' ? 0 : 1);
})->with([
    'nothing' => ['', ''],
    "Coresmith's own web server" => ["udp UNCONN 0 0 *:443 *:* users:((\"caddy\",pid=7,fd=7))\ntcp LISTEN 0 4096 *:80 *:* users:((\"caddy\",pid=7,fd=8))", ''],
    'a program using UDP 80, which Coresmith leaves alone' => ['udp UNCONN 0 0 0.0.0.0:80 0.0.0.0:* users:(("thing",pid=7,fd=7))', ''],
    'nginx' => ['tcp LISTEN 0 511 0.0.0.0:80 0.0.0.0:* users:(("nginx",pid=9,fd=6),("nginx",pid=8,fd=6))', 'Port 80 is in use by nginx, and Coresmith needs ports 80 and 443. If this machine can do without nginx, stop it with: systemctl disable --now nginx. Anything it serves goes offline. Then run the installer again.'],
    'a container' => ['tcp LISTEN 0 4096 [::]:443 [::]:* users:(("docker-proxy",pid=9,fd=4))', 'Port 443 is in use by a Docker container, and Coresmith needs ports 80 and 443. Stop that container or publish it on another port, then run the installer again.'],
    'Tailscale on its own address' => ['tcp LISTEN 0 4096 100.64.0.1:443 0.0.0.0:* users:(("tailscaled",pid=9,fd=4))', 'Port 443 is in use by Tailscale Serve, and Coresmith needs ports 80 and 443. Turn it off with: tailscale serve reset. Then run the installer again.'],
    'another program on a loopback address' => ['tcp LISTEN 0 4096 127.0.0.2:443 0.0.0.0:* users:(("next-server (v1",pid=9,fd=4))', 'Port 443 is in use by next-server (v1, and Coresmith needs ports 80 and 443. Stop it or move it to another port, then run the installer again.'],
    'a VPN, whose listener has no name' => ['udp UNCONN 0 0 0.0.0.0:443 0.0.0.0:*', 'UDP port 443 is in use, and Coresmith needs it for HTTP/3. A VPN such as WireGuard may be listening there. Move it to another port, then run the installer again.'],
]);

test('a machine without ss installs as before', function () {
    $process = installScriptRun("command() { return 1; }\n" . installScriptFunctions('busy_web_port', 'refuse_busy_ports') . "\nrefuse_busy_ports\necho went on");

    expect(trim($process->getOutput()))->toBe('went on')
        ->and($process->getExitCode())->toBe(0);
});

test('a release is named after its version and the first seven characters of its commit', function (string $version, ?string $name) {
    $base = installScriptScratch();
    file_put_contents("{$base}/VERSION", $version);
    $env = ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_AUTHOR_NAME' => 'Coresmith', 'GIT_AUTHOR_EMAIL' => 'test@coresmith.test', 'GIT_COMMITTER_NAME' => 'Coresmith', 'GIT_COMMITTER_EMAIL' => 'test@coresmith.test'];

    foreach ([['git', 'init', '--quiet'], ['git', 'add', 'VERSION'], ['git', 'commit', '--quiet', '-m', 'Release']] as $command) {
        (new Process($command, $base, $env))->mustRun();
    }

    $commit = trim((new Process(['git', 'rev-parse', 'HEAD'], $base, $env))->mustRun()->getOutput());
    $script = 'RELEASES_DIR=/releases; RELEASE_DIR=""' . "\n"
        . 'sudo() { if [ "$1" = "-u" ]; then shift 2; fi; "$@"; }' . "\n"
        . installScriptFunctions('valid_release_name', 'name_release') . "\n"
        . 'if name_release ' . escapeshellarg($base) . '; then printf "%s" "$RELEASE_DIR"; else printf "refused"; fi';
    $process = new Process(['bash', '-c', $script], null, $env);
    $process->run();

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getOutput())->toBe($name === null ? 'refused' : '/releases/' . str_replace('{commit}', substr($commit, 0, 7), $name));
})->with([
    'a release' => ['1.2.3', '1.2.3-{commit}'],
    'a pre-release' => ['1.2.3-beta.1', '1.2.3-beta.1-{commit}'],
    'a trailing newline' => ["1.2.3\n", '1.2.3-{commit}'],
    'no version at all' => ['', '0.0.0-{commit}'],
    'a path' => ['../../etc', null],
    'two numbers' => ['1.2', null],
    'a leading v' => ['v1.2.3', null],
]);

test('the installer accepts exactly the release names the updater can find', function () {
    $names = ['1.2.3-abcdef0', '1.2.3-beta.1-abcdef0', '0.0.0-0000000', '10.20.30-rc.1.x-0123456', '1.2.3-abcdef', '1.2.3-abcdef01', '1.2.3-ABCDEF0', '01.2.3-abcdef0', '1.2-abcdef0', '1.2.3--abcdef0', '1.2.3-..-abcdef0', '../1.2.3-abcdef0', '1.2.3-abcdef0/..', "1.2.3-abcdef0\nx", '1.2.3-a_b-abcdef0', ' 1.2.3-abcdef0'];
    $script = installScriptFunctions('valid_release_name') . "\n" . 'for name in "$@"; do if valid_release_name "$name"; then printf 1; else printf 0; fi; done';
    $process = new Process(['bash', '-c', $script, 'bash', ...$names]);
    $process->mustRun();

    expect(str_split($process->getOutput()))->toBe(array_map(fn(string $name): string => preg_match(ReleaseLayout::NAME, $name) === 1 ? '1' : '0', $names));
});

test('a fetched release is named and checked before anything is removed or moved for it', function () {
    $code = installScriptFunctions('install_coresmith_app');
    $named = strpos($code, 'name_release "$incoming" || {');

    expect($named)->not->toBeFalse()
        ->and($named)->toBeLessThan(strpos($code, 'rm -rf "$RELEASE_DIR"'))
        ->and($code)->not->toContain('--short=7')
        ->and(installScriptBody())->not->toContain('--short=7');
});

test('a fetched release whose VERSION cannot name it is removed again before the install stops', function () {
    $base = installScriptScratch();
    $env = ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_AUTHOR_NAME' => 'Coresmith', 'GIT_AUTHOR_EMAIL' => 'test@coresmith.test', 'GIT_COMMITTER_NAME' => 'Coresmith', 'GIT_COMMITTER_EMAIL' => 'test@coresmith.test'];
    mkdir("{$base}/origin");
    mkdir("{$base}/releases");
    file_put_contents("{$base}/origin/VERSION", "next\n");

    foreach ([['git', 'init', '--quiet', '--initial-branch=main'], ['git', 'add', 'VERSION'], ['git', 'commit', '--quiet', '-m', 'Next']] as $command) {
        (new Process($command, "{$base}/origin", $env))->mustRun();
    }

    $script = 'CORESMITH_REPO=' . escapeshellarg("file://{$base}/origin") . '; CORESMITH_BRANCH=main; INSTALL_VERSION=""; CORESMITH_VERSION=0.1.0; RELEASES_DIR=' . escapeshellarg("{$base}/releases") . '; SHARED_DIR=' . escapeshellarg("{$base}/shared") . '; RELEASE_DIR=""' . "\n"
        . "trust_repository() { :; }\n" . 'sudo() { if [ "$1" = "-u" ]; then shift 2; fi; "$@"; }' . "\n"
        . installScriptFunctions('valid_release_name', 'name_release', 'install_coresmith_app') . "\ninstall_coresmith_app\n";

    $process = installScriptRun($script, env: $env);
    $left = scandir("{$base}/releases");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain("The VERSION file in main isn't a version like 1.2.3, so Coresmith can't name the release. Install a release with --version <x.y.z>, or fix VERSION on that branch, then run the installer again.\n")
        ->and($left)->toBe(['.', '..']);
});

function installScriptLinkedLayout(string $base): string
{
    return 'CORESMITH_ROOT=' . escapeshellarg("{$base}/opt/coresmith") . '; DATA_DIR=' . escapeshellarg("{$base}/var/lib/coresmith") . '; APPS_DIR=' . escapeshellarg("{$base}/var/coresmith") . '; CONFIG_DIR=' . escapeshellarg("{$base}/etc/coresmith") . "\n"
        . 'RELEASES_DIR="$CORESMITH_ROOT/releases"; SHARED_DIR="$CORESMITH_ROOT/shared"; UPDATES_DIR="$DATA_DIR/updates"; ADDRESS_DIR="$DATA_DIR/address"; SETUP_TOKEN_FILE="$DATA_DIR/setup-token"' . "\n";
}

test('a link where the installer changes things as root stops it before anything changes', function (string $path) {
    $base = installScriptScratch();
    mkdir("{$base}/victim");
    @mkdir(dirname("{$base}/{$path}"), 0755, true);
    symlink("{$base}/victim", "{$base}/{$path}");

    $process = installScriptRun(installScriptLinkedLayout($base) . installScriptFunctions('refuse_link', 'refuse_linked_layout') . "\nrefuse_linked_layout\necho carried on\n");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toBe("{$base}/{$path} is a symbolic link, so the installer stopped rather than follow it as root. Put the real file or directory back, then run the installer again.\n")
        ->and($process->getOutput())->toBe('');
})->with([
    'releases' => ['opt/coresmith/releases'],
    'shared' => ['opt/coresmith/shared'],
    'the environment file' => ['opt/coresmith/shared/.env'],
    'updates' => ['var/lib/coresmith/updates'],
    'address requests' => ['var/lib/coresmith/address'],
    'the database' => ['var/lib/coresmith/database.sqlite'],
    'the setup token' => ['var/lib/coresmith/setup-token'],
]);

test('a layout without links carries on', function () {
    $base = installScriptScratch();
    mkdir("{$base}/opt/coresmith/shared", 0755, true);
    mkdir("{$base}/var/lib/coresmith/updates", 0755, true);
    touch("{$base}/opt/coresmith/shared/.env");

    $process = installScriptRun(installScriptLinkedLayout($base) . installScriptFunctions('refuse_link', 'refuse_linked_layout') . "\nrefuse_linked_layout\necho carried on\n");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("carried on\n");
});

test('creating the directories changes no owner or mode through a link', function () {
    $base = installScriptScratch();
    mkdir("{$base}/victim");
    mkdir("{$base}/var/lib/coresmith", 0755, true);
    symlink("{$base}/victim", "{$base}/var/lib/coresmith/updates");
    $calls = escapeshellarg("{$base}/calls.log");

    $process = installScriptRun(installScriptLinkedLayout($base)
        . "id() { return 0; }\nuseradd() { :; }\n"
        . "mkdir() { printf 'mkdir %s\\n' \"\$*\" >>{$calls}; }\nchown() { printf 'chown %s\\n' \"\$*\" >>{$calls}; }\nchmod() { printf 'chmod %s\\n' \"\$*\" >>{$calls}; }\n"
        . installScriptFunctions('refuse_link', 'create_user_and_dirs') . "\ncreate_user_and_dirs\n");
    $made = @file_get_contents("{$base}/calls.log");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain("{$base}/var/lib/coresmith/updates is a symbolic link")
        ->and($made)->toBeFalse();
});

test('the environment is never written through a link', function () {
    $base = installScriptScratch();
    mkdir("{$base}/shared");
    file_put_contents("{$base}/victim", "SECRET=keep\n");
    symlink("{$base}/victim", "{$base}/shared/.env");

    $process = installScriptRun('SHARED_DIR=' . escapeshellarg("{$base}/shared") . "\n" . installScriptFunctions('refuse_link', 'update_env') . "\nupdate_env APP_ENV production\n");
    $victim = file_get_contents("{$base}/victim");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain("{$base}/shared/.env is a symbolic link")
        ->and($victim)->toBe("SECRET=keep\n");
});

test('the environment is replaced by a file written beside it, never rewritten in place', function () {
    $base = installScriptScratch();
    mkdir("{$base}/shared");
    file_put_contents("{$base}/shared/.env", "APP_ENV=local\nKEEP=me\n");
    link("{$base}/shared/.env", "{$base}/before");

    $moves = escapeshellarg("{$base}/moves.log");
    $process = installScriptRun('SHARED_DIR=' . escapeshellarg("{$base}/shared") . "\n" . "mv() { printf '%s\\n' \"\$*\" >>{$moves}; command mv \"\$@\"; }\n" . installScriptFunctions('refuse_link', 'update_env') . "\nupdate_env APP_ENV production\n");
    $env = file_get_contents("{$base}/shared/.env");
    $before = file_get_contents("{$base}/before");
    $left = scandir("{$base}/shared");
    $moved = file_get_contents("{$base}/moves.log");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($env)->toBe("APP_ENV=production\nKEEP=me\n")
        ->and($before)->toBe("APP_ENV=local\nKEEP=me\n")
        ->and($left)->toBe(['.', '..', '.env'])
        ->and($moved)->toMatch('#^-f ' . preg_quote("{$base}/shared/.env.", '#') . '[A-Za-z0-9]{6} ' . preg_quote("{$base}/shared/.env", '#') . '\n$#');
});

test('root changes owners and modes only on paths it has just checked are not links', function () {
    foreach ([
        ['adopt_legacy_layout', 'refuse_link "$RELEASES_DIR" "$SHARED_DIR"', 'chown coresmith:coresmith "$RELEASES_DIR" "$SHARED_DIR"'],
        ['create_user_and_dirs', 'refuse_link "$RELEASES_DIR" "$SHARED_DIR" "$UPDATES_DIR" "$ADDRESS_DIR"', 'chown coresmith:coresmith "$CORESMITH_ROOT" "$RELEASES_DIR" "$SHARED_DIR" "$UPDATES_DIR" "$ADDRESS_DIR"'],
        ['create_user_and_dirs', 'refuse_link "$RELEASES_DIR" "$SHARED_DIR" "$UPDATES_DIR" "$ADDRESS_DIR"', 'chmod 700 "$UPDATES_DIR" "$ADDRESS_DIR"'],
        ['configure_environment', 'refuse_link "$DATA_DIR/database.sqlite"', 'chown coresmith:coresmith "$DATA_DIR/database.sqlite"'],
        ['configure_environment', 'refuse_link "$SHARED_DIR/.env"', 'chown coresmith:coresmith "$SHARED_DIR/.env"'],
        ['finalize', 'refuse_link "$SETUP_TOKEN_FILE"', 'install -o coresmith -g coresmith -m 600 /dev/null "$SETUP_TOKEN_FILE"'],
    ] as [$function, $check, $change]) {
        $code = installScriptFunctions($function);

        expect($code)->toContain($check)
            ->and($code)->toContain($change)
            ->and(strpos($code, $check))->toBeLessThan(strpos($code, $change));
    }
});

function installScriptReleases(string $base): string
{
    foreach (['0.0.9-ddddddd', '0.1.0-aaaaaaa', '0.2.0-bbbbbbb', '0.3.0-ccccccc', '.incoming-4242'] as $name) {
        mkdir("{$base}/releases/{$name}/public", 0755, true);
    }

    mkdir("{$base}/outside");
    file_put_contents("{$base}/outside/kept.txt", 'kept');
    file_put_contents("{$base}/releases/notes.txt", 'notes');
    symlink("{$base}/outside", "{$base}/releases/outside");

    return 'RELEASES_DIR=' . escapeshellarg("{$base}/releases") . "\n";
}

test('a run that switched releases removes every other release but the one it replaced', function () {
    $base = installScriptScratch();
    $script = installScriptReleases($base) . 'RELEASE_DIR="$RELEASES_DIR/0.3.0-ccccccc"; PREVIOUS_RELEASE="$RELEASES_DIR/0.2.0-bbbbbbb"' . "\n" . installScriptFunctions('prune_releases') . "\nprune_releases\n";

    $process = installScriptRun($script);
    $left = scandir("{$base}/releases");
    $outside = file_get_contents("{$base}/outside/kept.txt");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($left)->toBe(['.', '..', '0.2.0-bbbbbbb', '0.3.0-ccccccc', 'notes.txt', 'outside'])
        ->and($outside)->toBe('kept')
        ->and($process->getOutput())->toBe("Removed old release 0.0.9-ddddddd\nRemoved old release 0.1.0-aaaaaaa\nRemoved old release .incoming-4242\n");
});

test('a run that did not switch releases removes nothing', function (string $previous) {
    $base = installScriptScratch();
    $script = installScriptReleases($base) . 'RELEASE_DIR="$RELEASES_DIR/0.3.0-ccccccc"; PREVIOUS_RELEASE=' . $previous . "\n" . installScriptFunctions('prune_releases') . "\nprune_releases\n";

    $process = installScriptRun($script);
    $left = scandir("{$base}/releases");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($left)->toBe(['.', '..', '.incoming-4242', '0.0.9-ddddddd', '0.1.0-aaaaaaa', '0.2.0-bbbbbbb', '0.3.0-ccccccc', 'notes.txt', 'outside']);
})->with([
    'the same release' => ['"$RELEASE_DIR"'],
    'a first install' => ['""'],
]);

test('switching releases remembers the one it replaced', function () {
    $base = installScriptScratch();
    mkdir("{$base}/releases/0.1.0-aaaaaaa", 0755, true);
    mkdir("{$base}/releases/0.2.0-bbbbbbb", 0755, true);
    $script = 'CORESMITH_ROOT=' . escapeshellarg($base) . '; INSTALL_DIR="$CORESMITH_ROOT/app"; RELEASES_DIR="$CORESMITH_ROOT/releases"; PREVIOUS_RELEASE=""' . "\n"
        . "chown() { :; }\n" . 'mv() { if [ "$1" != "-Tf" ]; then command mv "$@"; elif shift && command mv --version >/dev/null 2>&1; then command mv -Tf "$@"; else command mv -hf "$@"; fi; }' . "\n"
        . installScriptFunctions('switch_release') . "\n"
        . 'RELEASE_DIR="$RELEASES_DIR/0.1.0-aaaaaaa"; switch_release; printf "[%s]" "$PREVIOUS_RELEASE"' . "\n"
        . 'RELEASE_DIR="$RELEASES_DIR/0.2.0-bbbbbbb"; switch_release; printf "[%s]" "$PREVIOUS_RELEASE"' . "\n";

    $process = installScriptRun($script);
    $link = readlink("{$base}/app");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("[][{$base}/releases/0.1.0-aaaaaaa]")
        ->and($link)->toBe("{$base}/releases/0.2.0-bbbbbbb");
});

test('old releases are removed only once the services are up on the new one', function () {
    expect(installScriptFunctions('finalize'))->toContain("    wait_for_service coresmith-reverb || healthy=false\n\n    if \$healthy; then\n        prune_releases\n");
});

test('the installer workflow runs whenever a file the machine test depends on changes', function () {
    $on = Yaml::parseFile(base_path('.github/workflows/installer.yml'))['on'];

    foreach (['config/coresmith.php', 'bootstrap/app.php', 'routes/api.php', 'routes/console.php', 'app/Http/Controllers/ReleaseProbeController.php'] as $path) {
        expect(is_file(base_path($path)))->toBeTrue("{$path} does not exist")
            ->and($on['push']['paths'])->toContain($path)
            ->and($on['pull_request']['paths'])->toContain($path);
    }

    expect($on['push']['paths'])->toBe($on['pull_request']['paths']);
});

function installScriptGitRelease(string $base, string $version): void
{
    $env = ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_AUTHOR_NAME' => 'Coresmith', 'GIT_AUTHOR_EMAIL' => 'test@coresmith.test', 'GIT_COMMITTER_NAME' => 'Coresmith', 'GIT_COMMITTER_EMAIL' => 'test@coresmith.test'];
    file_put_contents("{$base}/VERSION", $version);

    foreach ([['git', 'init', '--quiet'], ['git', 'add', 'VERSION'], ['git', 'commit', '--quiet', '-m', 'Release']] as $command) {
        (new Process($command, $base, $env))->mustRun();
    }
}

test('a sealed release records the version its name was checked with, never a second read', function () {
    $base = installScriptScratch();
    mkdir("{$base}/release");
    installScriptGitRelease("{$base}/release", "1.2.3\n");
    file_put_contents("{$base}/secret", 'root-only-secret');

    $script = 'RELEASES_DIR=' . escapeshellarg($base) . '; RELEASE_DIR=""' . "\n"
        . 'sudo() { if [ "$1" = "-u" ]; then shift 2; fi; "$@"; }' . "\n"
        . installScriptFunctions('valid_release_name', 'name_release', 'write_release_sentinel') . "\n"
        . 'name_release ' . escapeshellarg("{$base}/release") . "\n"
        . 'rm ' . escapeshellarg("{$base}/release/VERSION") . '; ln -s ' . escapeshellarg("{$base}/secret") . ' ' . escapeshellarg("{$base}/release/VERSION") . "\n"
        . 'write_release_sentinel ' . escapeshellarg("{$base}/release") . ' ""' . "\n";

    $process = installScriptRun($script, env: ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1']);
    $sentinel = (string) @file_get_contents("{$base}/release/.coresmith-release.json");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(json_decode($sentinel, true)['version'] ?? null)->toBe('1.2.3')
        ->and($sentinel)->not->toContain('root-only-secret');
});

test('the installer reads a release VERSION as the panel user, never as root', function () {
    $base = installScriptScratch();
    installScriptGitRelease($base, "1.2.3\n");
    $calls = escapeshellarg("{$base}/sudo.log");

    $script = 'RELEASES_DIR=/releases; RELEASE_DIR=""' . "\n"
        . "sudo() { printf '%s\\n' \"\$*\" >>{$calls}; if [ \"\$1\" = \"-u\" ]; then shift 2; fi; \"\$@\"; }\n"
        . installScriptFunctions('valid_release_name', 'name_release') . "\n"
        . 'name_release ' . escapeshellarg($base) . "\n";

    $process = installScriptRun($script, env: ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1']);
    $sudo = (string) @file_get_contents("{$base}/sudo.log");

    (new Process(['rm', '-rf', $base]))->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($sudo)->toContain("-u coresmith cat {$base}/VERSION\n")
        ->and(preg_match('#<\s*"\$[A-Za-z0-9_{}]*/VERSION"#', installScriptBody()))->toBe(0);
});

function installScriptRedisRun(string $directory, string $config, string $live = '', ?string $afterRestart = null, bool $horizon = false, string $service = 'redis-server'): Process
{
    file_put_contents("{$directory}/live", $live);
    file_put_contents("{$directory}/calls", '');

    $restart = $afterRestart === null
        ? 'awk \'$1 == "requirepass" { p = $2 } END { printf "%s", p }\' ' . escapeshellarg($config) . ' >"$D/live"'
        : 'printf %s ' . escapeshellarg($afterRestart) . ' >"$D/live"';

    $script = "set -euo pipefail\n"
        . 'D=' . escapeshellarg($directory) . "\n"
        . 'SHARED_DIR="$D"' . "\n"
        . 'REDIS_CONFIGS=' . escapeshellarg("{$directory}/missing.conf {$config}") . "\n"
        . "log() { :; }\nrun() { \"\$@\"; }\nfatal() { echo \"fatal: \$*\"; exit 1; }\nsleep() { :; }\n"
        . "systemctl() {\n    echo \"systemctl \$*\" >>\"\$D/calls\"\n    case \"\$*\" in\n"
        . '    "is-active --quiet coresmith-horizon") ' . ($horizon ? 'return 0' : 'return 3') . " ;;\n"
        . "    \"restart {$service}\") {$restart} ;;\n    restart*) return 5 ;;\n    esac\n}\n"
        . "redis-cli() {\n    echo \"redis-cli \$*\" >>\"\$D/calls\"\n    local live\n    live=\"\$(cat \"\$D/live\")\"\n"
        . "    if [ -z \"\$live\" ] || [ \"\${REDISCLI_AUTH:-}\" = \"\$live\" ]; then echo PONG; else echo 'NOAUTH Authentication required.'; fi\n}\n"
        . installScriptFunctions('env_value', 'refuse_link', 'redis_requires', 'redis_service', 'secure_redis')
        . "\nsecure_redis\nsecure_redis\n";

    $process = new Process(['bash', '-c', $script]);
    $process->run();

    return $process;
}

function installScriptRedisCalls(string $directory, string $prefix): array
{
    return array_values(array_filter(explode("\n", (string) file_get_contents("{$directory}/calls")), fn(string $call): bool => str_starts_with($call, $prefix)));
}

test("Coresmith's own Redis gets a password before the installer's commands use it", function () {
    $body = installScriptBody();

    expect($body)->toContain('readonly REDIS_CONFIGS="/etc/redis/redis.conf /etc/redis.conf /etc/valkey/valkey.conf /etc/redis6/redis6.conf"')
        ->and($body)->toContain('ensure_env_secret REDIS_PASSWORD "$(openssl rand -hex 32)"')
        ->and(strpos($body, 'ensure_env_secret REDIS_PASSWORD'))->toBeLessThan(strpos($body, "\n    secure_redis\n"))
        ->and(strpos($body, "\n    secure_redis\n"))->toBeLessThan(strpos($body, 'php artisan migrate --force'));
});

test('setting Redis password replaces any requirepass line, keeps the rest of its config, and waits for Redis to accept it', function () {
    $directory = installScriptScratch();
    $config = "{$directory}/redis.conf";
    file_put_contents($config, "bind 127.0.0.1 -::1\n# requirepass foobared\n  requirepass an-old-one\nport 6379\n");
    file_put_contents("{$directory}/.env", "APP_ENV=production\nREDIS_PASSWORD=Gener4tedRedisPassw0rd\n");

    $process = installScriptRedisRun($directory, $config);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(file_get_contents($config))->toBe("bind 127.0.0.1 -::1\nport 6379\nrequirepass Gener4tedRedisPassw0rd\n")
        ->and(installScriptRedisCalls($directory, 'systemctl restart'))->toBe(['systemctl restart redis-server'])
        ->and(file_get_contents("{$directory}/live"))->toBe('Gener4tedRedisPassw0rd');
});

test('Redis restarts under the name its system gives it', function (string $service) {
    $directory = installScriptScratch();
    $config = "{$directory}/redis.conf";
    file_put_contents($config, "port 6379\n");
    file_put_contents("{$directory}/.env", "REDIS_PASSWORD=Gener4tedRedisPassw0rd\n");

    $process = installScriptRedisRun($directory, $config, service: $service);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(last(installScriptRedisCalls($directory, 'systemctl restart')))->toBe("systemctl restart {$service}");
})->with(['redis-server', 'redis', 'valkey', 'redis6']);

test('a Redis that already asks for Coresmith\'s password keeps running, so Horizon hands over to the new release as usual', function () {
    $directory = installScriptScratch();
    $config = "{$directory}/redis.conf";
    file_put_contents($config, "port 6379\n# requirepass foobared\nrequirepass Gener4tedRedisPassw0rd\n");
    file_put_contents("{$directory}/.env", "REDIS_PASSWORD=Gener4tedRedisPassw0rd\n");

    $process = installScriptRedisRun($directory, $config, live: 'Gener4tedRedisPassw0rd', horizon: true);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(file_get_contents($config))->toBe("port 6379\nrequirepass Gener4tedRedisPassw0rd\n")
        ->and(installScriptRedisCalls($directory, 'systemctl'))->toBe([]);
});

test('Horizon stops before Redis takes a new password, so its jobs finish while Redis still answers it and the new release starts it', function () {
    $directory = installScriptScratch();
    $config = "{$directory}/redis.conf";
    file_put_contents($config, "port 6379\n");
    file_put_contents("{$directory}/.env", "REDIS_PASSWORD=Gener4tedRedisPassw0rd\n");

    $process = installScriptRedisRun($directory, $config, horizon: true);
    $finalize = installScriptFunctions('finalize');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and(installScriptRedisCalls($directory, 'systemctl'))->toBe([
            'systemctl is-active --quiet coresmith-horizon',
            'systemctl stop coresmith-horizon',
            'systemctl restart redis-server',
        ])
        ->and($finalize)->toContain("if systemctl is-active --quiet coresmith-horizon; then\n")
        ->and($finalize)->toContain("    else\n        run systemctl start coresmith-horizon\n");
});

test('a Redis that never asks for the new password stops the install and says where to look', function (string $afterRestart) {
    $directory = installScriptScratch();
    $config = "{$directory}/redis.conf";
    file_put_contents($config, "port 6379\n");
    file_put_contents("{$directory}/.env", "REDIS_PASSWORD=Gener4tedRedisPassw0rd\n");

    $process = installScriptRedisRun($directory, $config, afterRestart: $afterRestart);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain("fatal: Redis didn't accept Coresmith's new password. Its log is in journalctl -u redis-server, -u redis or -u valkey.");
})->with([
    'a different password' => ['something-else'],
    'still no password' => [''],
]);

test('the Redis password never reaches a command line', function () {
    $directory = installScriptScratch();
    $config = "{$directory}/redis.conf";
    file_put_contents($config, "port 6379\n");
    file_put_contents("{$directory}/.env", "REDIS_PASSWORD=Gener4tedRedisPassw0rd\n");

    installScriptRedisRun($directory, $config);

    expect(installScriptRedisCalls($directory, 'redis-cli'))->not->toBeEmpty()
        ->and(file_get_contents("{$directory}/calls"))->not->toContain('Gener4tedRedisPassw0rd');
});

test('the installer leaves the app and config folders to provisioning, so a rerun never hands apps\' files to Coresmith\'s user', function () {
    $body = installScriptBody();
    $directories = installScriptFunctions('create_user_and_dirs');

    expect($directories)->not->toContain('/var/coresmith')
        ->and($directories)->not->toContain('APPS_DIR')
        ->and($directories)->not->toContain('CONFIG_DIR')
        ->and($body)->not->toContain('readonly APPS_DIR=')
        ->and($body)->not->toContain('readonly CONFIG_DIR=')
        ->and($body)->toContain("ReadWritePaths=\${SHARED_DIR}/storage \${DATA_DIR}\nProtectKernelTunables=true");
});

function installScriptLogsRun(string $directory): Process
{
    $script = "set -euo pipefail\n"
        . 'D=' . escapeshellarg($directory) . "\n"
        . "HORIZON_LOG=\"\$D/horizon.log\"\nREVERB_LOG=\"\$D/reverb.log\"\nFPM_ERROR_LOG=\"\$D/fpm-error.log\"\n"
        . "fatal() { echo \"fatal: \$*\"; exit 1; }\n"
        . "chown() { echo \"chown \$*\" >>\"\$D/calls\"; }\n"
        . installScriptFunctions('refuse_link', 'secure_logs')
        . "\nsecure_logs\nsecure_logs\n";

    $process = new Process(['bash', '-c', $script]);
    $process->run();

    return $process;
}

test('Coresmith\'s logs are readable by Coresmith and root only, never by apps on its machine', function () {
    $directory = installScriptScratch();
    file_put_contents("{$directory}/horizon.log", "an old line\n");
    chmod("{$directory}/horizon.log", 0644);

    $process = installScriptLogsRun($directory);
    $mode = fn(string $file): string => substr(sprintf('%o', fileperms("{$directory}/{$file}")), -3);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput())
        ->and($mode('horizon.log'))->toBe('640')
        ->and($mode('reverb.log'))->toBe('640')
        ->and($mode('fpm-error.log'))->toBe('640')
        ->and(file_get_contents("{$directory}/horizon.log"))->toBe("an old line\n")
        ->and(array_unique(array_filter(explode("\n", (string) file_get_contents("{$directory}/calls")))))->toBe([
            "chown root:coresmith {$directory}/horizon.log",
            "chown root:coresmith {$directory}/reverb.log",
            "chown coresmith:coresmith {$directory}/fpm-error.log",
        ]);
});

test('a log that is a symbolic link stops the installer instead of being followed as root', function () {
    $directory = installScriptScratch();
    symlink('/etc/passwd', "{$directory}/reverb.log");

    $process = installScriptLogsRun($directory);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain("fatal: {$directory}/reverb.log is a symbolic link");
});

test('the install log, which holds the setup link, is readable by root only, before anything is written to it', function () {
    $main = installScriptFunctions('main');

    expect($main)->toContain("touch \"\$LOG_FILE\"\n    chmod 600 \"\$LOG_FILE\"\n    exec > >(tee -a \"\$LOG_FILE\") 2>&1")
        ->and(installScriptBody())->toContain("    create_systemd_services\n")
        ->and(installScriptFunctions('create_systemd_services'))->toContain("    secure_logs\n");
});

test("a re-run retires Ondřej Surý's deprecated Launchpad archive for PHP and its key, and leaves other archives alone", function (array $sources, array $keys, bool $retired) {
    $apt = installScriptScratch();
    $trusted = installScriptScratch();

    foreach ($sources as $source) {
        file_put_contents("{$apt}/{$source}", "Types: deb\n");
    }

    foreach ($keys as $key) {
        file_put_contents("{$trusted}/{$key}", 'key');
    }

    $process = installScriptRun('APT_SOURCES=' . escapeshellarg($apt) . "\nAPT_TRUSTED=" . escapeshellarg($trusted) . "\n" . installScriptFunctions('retire_php_ppa') . "\nretire_php_ppa\n");
    $left = [...array_map(basename(...), glob("{$apt}/*")), ...array_map(basename(...), glob("{$trusted}/*"))];
    (new Process(['rm', '-rf', $apt, $trusted]))->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($left)->toBe(array_values(array_diff([...$sources, ...$keys], ['ondrej-ubuntu-php-noble.sources', 'ondrej-ubuntu-php-jammy.list', 'ondrej-ubuntu-php.gpg'])))
        ->and(str_contains($process->getOutput(), 'Moving PHP to packages.sury.org'))->toBe($retired);
})->with([
    'a fresh machine' => [[], [], false],
    'Ubuntu 24.04 with the archive set up' => [['ondrej-ubuntu-php-noble.sources', 'ubuntu.sources'], [], true],
    'Ubuntu 22.04 with the archive and its key' => [['nodesource.list', 'ondrej-ubuntu-php-jammy.list'], ['nodesource.gpg', 'ondrej-ubuntu-php.gpg'], true],
    'another archive only' => [['nodesource.sources'], ['nodesource.gpg'], false],
]);

test('Ubuntu and Debian get PHP from packages.sury.org, signed by the key its keyring package installs', function (array $sources, bool $added) {
    $apt = installScriptScratch();

    foreach ($sources as $name => $content) {
        file_put_contents("{$apt}/{$name}", $content);
    }

    $process = installScriptRun('APT_SOURCES=' . escapeshellarg($apt) . "\nrun() { printf 'run %s\\n' \"\$*\"; }\nlsb_release() { printf 'noble\\n'; }\n" . installScriptFunctions('add_php_repository') . "\nadd_php_repository\n");
    $list = is_file("{$apt}/sury-php.list") ? file_get_contents("{$apt}/sury-php.list") : null;
    (new Process(['rm', '-rf', $apt]))->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(preg_match('~^run curl -fsSLo (/\S+)/debsuryorg-archive-keyring\.deb --retry 3 --connect-timeout 20 --max-time 120 https://packages\.sury\.org/debsuryorg-archive-keyring\.deb\nrun dpkg -i \1/debsuryorg-archive-keyring\.deb$~m', $process->getOutput()))->toBe($added ? 1 : 0)
        ->and($list)->toBe($added ? "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ noble main\n" : null);
})->with([
    'a fresh machine' => [[], true],
    'a machine with the source an older installer wrote' => [['sury-php.list' => "deb [signed-by=/usr/share/keyrings/deb.sury.org-archive-keyring.gpg] https://packages.sury.org/php/ bookworm main\n"], true],
    'a machine whose owner added packages.sury.org' => [['php.list' => "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ noble main\n"], false],
    'another archive only' => [['nodesource.sources' => "Types: deb\nURIs: https://deb.nodesource.com/node_24.x\n"], true],
]);

test("the PHP archive's keyring downloads into a directory only root can open, which is removed afterwards", function () {
    $apt = installScriptScratch();

    $process = installScriptRun('APT_SOURCES=' . escapeshellarg($apt) . "\nrun() { printf 'run %s\\n' \"\$*\"; if [ \"\$1\" = curl ]; then ls -ld \"\${3%/*}\"; fi; }\nlsb_release() { printf 'noble\\n'; }\n" . installScriptFunctions('add_php_repository') . "\nadd_php_repository\n");
    (new Process(['rm', '-rf', $apt]))->run();
    preg_match('~^run curl -fsSLo (/\S+)/debsuryorg-archive-keyring\.deb .*\n(\S+)~m', $process->getOutput(), $download);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($download[2] ?? '')->toMatch('/^drwx------[@+.]?$/')
        ->and($download[1])->not->toBe('/tmp')
        ->and(is_dir($download[1]))->toBeFalse();
});

test('every package refresh in the installer accepts an archive that changed its label', function () {
    preg_match_all('/apt-get update[^\n]*/', installScriptBody(), $matches);

    expect($matches[0])->not->toBeEmpty()->each->toContain(' --allow-releaseinfo-change-label');
});

test('a package refresh that meets a mirror in the middle of a sync is tried twice more', function (int $failures, int $exit, int $tries) {
    $process = installScriptRun("set -euo pipefail\nlog() { echo \"\$*\"; }\nsleep() { echo \"slept \$1\"; }\ntries=0\nrun() { tries=\$((tries + 1)); echo \"try \$tries\"; [ \"\$tries\" -gt {$failures} ]; }\n" . installScriptFunctions('refresh_packages') . "\nrefresh_packages\necho refreshed\n");

    expect($process->getExitCode())->toBe($exit)
        ->and(substr_count($process->getOutput(), 'try '))->toBe($tries)
        ->and(substr_count($process->getOutput(), 'slept 20'))->toBe($tries - 1)
        ->and(str_contains($process->getOutput(), 'refreshed'))->toBe($exit === 0);
})->with([
    'a healthy mirror' => [0, 0, 1],
    'one bad answer' => [1, 0, 2],
    'a mirror that stays broken' => [9, 1, 3],
]);

test('the installer drops the deprecated archive before its first package refresh, and needs no add-apt-repository', function () {
    expect(installScriptFunctions('install_system_packages'))->toMatch('/retire_php_ppa\n\s+refresh_packages\n\s+run apt-get install -y -qq ca-certificates curl gnupg lsb-release\n\s+add_php_repository\n\s+refresh_packages\n/')
        ->and(installScriptBody())->not->toContain('add-apt-repository')
        ->not->toContain('software-properties-common');
});

function installScriptSystem(string $system, string $body, string $stubs = ''): Process
{
    [$id, $name, $version] = explode('|', $system);
    $script = "set -euo pipefail\nOS_ID={$id}\nOS_NAME=" . escapeshellarg($name) . "\nOS_VERSION={$version}\nPHP_VERSION=8.5\nPKG_MANAGER=\nUNCONFINED=\n"
        . "warn() { echo \"warning: \$*\"; }\nsuccess() { echo \"ok: \$*\"; }\nfatal() { echo \"fatal: \$*\"; exit 1; }\nrun() { echo \"\$*\"; }\ncurl() { :; }\n"
        . $stubs . "\n"
        . installScriptFunctions('choose_package_manager', 'look_for_selinux', 'install_dnf_packages', 'start_unconfined', 'restart_after_crash', 'accept_postgres_passwords', 'close_mysql_root', 'as_coresmith')
        . "\n{$body}\n";

    return installScriptRun($script);
}

test('the installer knows the systems it has been tested on and warns about the rest', function (string $system, string $output, int $exit) {
    $process = installScriptSystem($system, 'choose_package_manager; echo "uses $PKG_MANAGER"');

    expect(trim($process->getOutput()))->toBe($output)
        ->and($process->getExitCode())->toBe($exit);
})->with([
    ['ubuntu|Ubuntu|24.04', 'uses apt', 0],
    ['debian|Debian GNU/Linux|13', 'uses apt', 0],
    ['rocky|Rocky Linux|9.8', 'uses dnf', 0],
    ['almalinux|AlmaLinux|10.1', 'uses dnf', 0],
    ['fedora|Fedora Linux|44', 'uses dnf', 0],
    ['amzn|Amazon Linux|2023', 'uses dnf', 0],
    ['debian|Debian GNU/Linux|11', "warning: Coresmith hasn't been tested on Debian GNU/Linux 11. Installing anyway.\nuses apt", 0],
    ['rocky|Rocky Linux|8.10', "warning: Coresmith hasn't been tested on Rocky Linux 8.10. Installing anyway.\nuses dnf", 0],
    ['amzn|Amazon Linux|2', "fatal: Coresmith doesn't install on Amazon Linux 2. Use Amazon Linux 2023.", 1],
    ['arch|Arch Linux|rolling', "fatal: Coresmith doesn't install on Arch Linux. It installs on Ubuntu, Debian, Rocky Linux, AlmaLinux, Fedora and Amazon Linux.", 1],
]);

test('each system gets PHP and Redis under the names it uses', function (string $system, array $installs, array $leaves) {
    $process = installScriptSystem($system, 'install_dnf_packages');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

    foreach ($installs as $line) {
        expect($process->getOutput())->toContain($line);
    }

    foreach ($leaves as $line) {
        expect($process->getOutput())->not->toContain($line);
    }
})->with([
    'Rocky Linux 9' => ['rocky|Rocky Linux|9.8', ['remi-release-9.rpm', 'dnf module enable php:remi-8.5 -y', 'dnf install -y --enablerepo=epel php-fpm ', ' php-process ', ' redis acl'], ['valkey']],
    'AlmaLinux 10' => ['almalinux|AlmaLinux|10.1', ['remi-release-10.rpm', ' php-fpm ', ' valkey acl'], [' redis acl']],
    'Fedora' => ['fedora|Fedora Linux|44', [' php-fpm ', ' redis acl'], ['remi-release', 'epel']],
    'Amazon Linux' => ['amzn|Amazon Linux|2023', [' php8.5-fpm ', ' php8.5-pecl-redis6 ', ' redis6 acl', '--allowerasing git curl'], ['remi-release', 'epel-release', ' php-fpm ']],
]);

test("where SELinux is on, Coresmith's own services start outside it and nothing else does", function (string $mode, bool $unconfined) {
    $directory = installScriptScratch();
    mkdir("{$directory}/packaged");
    file_put_contents("{$directory}/packaged/caddy.service", "[Service]\nUser=caddy\nExecStart=/usr/bin/caddy run --environ --config /etc/caddy/Caddyfile\nExecReload=/usr/bin/caddy reload --config /etc/caddy/Caddyfile --force\n");

    $process = installScriptSystem('rocky|Rocky Linux|9.8', 'look_for_selinux; start_unconfined caddy', "getenforce() { echo {$mode}; }\nSYSTEM_UNITS=" . escapeshellarg("{$directory}/packaged") . "\nLOCAL_UNITS=" . escapeshellarg("{$directory}/local") . "\nUNCONFINED_DROP_IN=coresmith-selinux.conf");
    $dropIn = "{$directory}/local/caddy.service.d/coresmith-selinux.conf";

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(is_file($dropIn))->toBe($unconfined);

    if ($unconfined) {
        expect(file_get_contents($dropIn))->toBe("[Service]\nExecStart=\nExecStart=/usr/bin/env /usr/bin/caddy run --environ --config /etc/caddy/Caddyfile\nExecReload=\nExecReload=/usr/bin/env /usr/bin/caddy reload --config /etc/caddy/Caddyfile --force\n")
            ->and($process->getOutput())->toContain('ok: SELinux is on, and stays on');
    }

    expect(installScriptBody())->not->toContain('semanage')
        ->and(installScriptUnits())->not->toContain('ExecStart=/usr/bin/php');
})->with([['Enforcing', true], ['Permissive', true], ['Disabled', false]]);

test('the services Coresmith relies on come back after a crash, unless their own unit already says so', function () {
    $directory = installScriptScratch();
    $systemctl = 'systemctl() { case "$*" in *LoadState*php-fpm.service) echo not-found ;; *LoadState*) echo loaded ;; *redis-server.service) echo always ;; *caddy.service) echo on-abnormal ;; *) echo no ;; esac; }';

    $process = installScriptSystem('almalinux|AlmaLinux|10.1', 'restart_after_crash caddy php-fpm redis-server valkey', $systemctl . "\nLOCAL_UNITS=" . escapeshellarg($directory) . "\nRESTART_DROP_IN=coresmith-restart.conf");

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(array_map('basename', array_map('dirname', glob("{$directory}/*.service.d/coresmith-restart.conf"))))->toBe(['caddy.service.d', 'valkey.service.d'])
        ->and(file_get_contents("{$directory}/caddy.service.d/coresmith-restart.conf"))->toBe("[Unit]\nStartLimitIntervalSec=0\n\n[Service]\nRestart=always\nRestartSec=2\n");
});

test('a database starts only once the system takes commands again after the package install', function () {
    $directory = installScriptScratch();
    $systemctl = 'systemctl() { echo "systemctl $*" >>' . escapeshellarg("{$directory}/calls") . '; [ "$(wc -l <' . escapeshellarg("{$directory}/calls") . ')" -ge 3 ]; }';

    $process = installScriptRun("set -euo pipefail\nsleep() { :; }\n{$systemctl}\n" . installScriptFunctions('wait_for_systemd') . "\nwait_for_systemd\necho ready\n");
    $engine = installScriptFunctions('install_database_engine');

    expect($process->getOutput())->toBe("ready\n")
        ->and(file("{$directory}/calls"))->toHaveCount(3)
        ->and($engine)->toContain("wait_for_systemd\n        run systemctl enable --now postgresql")
        ->and($engine)->toContain("wait_for_systemd\n        run systemctl enable --now mysqld");
});

test("PostgreSQL's packaged rule that refuses passwords on this server is replaced, and every other rule stays", function () {
    $directory = installScriptScratch();
    $rules = "local   all             all                                     peer\nhost    all             all             127.0.0.1/32            ident\nhost    all             all             ::1/128                 ident\nhost    shop            shop            10.0.0.0/8              md5\n";
    file_put_contents("{$directory}/pg_hba.conf", $rules);

    $process = installScriptSystem('rocky|Rocky Linux|9.8', 'accept_postgres_passwords; accept_postgres_passwords', 'sudo() { echo ' . escapeshellarg("{$directory}/pg_hba.conf") . '; }');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(file_get_contents("{$directory}/pg_hba.conf"))->toBe(str_replace('  ident', '  scram-sha-256', $rules))
        ->and(substr_count($process->getOutput(), "ALTER SYSTEM SET password_encryption = 'scram-sha-256';"))->toBe(1);
});

test('a MySQL whose root has no password is closed to everyone but root', function (string $open, string $loaded, array $statements) {
    $directory = installScriptScratch();
    $mysql = 'mysql() { case "$*" in *PLUGINS*) echo ' . $loaded . ' ;; *COUNT*) echo ' . $open . ' ;; *) echo "$4" >>' . escapeshellarg("{$directory}/ran") . ' ;; esac; }';

    $process = installScriptSystem('rocky|Rocky Linux|9.8', 'close_mysql_root', $mysql);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(array_filter(explode("\n", (string) @file_get_contents("{$directory}/ran"))))->toBe($statements);
})->with([
    'already closed' => ['0', '1', []],
    'open' => ['1', '0', ["INSTALL PLUGIN auth_socket SONAME 'auth_socket.so'", "ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket"]],
    'open, with the plugin there' => ['1', '1', ["ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket"]],
]);

test('Composer and Bun are found where sudo leaves /usr/local/bin out', function () {
    $process = installScriptSystem('rocky|Rocky Linux|9.8', 'PATH=/usr/bin:/bin:/usr/local/bin; as_coresmith composer install', 'sudo() { echo "$*"; }');

    expect($process->getOutput())->toBe("-u coresmith env PATH=/usr/bin:/bin:/usr/local/bin composer install\n")
        ->and(installScriptBody())->toContain('export PATH="$PATH:/usr/local/bin"')
        ->and(installScriptBody())->not->toMatch('/sudo -u coresmith (composer|bun) /');
});

test("Coresmith's own log starts a new file each day instead of growing for good, unless the owner chose another way", function (string $env, string $stack) {
    $directory = sys_get_temp_dir() . '/coresmith-daily-logs-' . getmypid();
    @mkdir($directory, 0700, true);
    file_put_contents($directory . '/.env', $env);

    $process = runInstallScriptFunctions($directory, 'use_daily_logs; env_value LOG_STACK');

    @unlink($directory . '/.env');
    @rmdir($directory);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe($stack . "\n")
        ->and(installScriptFunctions('configure_environment'))->toContain("\n    use_daily_logs\n");
})->with([
    'the one file every install started with' => ["APP_NAME=Coresmith\nLOG_STACK=single\nLOG_LEVEL=debug\n", 'daily'],
    'no choice made' => ["APP_NAME=Coresmith\n", 'daily'],
    "the owner's own" => ["APP_NAME=Coresmith\nLOG_STACK=stderr,daily\n", 'stderr,daily'],
]);
