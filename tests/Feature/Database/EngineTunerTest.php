<?php

declare(strict_types=1);

use App\Enums\DatabaseType;
use App\Exceptions\EngineBusy;
use App\Exceptions\EngineSettingsRefused;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineSettings;
use App\Services\Database\EngineTuner;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSSHTransport;

const ENGINE_TOOLS = [
    'flock' => 'exit 0',
    'sleep' => 'exit 0',
    'sudo' => 'shift 2; exec "$@"',
    'seq' => 'echo 1 2 3',
    'journalctl' => 'cat "$ROOT/journal" 2>/dev/null',
    'systemctl' => '[ "$1" != reset-failed ] || { echo "$*" >> "$ROOT/resets"; exit 0; }; if [ "$1" = list-units ]; then [ -f "$ROOT/running" ] || echo "postgresql@16-main.service loaded failed failed"; exit 0; fi; echo "$*" >> "$ROOT/restarts"; if [ -f "$ROOT/refuses" ] && grep -q "$(cat "$ROOT/refuses")" "$ROOT/conf"; then rm -f "$ROOT/running"; else cp "$ROOT/conf" "$ROOT/running" 2>/dev/null || : > "$ROOT/running"; fi',
    'psql' => <<<'BASH'
        for said in "$@"; do last=$said; case "$said" in 'ALTER SYSTEM'*) echo "$said" >> "$ROOT/conf" ;; esac; done
        [ -f "$ROOT/running" ] || { echo 'could not connect' >&2; exit 2; }
        case "$last" in
            *data_directory*) echo "$ROOT" ;;
            *shared_buffers*=*pg_size_bytes*) grep -q "shared_buffers = '512MB'" "$ROOT/running" && echo t || echo f ;;
            'SELECT true') echo t ;;
        esac
        BASH,
    'mysql' => <<<'BASH'
        for said in "$@"; do last=$said; done
        [ -f "$ROOT/running" ] || exit 1
        case "$last" in
            *VERSION*) cat "$ROOT/version" ;;
            'SET GLOBAL'*) echo "$last" >> "$ROOT/live"; [ ! -f "$ROOT/refuses" ] || { echo 'ERROR 1238 (HY000)'; exit 1; } ;;
            *@@max_connections*) grep -q 'max_connections = 151' "$ROOT/running" && echo 1 || echo 0 ;;
            'SELECT 1') echo 1 ;;
        esac
        BASH,
];

function engineConnection(FakeSSHTransport $transport, string $os = 'ubuntu'): SSHConnection
{
    $server = Server::factory()->create(['host_key_fingerprint' => null, 'os_name' => $os, 'name' => 'forge-01']);

    return (new SSHConnection($server, $transport))->connect();
}

/**
 * @param  array<string, string>  $files
 * @param  array<string, string>  $tools
 * @return array{exit: int, output: string, files: array<string, string>}
 */
function engineRun(DatabaseType $type, array $files = [], string $os = 'ubuntu', bool $now = true, array $tools = []): array
{
    $root = realpath(sys_get_temp_dir()) . '/cse-' . bin2hex(random_bytes(4));
    mkdir("{$root}/bin", 0700, true);

    foreach (['conf' => "old = 1\n", 'running' => "old = 1\n", ...$files] as $name => $content) {
        file_put_contents("{$root}/{$name}", $content);
    }

    foreach ([...ENGINE_TOOLS, ...$tools] as $tool => $body) {
        file_put_contents("{$root}/bin/{$tool}", "#!/bin/bash\n{$body}\n");
        chmod("{$root}/bin/{$tool}", 0755);
    }

    $transport = (new FakeSSHTransport)->respondTo('shared_preload_libraries', "could not change directory to \"/home/deploy\": Permission denied\nloads 1 auto_explain\n");
    $settings = new EngineSettings($type === DatabaseType::Postgresql ? 512 : 384, $type === DatabaseType::Postgresql ? 100 : 151);
    $tuner = app(EngineTuner::class);
    $now ? $tuner->apply(engineConnection($transport, $os), $type, $settings, 4096) : $tuner->prepare(engineConnection($transport, $os), $type, $settings, 4096);

    $command = collect($transport->commands())->last();
    $command = str_replace(['postgresql.auto.conf', DatabaseManager::LOCK, '/etc/mysql/conf.d/coresmith-memory.cnf', '/etc/my.cnf.d/coresmith-memory.cnf'], ['conf', "{$root}/lock", "{$root}/conf", "{$root}/conf"], (string) $command);

    $process = new Process(['bash', '-c', $command], null, ['PATH' => "{$root}/bin:" . getenv('PATH'), 'ROOT' => $root]);
    $process->run();

    $left = [];

    foreach (array_diff(scandir($root) ?: [], ['.', '..', 'bin', 'lock', 'journal', 'version', 'refuses']) as $file) {
        $left[$file] = (string) file_get_contents("{$root}/{$file}");
    }

    File::deleteDirectory($root);

    return ['exit' => (int) $process->getExitCode(), 'output' => trim($process->getOutput()), 'files' => $left];
}

test('PostgreSQL restarts once with the new settings, and keeps the libraries it loads', function () {
    $ran = engineRun(DatabaseType::Postgresql);

    expect($ran['exit'])->toBe(0)
        ->and($ran['output'])->toBe('')
        ->and($ran['files'])->toHaveKeys(['conf', 'running', 'restarts'])->not->toHaveKey('conf.coresmith')
        ->and($ran['files']['restarts'])->toBe("restart postgresql\n")
        ->and(explode("\n", trim($ran['files']['running'])))->toBe([
            'old = 1',
            "ALTER SYSTEM SET shared_buffers = '512MB';",
            "ALTER SYSTEM SET max_connections = '100';",
            "ALTER SYSTEM SET effective_cache_size = '2048MB';",
            "ALTER SYSTEM SET work_mem = '10MB';",
            "ALTER SYSTEM SET maintenance_work_mem = '128MB';",
            "ALTER SYSTEM SET shared_preload_libraries = 'auto_explain', 'pg_stat_statements';",
        ]);
});

test('what PostgreSQL loads is never guessed', function () {
    expect(fn() => app(EngineTuner::class)->apply(engineConnection((new FakeSSHTransport)->respondTo('shared_preload_libraries', 'could not change directory')), DatabaseType::Postgresql, new EngineSettings(512, 100), 4096))
        ->toThrow(EngineSettingsRefused::class, "Coresmith couldn't read what PostgreSQL loads on forge-01, so nothing changed. Try again.");
});

test('an engine that does not start with the new settings gets its old ones back', function (DatabaseType $type, string $os, array $files, string $unit, string $reason) {
    $ran = engineRun($type, $files, $os);

    expect($ran['exit'])->toBe(3)
        ->and($ran['output'])->toBe("coresmith-engine: {$reason}")
        ->and($ran['files']['conf'])->toBe("old = 1\n")
        ->and($ran['files']['running'])->toBe("old = 1\n")
        ->and($ran['files'])->not->toHaveKey('conf.coresmith')
        ->and($ran['files']['restarts'])->toBe("restart {$unit}\nrestart {$unit}\n")
        ->and(substr_count($ran['files']['resets'], 'reset-failed'))->toBe(2);
})->with([
    'PostgreSQL' => [DatabaseType::Postgresql, 'ubuntu', ['refuses' => 'shared_buffers', 'journal' => "Starting\n2026-12-16 07:00:00 UTC [12] FATAL:  could not map anonymous shared memory: Cannot allocate memory\n"], 'postgresql', 'FATAL:  could not map anonymous shared memory: Cannot allocate memory'],
    'MariaDB' => [DatabaseType::Mysql, 'debian', ['refuses' => 'innodb_buffer_pool_size', 'version' => '11.8.3-MariaDB-0+deb13u1', 'journal' => "2026-12-16  7:00:00 0 [ERROR] InnoDB: Cannot allocate memory for the buffer pool\n"], 'mysql', '[ERROR] InnoDB: Cannot allocate memory for the buffer pool'],
    'nothing in the log' => [DatabaseType::Postgresql, 'rocky', ['refuses' => 'shared_buffers'], 'postgresql', 'refused'],
]);

test('a failed start is noticed at once, and a slow one is given its time', function (string $runs, int $exit) {
    $ran = engineRun(DatabaseType::Postgresql, tools: [
        'systemctl' => $runs,
        'sleep' => 'echo . >> "$ROOT/waits"; [ "$(wc -l < "$ROOT/waits")" -lt 2 ] || cp "$ROOT/conf" "$ROOT/running"',
    ]);

    expect($ran['exit'])->toBe($exit)
        ->and(substr_count($ran['files']['waits'] ?? '', '.'))->toBe($exit === 0 ? 2 : 0);
})->with([
    'failed' => ['[ "$1" != reset-failed ] || exit 0; if [ "$1" = list-units ]; then [ -f "$ROOT/running" ] || echo "postgresql@16-main.service loaded failed failed"; else rm -f "$ROOT/running"; fi', 3],
    'slow' => ['if [ "$1" = restart ]; then rm -f "$ROOT/running"; fi', 0],
    'slow beside an old cluster that failed before' => ['if [ "$1" = list-units ]; then echo "postgresql@14-main.service loaded failed failed"; elif [ "$1" = restart ]; then rm -f "$ROOT/running"; fi', 0],
]);

test('an engine that stays down is said to be down', function () {
    $ran = engineRun(DatabaseType::Postgresql, ['refuses' => 'old = 1']);

    expect($ran['exit'])->toBe(3)
        ->and($ran['output'])->toBe("coresmith-engine: refused\ncoresmith-engine: down");
});

test('MySQL takes the new settings without a restart, and keeps them for the next one', function () {
    $ran = engineRun(DatabaseType::Mysql, ['version' => '8.4.5']);

    expect($ran['exit'])->toBe(0)
        ->and($ran['files'])->not->toHaveKeys(['restarts', 'conf.coresmith'])
        ->and($ran['files']['live'])->toBe("SET GLOBAL max_connections = 151; SET GLOBAL innodb_buffer_pool_size = 402653184\n")
        ->and($ran['files']['conf'])->toBe("[mysqld]\ninnodb_buffer_pool_size = 384M\nmax_connections = 151\nperformance_schema = ON\n");
});

test('MySQL that refuses a setting keeps its old file', function () {
    $ran = engineRun(DatabaseType::Mysql, ['version' => '8.4.5', 'refuses' => 'anything']);

    expect($ran['exit'])->toBe(1)
        ->and($ran['output'])->toContain('ERROR 1238')
        ->and($ran['files']['conf'])->toBe("old = 1\n")
        ->and($ran['files'])->not->toHaveKeys(['restarts', 'conf.coresmith']);
});

test('MariaDB restarts to take them, and keeps track of queries without the rest of what it could watch', function (string $os, string $unit) {
    $ran = engineRun(DatabaseType::Mysql, ['version' => '11.8.3-MariaDB'], $os);

    expect($ran['exit'])->toBe(0)
        ->and($ran['files']['restarts'])->toBe("restart {$unit}\n")
        ->and($ran['files']['running'])->toContain("innodb_buffer_pool_size = 384M\nmax_connections = 151\nperformance_schema = ON\nloose-performance_schema_accounts_size = 0\n")->not->toContain('digest')->not->toContain('setup_actors')
        ->and($ran['files'])->not->toHaveKeys(['live', 'conf.coresmith']);
})->with([['debian', 'mysql'], ['amzn', 'mariadb']]);

test('before a server gets smaller the settings are written and nothing restarts', function (DatabaseType $type, string $wrote) {
    $ran = engineRun($type, ['version' => '8.4.5'], now: false);

    expect($ran['exit'])->toBe(0)
        ->and($ran['files']['conf'])->toContain($wrote)
        ->and($ran['files']['running'])->toBe("old = 1\n")
        ->and($ran['files'])->not->toHaveKeys(['restarts', 'live', 'conf.coresmith']);
})->with([
    'PostgreSQL' => [DatabaseType::Postgresql, "shared_buffers = '512MB'"],
    'MySQL' => [DatabaseType::Mysql, 'innodb_buffer_pool_size = 384M'],
]);

test('a change waits for a running backup instead of ending it', function () {
    $ran = engineRun(DatabaseType::Postgresql, tools: ['flock' => 'exit 1']);

    expect($ran['exit'])->toBe(76)
        ->and($ran['output'])->toBe('coresmith-engine: busy')
        ->and($ran['files'])->not->toHaveKey('restarts')
        ->and($ran['files']['conf'])->toBe("old = 1\n");

    expect(fn() => app(EngineTuner::class)->apply(engineConnection((new FakeSSHTransport)->respondTo('coresmith-engine', 'coresmith-engine: busy', 76)), DatabaseType::Mysql, new EngineSettings(512, 151), 4096))
        ->toThrow(EngineBusy::class);
});

test('what went wrong is said plainly', function (DatabaseType $type, string $os, string $output, string $message) {
    expect(fn() => app(EngineTuner::class)->apply(engineConnection((new FakeSSHTransport)->respondTo('coresmith-engine', $output, 3)->respondTo('shared_preload_libraries', "loads 1 \n"), $os), $type, new EngineSettings(2048, 100), 4096))
        ->toThrow(EngineSettingsRefused::class, $message);
})->with([
    'PostgreSQL' => [DatabaseType::Postgresql, 'ubuntu', "coresmith-engine: FATAL:  could not map anonymous shared memory: Cannot allocate memory\n", "PostgreSQL didn't start with 2048 MB and 100 connections, so Coresmith put the old settings back. It said: could not map anonymous shared memory: Cannot allocate memory"],
    'without a reason' => [DatabaseType::Mysql, 'debian', "coresmith-engine: refused\n", "MariaDB didn't start with 2048 MB and 100 connections, so Coresmith put the old settings back."],
    'down' => [DatabaseType::Postgresql, 'ubuntu', "coresmith-engine: refused\ncoresmith-engine: down\n", "PostgreSQL didn't start again on forge-01, with the new settings or the old ones, so its databases are down. Check its log on forge-01."],
    'never began' => [DatabaseType::Mysql, 'ubuntu', "ERROR 2002 (HY000): Can't connect to local MySQL server\n", "Coresmith couldn't change MySQL on forge-01, so nothing changed. ERROR 2002"],
]);
