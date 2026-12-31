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
use App\Services\Database\MysqlDriver;
use App\Services\Database\MysqlVersions;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Str;

final readonly class MysqlHistory extends HistoryEngine
{
    public const INSTALL_SECONDS = 600;

    public const REPLAYS_BYTES = 2 * 1024 ** 3;

    public const SETTINGS = "[mysqld]\nlog_bin = " . MysqlDriver::LOG . "\nbinlog_format = ROW\nsync_binlog = 1\nmax_binlog_size = 100M\nexpire_logs_days = 2\nloose_slave_connections_needed_for_purge = 0\nlog_bin_trust_function_creators = 1\n";

    public function __construct(private EngineTuner $tuner, private MysqlDriver $mysql) {}

    public static function strangeTable(string $engine, string $said): ?string
    {
        if (preg_match('/^table (\S+) (\w+)$/', $said, $table) !== 1) {
            return null;
        }

        return Str::limit($table[1], 120) . " uses {$table[2]}, and {$engine} can't copy that kind of table while it runs. Change it to InnoDB (ALTER TABLE {$table[1]} ENGINE=InnoDB).";
    }

    public function type(): DatabaseType
    {
        return DatabaseType::Mysql;
    }

    public function restartsOn(Server $server): bool
    {
        return MysqlDriver::isMariaDb($server->os_name);
    }

    public function lag(): int
    {
        return 0;
    }

    public function replays(): int
    {
        return self::REPLAYS_BYTES;
    }

    public function version(int $major): string
    {
        return intdiv($major, 100) . '.' . $major % 100;
    }

    public function turnOn(SSHConnection $connection, ?string $from = null): null
    {
        $server = (string) $connection->server()->name;
        $os = $connection->server()->os_name;
        $engine = $this->nameOn($connection->server());
        $output = $this->run($connection, MysqlHistoryScripts::STATE, [], self::LOOK_SECONDS)->output;
        $has = fn(string $what): bool => preg_match("/^@@{$what}$/m", $output) === 1;

        if (preg_match('/^@@log (ON|OFF) (\w+)$/m', $output, $log) !== 1) {
            throw new HistoryRefused("Coresmith couldn't read {$engine}'s settings on {$server}, so nothing changed. Try again.");
        }

        $starts = $log[1] === 'OFF' && MysqlDriver::isMariaDb($os);
        $odd = preg_match('/^@@(table .+)$/m', $output, $table) === 1 ? self::strangeTable($engine, $table[1]) : null;

        match (true) {
            $log[1] === 'OFF' && !$starts => throw new HistoryRefused("{$engine} on {$server} has its binary log turned off (skip-log-bin or disable-log-bin in its settings). Take that out and restart {$engine}, then try again."),
            !$starts && $log[2] !== 'ROW' => throw new HistoryRefused("{$engine} on {$server} has binlog_format set to {$log[2]}, which records too little to go back in time. Set it to ROW, then try again."),
            $has('hidden') => throw new HistoryRefused("{$engine} on {$server} encrypts its binary log, so Coresmith can't keep it."),
            $has('partial') => throw new HistoryRefused("{$engine} on {$server} leaves some databases out of its binary log (binlog-do-db or binlog-ignore-db), so going back would miss changes. Take that out, then try again."),
            $has('bare') => throw new HistoryRefused("{$engine} on {$server} came without mysql_clone, the plugin that copies it while it runs. Install {$engine} from its usual packages, then try again."),
            $has('elsewhere') => throw new HistoryRefused($this->elsewhere($connection->server())),
            $odd !== null => throw new HistoryRefused("{$odd} Then try again."),
            default => null,
        };

        if ($has('install')) {
            $this->install($connection);
        }

        if ($starts || $has('ours')) {
            $this->tuner->record($connection, $this->mysql->historyFile($os), self::SETTINGS, 'SELECT @@log_bin', restart: $starts);
        }

        $this->startOver($connection, $from);

        return null;
    }

    public function turnOnElsewhere(SSHConnection $connection): null
    {
        return $this->turnOn($connection);
    }

    public function turnOff(SSHConnection $connection): void
    {
        $this->sweep($connection);
        $this->run($connection, MysqlHistoryScripts::OFF, [], self::LOOK_SECONDS)->throw();
    }

    public function turnOffLeftover(SSHConnection $connection): void
    {
        if (str_contains($connection->execute('[ ! -d ' . MysqlHistoryScripts::WORK . ' ] || echo still-logged', sudo: true)->output, 'still-logged')) {
            $this->turnOff($connection);
        }
    }

    public function look(SSHConnection $connection): HistoryReading
    {
        return HistoryReading::from($this->run($connection, MysqlHistoryScripts::LOOK, [(string) self::PIECES_AT_ONCE, (string) MysqlHistoryScripts::CUT_BYTES], self::LOOK_SECONDS, record: false)->throw()->output);
    }

    public function ship(SSHConnection $connection, array $addresses): array
    {
        $file = trim($connection->execute('mktemp', sudo: true, record: false)->throw()->output);
        $connection->uploadContent($this->uploads(MysqlHistoryScripts::WORK . '/send', $addresses, ['fail']), $file, record: false);

        return $this->sent($connection, $addresses, $this->run($connection, MysqlHistoryScripts::SHIP, [$file], self::SHIP_SECONDS, record: false)->output);
    }

    public function startOver(SSHConnection $connection, ?string $from = null): void
    {
        $this->run($connection, MysqlHistoryScripts::START, [(string) $from], self::LOOK_SECONDS)->throw();
    }

    public function sweep(SSHConnection $connection): void
    {
        $this->run($connection, MysqlHistoryScripts::SWEEP, [], self::LOOK_SECONDS);
    }

    public function copy(SSHConnection $connection, string $id, array $addresses, int $pieceBytes, bool $fast): void
    {
        $this->launch($connection, MysqlHistoryScripts::WORK, MysqlHistoryScripts::UNIT, MysqlHistoryScripts::COPY, $addresses, [$id, (string) $pieceBytes]);
    }

    public function rebuild(SSHConnection $connection, string $token, array $copy, array $log, int $moment, int $major, string $database, string $destination): void
    {
        MysqlDriver::isMariaDb($connection->server()->os_name) && $this->install($connection);
        $plans = $this->plan($connection, MysqlHistoryScripts::WORK, $token, [
            'copy' => implode('', array_map(fn(array $piece): string => "{$piece['size']} {$piece['url']}\n", $copy)),
            'log' => implode('', array_map(fn(array $piece): string => "{$piece['name']} {$piece['at']} {$piece['url']} " . ($piece['trim'] ?? '-') . ' ' . ($piece['line'] ?? 0) . "\n", $log)),
        ]);

        $this->rebuildWith($connection, MysqlHistoryScripts::REBUILD, [$plans, (string) $moment, SafeName::assertDatabaseIdentifier($database), $destination, (string) DatabaseManager::DISK_LIMIT_PERCENT, implode(' ', MysqlVersions::readers($major))], $database, $major);
    }

    public function piece(): string
    {
        return '\d{10}\.\d{10}\.\d{12}-\d{12}';
    }

    public function step(DatabaseHistoryCopy $copy, ?string $last, string $name): LogStep
    {
        [$file, $piece, $from] = $this->parts($name);

        if ($last === null) {
            return $file === (int) $copy->starts_at && $from === 0 ? LogStep::Next : LogStep::Hole;
        }

        [$lastFile, $lastPiece, $lastFrom, $lastTo] = $this->parts($last);

        return match (true) {
            $piece === $lastPiece && $file === $lastFile && $from === $lastFrom => LogStep::Again,
            $piece === $lastPiece + 1 && ($file === $lastFile ? $from === $lastTo : $file > $lastFile && $from === 0) => LogStep::Next,
            default => LogStep::Hole,
        };
    }

    public function continues(DatabaseHistory $history, array $link): bool
    {
        $start = preg_match('/\.(\d+)$/', (string) ($link['start'] ?? ''), $number) === 1 ? (int) $number[1] : null;

        if ($start === null || !$this->passed($link)) {
            return false;
        }

        [$first, , $from] = $this->parts($link['first']);

        return $first === $start && $from === 0;
    }

    public function passed(array $link): bool
    {
        $cut = self::spot($link['cut'] ?? null);

        if ($cut === null || !is_string($link['last'] ?? null)) {
            return false;
        }

        [$file, , , $to] = $this->parts($link['last']);

        return $file > $cut[0] || ($file === $cut[0] && $to >= $cut[1]);
    }

    public function cut(DatabaseHistory $history, string $piece, array $link): LogCut
    {
        [$cutFile, $cutAt] = self::spot($link['cut'] ?? null) ?? [PHP_INT_MAX, PHP_INT_MAX];
        [$file, , $from, $to] = $this->parts($piece);

        return match (true) {
            $file < $cutFile || ($file === $cutFile && $to <= $cutAt) => LogCut::Keep,
            $file === $cutFile && $from < $cutAt => LogCut::Trim,
            default => LogCut::Drop,
        };
    }

    public function trim(array $link): ?int
    {
        return self::spot($link['cut'] ?? null)[1] ?? null;
    }

    public function joins(DatabaseHistoryCopy $copy, ?string $last, string $name, array $link): LogStep
    {
        return $last !== null && $this->passed([...$link, 'last' => $last]) && $name === $link['first'] ? LogStep::Next : LogStep::Hole;
    }

    /**
     * @return array{int, int}|null
     */
    private static function spot(?string $position): ?array
    {
        return preg_match('/\.(\d+):(\d+)$/', (string) $position, $spot) === 1 ? [(int) $spot[1], (int) $spot[2]] : null;
    }

    private function install(SSHConnection $connection): void
    {
        $installed = $this->run($connection, MysqlHistoryScripts::INSTALL, [], self::INSTALL_SECONDS);

        if ($installed->failed()) {
            $said = preg_match('/^@@said (.+)$/m', $installed->output, $line) === 1 ? ' It said: ' . Str::limit($line[1], 200) : '';

            throw new HistoryRefused("{$connection->server()->name} couldn't install mariadb-backup, which copies MariaDB while it runs.{$said}");
        }
    }

    /**
     * @return array{int, int, int, int}
     */
    private function parts(string $name): array
    {
        return array_map(intval(...), preg_split('/[.-]/', $name));
    }
}
