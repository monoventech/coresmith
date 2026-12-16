<?php

declare(strict_types=1);

use App\Services\Logs\LogEntryParser;
use App\Services\Logs\LogQuery;
use App\Services\Logs\ServerLogs;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function serverLogsRun(string $body): array
{
    $parser = app(LogEntryParser::class);

    return $parser->entries($parser->sections("==b0undary== meta\n1795500000\n+0000\n" . $body, 'b0undary'), null);
}

function serverLogsJournal(string $message, array $fields = []): string
{
    return json_encode(array_merge(['__REALTIME_TIMESTAMP' => '1795521601000000', 'PRIORITY' => '6', 'MESSAGE' => $message], $fields));
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 12:00:00'));
});

test('the server read covers every app\'s requests, the web server, sign-ins, blocked addresses, the apps and system warnings', function () {
    $script = app(ServerLogs::class)->script(new LogQuery('15m', "x'y"), 'b0undary');
    $since = now()->subMinutes(15)->getTimestamp();

    expect($script)->toContain("echo '==b0undary== requests'")
        ->not->toContain('"host":')
        ->toContain("journalctl -o json --no-pager -n 500 -u caddy --since=@{$since}")
        ->toContain('-u ssh -u sshd')
        ->toContain("'/var/log/fail2ban.log'")
        ->toContain("systemctl list-units 'coresmith-app-*' --all --plain --no-legend")
        ->toContain("systemctl list-units 'coresmith-svc-*' --all --plain --no-legend")
        ->not->toContain('--unit=coresmith-app-*')
        ->toContain('-p warning')
        ->toContain(" | grep -F -i -e 'x'\\''y'");
});

test('the apps are read by the unit names systemd knows, because a unit pattern makes journalctl walk every unit it has ever logged, and of services only what systemd says', function (string $listed, string $services, array $expected) {
    $directory = sys_get_temp_dir() . '/coresmith logs ' . Str::random(12);
    File::ensureDirectoryExists($directory);

    try {
        foreach ([
            'systemctl' => 'case "$*" in "list-units coresmith-app-* --all --plain --no-legend") printf "%b" "$LISTED" ;; "list-units coresmith-svc-* --all --plain --no-legend") printf "%b" "$SERVICES" ;; *) exit 1 ;; esac',
            'journalctl' => 'echo "$*" >> "$LOG"',
        ] as $name => $body) {
            File::put("{$directory}/{$name}", "#!/bin/bash\n{$body}\n");
            chmod("{$directory}/{$name}", 0755);
        }

        $script = app(ServerLogs::class)->script(new LogQuery('15m', ''), 'b0undary');
        $apps = collect(explode("\n", $script))->first(fn(string $line): bool => str_starts_with($line, "echo '==b0undary== apps'"));
        $process = new Process(['bash', '-c', (string) $apps], null, ['PATH' => "{$directory}:" . getenv('PATH'), 'LISTED' => $listed, 'SERVICES' => $services, 'LOG' => "{$directory}/log"]);
        $process->run();

        expect(File::exists("{$directory}/log") ? explode("\n", trim(File::get("{$directory}/log"))) : [])->toBe(array_map(fn(string $read): string => $read . ' --since=@' . now()->subMinutes(15)->getTimestamp(), $expected));
    } finally {
        File::deleteDirectory($directory);
    }
})->with([
    'two app units' => ['coresmith-app-shop-fpm.service loaded active running PHP\ncoresmith-app-shop-queue.service loaded inactive dead Queue\n', '', ['-o json --no-pager -n 500 -u coresmith-app-shop-fpm.service -u coresmith-app-shop-queue.service']],
    'an app and a service' => ['coresmith-app-shop-fpm.service loaded active running PHP\n', 'coresmith-svc-bot.service loaded active running Bot\n', ['-o json --no-pager -n 500 -u coresmith-app-shop-fpm.service', '-o json --no-pager -n 500 -u coresmith-svc-bot.service _PID=1']],
    'nothing yet' => ['', '', []],
]);

test('each engine says what happened to it, with what PostgreSQL adds to an error kept beside it', function () {
    $entries = serverLogsRun(implode("\n", [
        '==b0undary== databases PostgreSQL',
        '900 1795521700',
        '2026-11-24 11:58:01.200 UTC [811] LOG:  checkpoint starting: time',
        '2026-11-24 11:58:02.100 UTC [2207] shop_app@shop ERROR:  duplicate key value violates unique constraint "users_email_key"',
        '2026-11-24 11:58:02.100 UTC [2207] shop_app@shop DETAIL:  Key (email) already exists.',
        '2026-11-24 11:58:02.100 UTC [2207] shop_app@shop STATEMENT:  INSERT INTO users (email) VALUES ($1)',
        '2026-11-24 11:58:03.000 UTC [811] LOG:  checkpoint complete: wrote 3 buffers',
        '2026-11-24 11:58:04.000 UTC [2210] FATAL:  sorry, too many clients already',
        '==b0undary== databases MySQL',
        '300 1795521700',
        "2026-11-24T11:58:05.000000Z 12 [Warning] [MY-010055] [Server] IP address '10.0.0.9' could not be resolved",
        '==b0undary== databases MariaDB',
        '300 1795521700',
        '2026-11-24  9:58:06 0 [ERROR] InnoDB: Cannot allocate memory for the buffer pool',
        '==b0undary== engines',
        serverLogsJournal('Ready to accept connections tcp', ['_SYSTEMD_UNIT' => 'coresmith-redis-6380.service']),
        serverLogsJournal('Failed with result \'exit-code\'.', ['UNIT' => 'mariadb.service', '_PID' => '1']),
        '',
    ]));

    expect(array_map(fn(array $entry): array => [$entry['source'], $entry['process'], $entry['level'], $entry['text'], $entry['more']], $entries))->toBe([
        ['databases', 'PostgreSQL', 'error', '[2207] shop_app@shop ERROR:  duplicate key value violates unique constraint "users_email_key"', ['  DETAIL:  Key (email) already exists.', '  STATEMENT:  INSERT INTO users (email) VALUES ($1)']],
        ['databases', 'PostgreSQL', 'error', '[2210] FATAL:  sorry, too many clients already', []],
        ['databases', 'MySQL', 'warning', "12 [Warning] [MY-010055] [Server] IP address '10.0.0.9' could not be resolved", []],
        ['databases', 'MariaDB', 'error', '0 [ERROR] InnoDB: Cannot allocate memory for the buffer pool', []],
        ['databases', 'Redis', 'info', 'Ready to accept connections tcp', []],
        ['databases', 'MariaDB', 'error', "Failed with result 'exit-code'.", []],
    ]);
});

test('the engines keep their warnings out of the system log, so nothing shows twice', function (string $unit) {
    expect(serverLogsRun("==b0undary== system\n" . serverLogsJournal('Aborted connection', ['_SYSTEMD_UNIT' => $unit, 'PRIORITY' => '4']) . "\n"))->toBe([]);
})->with(['postgresql@16-main.service', 'postgresql.service', 'mysql.service', 'mysqld.service', 'mariadb.service', 'coresmith-redis-6380.service', 'redis-server.service']);

test('only the two newest files of an engine are read, oldest first', function () {
    $directory = sys_get_temp_dir() . '/coresmith-engines-' . Str::random(8);
    File::ensureDirectoryExists("{$directory}/bin");
    File::put("{$directory}/bin/stat", "#!/bin/bash\n[ \"\$2\" = %s ] && echo 4 || echo '4 1795521700'\n");
    chmod("{$directory}/bin/stat", 0755);

    try {
        foreach (['Mon' => 300, 'Tue' => 200, 'Wed' => 100] as $day => $ago) {
            File::put("{$directory}/postgresql-{$day}.log", "{$day}\n");
            touch("{$directory}/postgresql-{$day}.log", time() - $ago);
        }

        $line = collect(explode("\n", app(ServerLogs::class)->script(new LogQuery('7d'), 'b0undary')))->first(fn(string $line): bool => str_contains($line, 'databases PostgreSQL'));
        $process = new Process(['bash', '-c', str_replace('/var/lib/pgsql/data/log', $directory, (string) $line)], null, ['PATH' => "{$directory}/bin:" . getenv('PATH')]);
        $process->run();

        expect(explode("\n", trim($process->getOutput())))->toBe(['==b0undary== databases PostgreSQL', '4 1795521700', 'Tue', '==b0undary== databases PostgreSQL', '4 1795521700', 'Wed']);
    } finally {
        File::deleteDirectory($directory);
    }
});

test('on a server, a request names the host it was for', function () {
    $line = json_encode(['ts' => 1795521601.0, 'request' => ['host' => 'shop.example.com', 'method' => 'GET', 'uri' => '/cart'], 'status' => 200, 'duration' => 0.02], JSON_UNESCAPED_SLASHES);

    expect(serverLogsRun("==b0undary== requests\n0 0\n{$line}\n")[0]['text'])->toBe('GET shop.example.com/cart 200 20ms');
});

test('sign-ins, the web server and blocked addresses each keep their own source', function () {
    $entries = serverLogsRun(implode("\n", [
        '==b0undary== signins',
        serverLogsJournal('Accepted publickey for deploy from 198.51.100.7 port 51234 ssh2'),
        '==b0undary== web',
        serverLogsJournal('{"level":"error","msg":"could not get certificate from issuer"}', ['PRIORITY' => '3']),
        '==b0undary== firewall',
        '120 1795521700',
        '2026-11-24 12:00:05,123 fail2ban.actions [811]: NOTICE  [sshd] Ban 203.0.113.9',
        '',
    ]));

    expect(array_column($entries, 'source'))->toBe(['signins', 'web', 'firewall'])
        ->and($entries[1]['level'])->toBe('error')
        ->and($entries[2]['text'])->toBe('fail2ban.actions [811]: NOTICE  [sshd] Ban 203.0.113.9');
});

test('app events name the app and process they came from', function () {
    $entries = serverLogsRun(implode("\n", [
        '==b0undary== apps',
        serverLogsJournal('coresmith-app-shop-worker.service: Main process exited, code=exited, status=1/FAILURE', ['_PID' => '1', 'UNIT' => 'coresmith-app-shop-worker.service']),
        serverLogsJournal('PHP Warning:  Undefined variable $total in /var/www/cart.php on line 12', ['SYSLOG_IDENTIFIER' => 'coresmith-app-shop-php', '_SYSTEMD_UNIT' => 'coresmith-app-shop-fpm.service', 'PRIORITY' => '4']),
        '',
    ]));

    expect(array_column($entries, 'process'))->toBe(['shop-worker', 'shop-php'])
        ->and(array_column($entries, 'level'))->toBe(['error', 'warning']);
});

test('system warnings leave out what the other sources already show', function () {
    $entries = serverLogsRun(implode("\n", [
        '==b0undary== system',
        serverLogsJournal('Out of memory: Killed process 4242 (node)', ['PRIORITY' => '3', '_TRANSPORT' => 'kernel']),
        serverLogsJournal('error: could not load host key', ['_SYSTEMD_UNIT' => 'ssh.service', 'PRIORITY' => '3']),
        serverLogsJournal('coresmith-app-shop-web.service: Failed with result \'exit-code\'.', ['UNIT' => 'coresmith-app-shop-web.service', 'PRIORITY' => '4']),
        '',
    ]));

    expect($entries)->toHaveCount(1)
        ->and($entries[0])->toMatchArray(['source' => 'system', 'level' => 'error', 'text' => 'Out of memory: Killed process 4242 (node)']);
});

test("the system read skips the firewall's packet log before it takes the newest lines, and searches before that too", function () {
    $script = app(ServerLogs::class)->script(new LogQuery('1h', 'oom'), 'b0undary');
    $system = collect(explode("\n", $script))->first(fn(string $line): bool => str_contains($line, '== system'));

    expect($system)->toContain('journalctl -o json --no-pager -r -p warning')
        ->toContain("grep -v -F '\"MESSAGE\":\"[UFW '")
        ->and(strpos($system, "grep -F -i -e 'oom'"))->toBeLessThan(strpos($system, 'head -n 500'))
        ->and($system)->toEndWith('head -n 500 | tac');
});

test("Coresmith's own sign-ins stay out of Sign-ins, and everyone else's stay in", function () {
    $parser = app(LogEntryParser::class);
    $entries = $parser->entries($parser->sections(implode("\n", [
        "==b0undary== meta\n1795500000\n+0000",
        '==b0undary== signins',
        serverLogsJournal('Accepted publickey for root from 127.0.0.1 port 49984 ssh2: ED25519 SHA256:CoresmithKeyFingerprint', ['_PID' => '700']),
        serverLogsJournal('pam_unix(sshd:session): session opened for user root(uid=0) by root(uid=0)', ['_PID' => '700']),
        serverLogsJournal('Accepted publickey for oseughu from 192.168.0.250 port 58747 ssh2: ED25519 SHA256:SomeoneElsesKey', ['_PID' => '701']),
        serverLogsJournal('pam_unix(sshd:session): session opened for user oseughu(uid=1000) by oseughu(uid=0)', ['_PID' => '701']),
        serverLogsJournal('pam_unix(sshd:session): session closed for user root', ['_PID' => '700']),
        '',
    ]), 'b0undary'), null, [], 'SHA256:CoresmithKeyFingerprint');

    expect(array_column($entries, 'text'))->toBe([
        'Accepted publickey for oseughu from 192.168.0.250 port 58747 ssh2: ED25519 SHA256:SomeoneElsesKey',
        'pam_unix(sshd:session): session opened for user oseughu(uid=1000) by oseughu(uid=0)',
    ]);
});

test("the server read knows Coresmith's own key by its fingerprint", function () {
    expect(ServerLogs::keyFingerprint('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl coresmith'))
        ->toBe('SHA256:' . rtrim(base64_encode(hash('sha256', base64_decode('AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl'), true)), '='))
        ->and(ServerLogs::keyFingerprint(null))->toBeNull()
        ->and(ServerLogs::keyFingerprint('not a key'))->toBeNull();
});
