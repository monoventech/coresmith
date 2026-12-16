<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

use App\Exceptions\HistoryRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineTuner;
use App\Services\Database\PostgresDriver;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;
use Illuminate\Support\Str;

final readonly class HistoryServer
{
    public const PIECES_AT_ONCE = 200;

    public const LOOK_SECONDS = 30;

    public const SHIP_SECONDS = 300;

    public const REBUILD_SECONDS = HistoryScripts::REBUILD_SECONDS + 60;

    public const TIMED_OUT = [124, 137];

    private const STATE = "SELECT 'history ' || current_setting('archive_mode') || ' ' || current_setting('wal_level') || ' ' || (SELECT setting FROM pg_settings WHERE name = 'wal_segment_size') || ' ' || (SELECT count(*) FROM pg_tablespace WHERE spcname NOT IN ('pg_default', 'pg_global')) || ' ' || current_setting('archive_command')";

    public function __construct(private EngineTuner $tuner, private PostgresDriver $postgres) {}

    public function turnOn(SSHConnection $connection): int
    {
        $server = (string) $connection->server()->name;
        $output = $connection->execute($this->postgres->reader() . ' -Atc ' . escapeshellarg(self::STATE), sudo: true)->throw()->output;

        if (preg_match('/^history (\w+) (\w+) (\d+) (\d+) ?(.*)$/m', $output, $state) !== 1) {
            throw new HistoryRefused("Coresmith couldn't read PostgreSQL's settings on {$server}, so nothing changed. Try again.");
        }

        [, $mode, $level, $segment, $tablespaces, $command] = $state;

        match (true) {
            $level === 'minimal' => throw new HistoryRefused("PostgreSQL on {$server} has wal_level set to minimal, which records too little to go back in time. Set it to replica, then try again."),
            $tablespaces !== '0' => throw new HistoryRefused("PostgreSQL on {$server} keeps some of its data in other folders, and Coresmith can't copy those yet."),
            $mode !== 'off' && !in_array($command, ['', '(disabled)', '/bin/true'], true) && !str_starts_with($command, HistoryScripts::TOOL) => throw new HistoryRefused("PostgreSQL on {$server} already archives its write-ahead log with a command of its own, so Coresmith leaves it alone."),
            default => null,
        };

        $connection->execute('install -d -m 700 ' . escapeshellarg(HistoryScripts::WORK) . ' && install -d -o postgres -g postgres -m 700 ~postgres/coresmith-log && rm -f ~postgres/coresmith-log/gap && install -m 755 /dev/null ' . escapeshellarg(HistoryScripts::TOOL), sudo: true)->throw();
        $connection->uploadContent(HistoryScripts::KEEP, HistoryScripts::TOOL);

        $this->tuner->set($connection, $this->postgres->tune([
            'archive_mode' => 'on',
            'archive_timeout' => '60',
            'archive_command' => HistoryScripts::TOOL . ' "%p" "%f" ' . HistoryScripts::MOST_WAITING_KB,
        ], []), "SELECT current_setting('archive_mode') = 'on'", restart: $mode === 'off');

        return (int) $segment;
    }

    public function turnOff(SSHConnection $connection): void
    {
        $connection->execute($this->postgres->client() . ' ' . implode(' ', array_map(escapeshellarg(...), [
            ...$this->postgres->tune(['archive_command' => '/bin/true', 'archive_mode' => 'off'], []),
            '-c', 'ALTER SYSTEM RESET archive_timeout;',
            '-c', 'SELECT pg_reload_conf();',
        ])), sudo: true)->throw();
        $this->sweep($connection);
        $this->run($connection, HistoryScripts::OFF, [HistoryScripts::WORK, HistoryScripts::UNIT, HistoryScripts::TOOL], self::LOOK_SECONDS)->throw();
    }

    public function turnOffLeftover(SSHConnection $connection): void
    {
        if (str_contains($connection->execute('[ ! -x ' . HistoryScripts::TOOL . ' ] || echo still-kept')->output, 'still-kept')) {
            $this->turnOff($connection);
        }
    }

    public function look(SSHConnection $connection): HistoryReading
    {
        return HistoryReading::from($this->run($connection, HistoryScripts::LOOK, [HistoryScripts::WORK, (string) self::PIECES_AT_ONCE, HistoryScripts::UNIT], self::LOOK_SECONDS)->throw()->output);
    }

    /**
     * @param  array<string, string>  $addresses
     * @return list<string>
     */
    public function ship(SSHConnection $connection, array $addresses): array
    {
        $home = trim($connection->execute('echo ~postgres', sudo: true)->throw()->output);
        $config = implode("next\n", array_map(fn(string $name, string $url): string => implode("\n", [
            "url = \"{$url}\"",
            "upload-file = \"{$home}/coresmith-log/{$name}.gz\"",
            'output = "/dev/null"',
            "write-out = \"put {$name} %{http_code}\\n\"",
            'silent',
            'show-error',
            'retry = 2',
            'connect-timeout = 20',
            'speed-limit = 1',
            'speed-time = 60',
        ]) . "\n", array_keys($addresses), $addresses));
        $file = trim($connection->execute('mktemp', sudo: true)->throw()->output);
        $connection->uploadContent($config, $file);
        $output = $this->run($connection, HistoryScripts::SHIP, [$file], self::SHIP_SECONDS)->output;

        preg_match_all('/^@@sent (\S+)$/m', $output, $sent);

        if ($sent[1] === [] && $addresses !== []) {
            $code = preg_match('/^@@refused (\d+)$/m', $output, $refused) === 1 ? (int) $refused[1] : 0;
            $said = preg_match('/^@@said (?:curl: )?(.+)$/m', $output, $line) === 1 ? ' It said: ' . Str::limit($line[1], 200) : '';

            throw new HistoryRefused(match (true) {
                $code >= 400 && $code < 500 => "The bucket refused PostgreSQL's changes with {$code}. Check its keys and permissions in Settings, Team.",
                $code >= 500 => "The bucket answered {$code}, so PostgreSQL's changes wait on {$connection->server()->name}. Coresmith tries again every minute.",
                default => "{$connection->server()->name} couldn't reach the bucket, so PostgreSQL's changes wait there.{$said}",
            });
        }

        return $sent[1];
    }

    public function hold(SSHConnection $connection): void
    {
        $connection->execute('echo upgrade > ~postgres/coresmith-log/gap', sudo: true);
    }

    public function empty(SSHConnection $connection): void
    {
        $connection->execute("find ~postgres/coresmith-log -name '*.gz' -delete", sudo: true)->throw();
    }

    public function startOver(SSHConnection $connection): void
    {
        $connection->execute('systemctl stop ' . HistoryScripts::UNIT . ' 2>/dev/null; rm -f ~postgres/coresmith-log/gap', sudo: true)->throw();
    }

    public function sweep(SSHConnection $connection): void
    {
        $this->run($connection, HistoryScripts::SWEEP, [HistoryScripts::WORK], self::LOOK_SECONDS);
    }

    /**
     * @param  list<string>  $addresses
     */
    public function copy(SSHConnection $connection, string $label, array $addresses, int $pieceBytes, bool $fast): void
    {
        $work = HistoryScripts::WORK;
        $this->sweep($connection);
        $connection->execute("install -d -m 700 {$work} && rm -f {$work}/said && install -m 600 /dev/null {$work}/addresses && install -m 600 /dev/null {$work}/copy", sudo: true)->throw();
        $connection->uploadContent(implode("\n", $addresses) . "\n", "{$work}/addresses");
        $connection->uploadContent(HistoryScripts::COPY, "{$work}/copy");

        $connection->execute(implode(' ', array_map(escapeshellarg(...), [
            'systemd-run', '--quiet', '--collect', '--unit=' . HistoryScripts::UNIT,
            '--property=Nice=10', '--property=IOSchedulingClass=idle', '--property=RuntimeMaxSec=43200',
            'bash', "{$work}/copy", $work, $label, $fast ? 'fast' : 'spread', (string) $pieceBytes,
        ])), sudo: true)->throw();
    }

    /**
     * @param  list<array{size: int, url: string}>  $copy
     * @param  array<string, string>  $log
     */
    public function rebuild(SSHConnection $connection, string $token, array $copy, array $log, int $moment, int $major, string $database, string $destination): void
    {
        $plans = HistoryScripts::WORK . "/back-{$token}";
        $connection->execute("rm -rf {$plans} && install -d -m 700 " . HistoryScripts::WORK . " {$plans} && for file in copy log fetch; do install -m 600 /dev/null {$plans}/\$file; done", sudo: true)->throw();
        $connection->uploadContent(implode('', array_map(fn(array $piece): string => "{$piece['size']} {$piece['url']}\n", $copy)), "{$plans}/copy");
        $connection->uploadContent(implode('', array_map(fn(string $name, string $url): string => "{$name} {$url}\n", array_keys($log), $log)), "{$plans}/log");
        $connection->uploadContent(HistoryScripts::FETCH, "{$plans}/fetch");

        $result = $this->run($connection, HistoryScripts::REBUILD, [$plans, gmdate('Y-m-d H:i:s', $moment) . '+00', SafeName::assertDatabaseIdentifier($database), $destination, (string) DatabaseManager::DISK_LIMIT_PERCENT, (string) $major, (string) HistoryScripts::PORT], self::REBUILD_SECONDS, [
            'nice', '-n', '10', 'ionice', '-c', '2', '-n', '7', 'timeout', '-k', '30', (string) HistoryScripts::REBUILD_SECONDS,
        ]);

        if ($result->successful()) {
            return;
        }

        $server = (string) $connection->server()->name;
        $said = preg_match_all('/^@@said (.+)$/m', $result->output, $lines) > 0 ? ' It said: ' . Str::limit((string) end($lines[1]), 200) : '';

        throw new HistoryRefused(match (preg_match('/^@@stopped (\w+)$/m', $result->output, $why) === 1 ? $why[1] : null) {
            'gone' => "PostgreSQL {$major} is no longer on {$server}, and this moment was kept by that version.",
            'copy' => "{$server} couldn't bring the full copy from the bucket. Try again.",
            'log' => "PostgreSQL couldn't replay its changes up to that moment.{$said}",
            'missing' => "{$database} didn't exist yet at that moment. Pick a later one.",
            'full' => "There isn't room for it on {$server}. Free some space, then try again.",
            'dump' => "Coresmith rebuilt that moment but couldn't read {$database} from it. Try again.",
            default => in_array($result->exitCode, self::TIMED_OUT, true) ? "Rebuilding that moment took longer than 39 minutes, so Coresmith stopped it. {$server} may be busy: try again when it's quieter." : SSHCommandFailedException::reason(new SSHCommandFailedException($result->output, $result->exitCode)),
        });
    }

    /**
     * @param  list<string>  $arguments
     * @param  list<string>  $under
     */
    private function run(SSHConnection $connection, string $script, array $arguments, int $seconds, array $under = []): SSHResult
    {
        return $connection->execute(implode(' ', array_map(escapeshellarg(...), [...$under, 'bash', '-c', $script, 'history', ...$arguments])), sudo: true, timeout: $seconds);
    }
}
