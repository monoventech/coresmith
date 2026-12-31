<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

use App\Enums\DatabaseType;
use App\Exceptions\HistoryRefused;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\Server;
use App\Services\Database\DatabaseManager;
use App\Services\Database\EngineTuner;
use App\Services\Database\PostgresDriver;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;

final readonly class PostgresHistory extends HistoryEngine
{
    private const ARCHIVE = ['archive_mode' => 'on', 'archive_timeout' => '60', 'archive_command' => PostgresHistoryScripts::TOOL . ' "%p" "%f" ' . PostgresHistoryScripts::MOST_WAITING_KB];

    private const STATE = "SELECT 'history ' || current_setting('archive_mode') || ' ' || current_setting('wal_level') || ' ' || (SELECT setting FROM pg_settings WHERE name = 'wal_segment_size') || ' ' || (SELECT count(*) FROM pg_tablespace WHERE spcname NOT IN ('pg_default', 'pg_global')) || ' ' || current_setting('archive_command')";

    public function __construct(private EngineTuner $tuner, private PostgresDriver $postgres) {}

    public function type(): DatabaseType
    {
        return DatabaseType::Postgresql;
    }

    public function restartsOn(Server $server): bool
    {
        return true;
    }

    public function lag(): int
    {
        return 65;
    }

    public function replays(): int
    {
        return PHP_INT_MAX;
    }

    public function version(int $major): string
    {
        return (string) $major;
    }

    public function turnOn(SSHConnection $connection, ?string $from = null): int
    {
        $server = (string) $connection->server()->name;
        $output = $connection->execute($this->postgres->reader() . ' -Atc ' . escapeshellarg(self::STATE), sudo: true)->throw()->output;

        if (preg_match('/^history (\w+) (\w+) (\d+) (\d+) ?(.*)$/m', $output, $state) !== 1) {
            throw new HistoryRefused("Coresmith couldn't read PostgreSQL's settings on {$server}, so nothing changed. Try again.");
        }

        [, $mode, $level, $segment, $tablespaces, $command] = $state;

        match (true) {
            $level === 'minimal' => throw new HistoryRefused("PostgreSQL on {$server} has wal_level set to minimal, which records too little to go back in time. Set it to replica, then try again."),
            $tablespaces !== '0' => throw new HistoryRefused($this->elsewhere($connection->server())),
            $mode !== 'off' && !in_array($command, ['', '(disabled)', '/bin/true'], true) && !str_starts_with($command, PostgresHistoryScripts::TOOL) => throw new HistoryRefused("PostgreSQL on {$server} already archives its write-ahead log with a command of its own, so Coresmith leaves it alone."),
            default => null,
        };

        $this->prepare($connection);
        $this->tuner->set($connection, $this->postgres->tune(self::ARCHIVE, []), "SELECT current_setting('archive_mode') = 'on'", restart: $mode === 'off');

        return (int) $segment;
    }

    public function prepare(SSHConnection $connection): void
    {
        $connection->execute('install -d -m 700 ' . escapeshellarg(PostgresHistoryScripts::WORK) . ' && install -d -o postgres -g postgres -m 700 ~postgres/coresmith-log && rm -f ~postgres/coresmith-log/gap && install -m 755 /dev/null ' . escapeshellarg(PostgresHistoryScripts::TOOL), sudo: true)->throw();
        $connection->uploadContent(PostgresHistoryScripts::KEEP, PostgresHistoryScripts::TOOL);
    }

    public static function archiveLines(): string
    {
        return implode('', array_map(fn(string $name, string $value): string => "{$name} = '{$value}'\n", array_keys(self::ARCHIVE), self::ARCHIVE));
    }

    public function turnOff(SSHConnection $connection): void
    {
        $connection->execute($this->postgres->client() . ' ' . implode(' ', array_map(escapeshellarg(...), [
            ...$this->postgres->tune(['archive_command' => '/bin/true', 'archive_mode' => 'off'], []),
            '-c', 'ALTER SYSTEM RESET archive_timeout;',
            '-c', 'SELECT pg_reload_conf();',
        ])), sudo: true)->throw();
        $this->sweep($connection);
        $this->run($connection, PostgresHistoryScripts::OFF, [PostgresHistoryScripts::WORK, PostgresHistoryScripts::UNIT, PostgresHistoryScripts::TOOL], self::LOOK_SECONDS)->throw();
    }

    public function turnOffLeftover(SSHConnection $connection): void
    {
        if (str_contains($connection->execute('[ ! -x ' . PostgresHistoryScripts::TOOL . ' ] || echo still-kept')->output, 'still-kept')) {
            $this->turnOff($connection);
        }
    }

    public function look(SSHConnection $connection): HistoryReading
    {
        return HistoryReading::from($this->run($connection, PostgresHistoryScripts::LOOK, [PostgresHistoryScripts::WORK, (string) self::PIECES_AT_ONCE, PostgresHistoryScripts::UNIT], self::LOOK_SECONDS, record: false)->throw()->output);
    }

    public function ship(SSHConnection $connection, array $addresses): array
    {
        $home = trim($connection->execute('echo ~postgres', sudo: true, record: false)->throw()->output);
        $file = trim($connection->execute('mktemp', sudo: true, record: false)->throw()->output);
        $connection->uploadContent($this->uploads("{$home}/coresmith-log", $addresses), $file, record: false);

        return $this->sent($connection, $addresses, $this->run($connection, PostgresHistoryScripts::SHIP, [$file], self::SHIP_SECONDS, record: false)->output);
    }

    public function hold(SSHConnection $connection): void
    {
        $connection->execute('echo upgrade > ~postgres/coresmith-log/gap', sudo: true);
    }

    public function turnOnElsewhere(SSHConnection $connection): int
    {
        $this->empty($connection);

        return $this->turnOn($connection);
    }

    public function empty(SSHConnection $connection): void
    {
        $connection->execute("[ ! -d ~postgres/coresmith-log ] || find ~postgres/coresmith-log -name '*.gz' -delete", sudo: true)->throw();
    }

    public function startOver(SSHConnection $connection): void
    {
        $connection->execute('systemctl stop ' . PostgresHistoryScripts::UNIT . ' 2>/dev/null; rm -f ~postgres/coresmith-log/gap', sudo: true)->throw();
    }

    public function sweep(SSHConnection $connection): void
    {
        $this->run($connection, PostgresHistoryScripts::SWEEP, [PostgresHistoryScripts::WORK], self::LOOK_SECONDS);
    }

    public function copy(SSHConnection $connection, string $id, array $addresses, int $pieceBytes, bool $fast): void
    {
        $this->launch($connection, PostgresHistoryScripts::WORK, PostgresHistoryScripts::UNIT, PostgresHistoryScripts::COPY, $addresses, ["coresmith {$id}", $fast ? 'fast' : 'spread', (string) $pieceBytes]);
    }

    public function rebuild(SSHConnection $connection, string $token, array $copy, array $log, int $moment, int $major, string $database, string $destination): void
    {
        $plans = $this->plan($connection, PostgresHistoryScripts::WORK, $token, [
            'copy' => implode('', array_map(fn(array $piece): string => "{$piece['size']} {$piece['url']}\n", $copy)),
            'log' => implode('', array_map(fn(array $piece): string => "{$piece['name']} {$piece['url']}\n", $log)),
            'fetch' => PostgresHistoryScripts::FETCH,
        ]);

        $this->rebuildWith($connection, PostgresHistoryScripts::REBUILD, [$plans, gmdate('Y-m-d H:i:s', $moment) . '+00', SafeName::assertDatabaseIdentifier($database), $destination, (string) DatabaseManager::DISK_LIMIT_PERCENT, (string) $major, (string) PostgresHistoryScripts::PORT], $database, $major);
    }

    public function piece(): string
    {
        return '[0-9A-F]{24}';
    }

    public function turn(): string
    {
        return '[0-9A-F]{8}\.history';
    }

    public function continues(DatabaseHistory $history, array $link): bool
    {
        return hexdec(substr($link['first'], 0, 8)) > hexdec(substr($link['last'], 0, 8)) && $this->number($history, $link['first']) <= $this->number($history, $link['last']) + 1;
    }

    public function cut(DatabaseHistory $history, string $piece, array $link): LogCut
    {
        return $this->number($history, $piece) < $this->number($history, $link['first']) ? LogCut::Keep : LogCut::Drop;
    }

    public function step(DatabaseHistoryCopy $copy, ?string $last, string $name): LogStep
    {
        $number = fn(string $segment): int => $this->number($copy->history, $segment);

        return match ($number($name) - ($last === null ? $number((string) $copy->starts_at) - 1 : $number($last))) {
            0 => LogStep::Again,
            1 => LogStep::Next,
            default => LogStep::Hole,
        };
    }

    private function number(DatabaseHistory $history, string $segment): int
    {
        return (int) hexdec(substr($segment, 8, 8)) * intdiv(0x100000000, max(1, (int) $history->segment_bytes)) + (int) hexdec(substr($segment, 16, 8));
    }
}
