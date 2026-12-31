<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

use App\Enums\DatabaseType;
use App\Exceptions\HistoryRefused;
use App\Exceptions\SSHCommandFailedException;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Models\Server;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;
use Illuminate\Support\Str;

abstract readonly class HistoryEngine
{
    public const PIECES_AT_ONCE = 200;

    public const LOOK_SECONDS = 30;

    public const SHIP_SECONDS = 300;

    public const REBUILD_SECONDS = HistoryScripts::REBUILD_SECONDS + 60;

    public const TIMED_OUT = [124, 137];

    abstract public function type(): DatabaseType;

    abstract public function restartsOn(Server $server): bool;

    abstract public function lag(): int;

    abstract public function replays(): int;

    abstract public function version(int $major): string;

    abstract public function turnOn(SSHConnection $connection, ?string $from = null): ?int;

    abstract public function turnOff(SSHConnection $connection): void;

    abstract public function turnOnElsewhere(SSHConnection $connection): ?int;

    abstract public function turnOffLeftover(SSHConnection $connection): void;

    /**
     * @param  array{last: string, first: string, start?: ?string, cut?: ?string}  $link
     */
    public function continues(DatabaseHistory $history, array $link): bool
    {
        return false;
    }

    /**
     * @param  array{first: string, cut?: ?string}  $link
     */
    public function cut(DatabaseHistory $history, string $piece, array $link): LogCut
    {
        return LogCut::Keep;
    }

    /**
     * @param  array{last?: ?string, cut?: ?string}  $link
     */
    public function passed(array $link): bool
    {
        return false;
    }

    /**
     * @param  array{cut?: ?string}  $link
     */
    public function trim(array $link): ?int
    {
        return null;
    }

    /**
     * @param  array{first: string}  $link
     */
    public function joins(DatabaseHistoryCopy $copy, ?string $last, string $name, array $link): LogStep
    {
        return $this->step($copy, $last, $name);
    }

    public function turn(): ?string
    {
        return null;
    }

    abstract public function look(SSHConnection $connection): HistoryReading;

    /**
     * @param  array<string, string>  $addresses
     * @return list<string>
     */
    abstract public function ship(SSHConnection $connection, array $addresses): array;

    abstract public function startOver(SSHConnection $connection): void;

    abstract public function sweep(SSHConnection $connection): void;

    /**
     * @param  list<string>  $addresses
     */
    abstract public function copy(SSHConnection $connection, string $id, array $addresses, int $pieceBytes, bool $fast): void;

    /**
     * @param  list<array{size: int, url: string}>  $copy
     * @param  list<array{name: string, at: int, url: string}>  $log
     */
    abstract public function rebuild(SSHConnection $connection, string $token, array $copy, array $log, int $moment, int $major, string $database, string $destination): void;

    abstract public function piece(): string;

    abstract public function step(DatabaseHistoryCopy $copy, ?string $last, string $name): LogStep;

    public function nameOn(?Server $server): string
    {
        return DatabaseEngine::nameOn($server, $this->type());
    }

    public function elsewhere(Server $server): string
    {
        return "{$this->nameOn($server)} on {$server->name} keeps some of its data in other folders, and Coresmith can't copy those yet.";
    }

    /**
     * @param  array<string, string>  $addresses
     * @param  list<string>  $more
     */
    protected function uploads(string $folder, array $addresses, array $more = []): string
    {
        return implode("next\n", array_map(fn(string $name, string $url): string => implode("\n", [
            "url = \"{$url}\"",
            "upload-file = \"{$folder}/{$name}.gz\"",
            'output = "/dev/null"',
            "write-out = \"put {$name} %{http_code}\\n\"",
            'silent',
            'show-error',
            'retry = 2',
            'connect-timeout = 20',
            'speed-limit = 1',
            'speed-time = 60',
            ...$more,
        ]) . "\n", array_keys($addresses), $addresses));
    }

    /**
     * @param  array<string, string>  $addresses
     * @return list<string>
     */
    protected function sent(SSHConnection $connection, array $addresses, string $output): array
    {
        preg_match_all('/^@@sent (\S+)$/m', $output, $sent);

        if ($sent[1] === [] && $addresses !== [] && preg_match('/^@@busy$/m', $output) !== 1) {
            $server = (string) $connection->server()->name;
            $engine = $this->nameOn($connection->server());
            $code = preg_match('/^@@refused (\d+)$/m', $output, $refused) === 1 ? (int) $refused[1] : 0;
            $said = preg_match('/^@@said (?:curl: )?(.+)$/m', $output, $line) === 1 ? ' It said: ' . Str::limit($line[1], 200) : '';

            throw new HistoryRefused(match (true) {
                $code >= 400 && $code < 500 => "The bucket refused {$engine}'s changes with {$code}. Check its keys and permissions in Settings, Team.",
                $code >= 500 => "The bucket answered {$code}, so {$engine}'s changes wait on {$server}. Coresmith tries again every minute.",
                preg_match('/^@@room$/m', $output) === 1 => "There isn't room on {$server} to pack {$engine}'s changes for the bucket, so they wait there. Free some space.",
                default => "{$server} couldn't reach the bucket, so {$engine}'s changes wait there.{$said}",
            });
        }

        return $sent[1];
    }

    /**
     * @param  list<string>  $addresses
     * @param  list<string>  $arguments
     */
    protected function launch(SSHConnection $connection, string $work, string $unit, string $script, array $addresses, array $arguments): void
    {
        $this->sweep($connection);
        $connection->execute("install -d -m 700 {$work} && rm -f {$work}/said && install -m 600 /dev/null {$work}/addresses && install -m 600 /dev/null {$work}/copy", sudo: true)->throw();
        $connection->uploadContent(implode("\n", $addresses) . "\n", "{$work}/addresses");
        $connection->uploadContent($script, "{$work}/copy");

        $connection->execute(implode(' ', array_map(escapeshellarg(...), [
            'systemd-run', '--quiet', '--collect', "--unit={$unit}", '--setenv=HOME=/root',
            '--property=Nice=10', '--property=IOSchedulingClass=idle', '--property=RuntimeMaxSec=43200', '--property=OOMScoreAdjust=1000', '--property=LimitNOFILE=1048576',
            '/usr/bin/env', 'bash', "{$work}/copy", $work, ...$arguments,
        ])), sudo: true)->throw();
    }

    /**
     * @param  array<string, string>  $files
     */
    protected function plan(SSHConnection $connection, string $work, string $token, array $files): string
    {
        $plans = "{$work}/back-{$token}";
        $connection->execute("rm -rf {$plans} && install -d -m 700 {$work} {$plans} && for file in " . implode(' ', array_keys($files)) . "; do install -m 600 /dev/null {$plans}/\$file; done", sudo: true)->throw();

        foreach ($files as $name => $content) {
            $connection->uploadContent($content, "{$plans}/{$name}");
        }

        return $plans;
    }

    /**
     * @param  list<string>  $arguments
     */
    protected function rebuildWith(SSHConnection $connection, string $script, array $arguments, string $database, int $major): void
    {
        $result = $this->run($connection, $script, $arguments, self::REBUILD_SECONDS, ['nice', '-n', '10', 'ionice', '-c', '2', '-n', '7', 'timeout', '-k', '30', (string) HistoryScripts::REBUILD_SECONDS]);

        if ($result->successful()) {
            return;
        }

        $server = (string) $connection->server()->name;
        $engine = $this->nameOn($connection->server());
        $said = preg_match_all('/^@@said (.+)$/m', $result->output, $lines) > 0 ? ' It said: ' . Str::limit((string) end($lines[1]), 200) : '';

        throw new HistoryRefused(match (preg_match('/^@@stopped (\w+)$/m', $result->output, $why) === 1 ? $why[1] : null) {
            'gone' => "{$engine} {$this->version($major)} isn't on {$server}, and this moment was kept by that version.",
            'copy' => "{$server} couldn't bring the full copy from the bucket. Try again.",
            'fetch' => "{$server} couldn't bring {$engine}'s changes from the bucket. Try again.",
            'start' => "{$engine} didn't start on the full copy from the bucket.{$said}",
            'log' => "{$engine} couldn't replay its changes up to that moment.{$said}",
            'locale' => "{$database} was made with the locale " . end($lines[1]) . ", and Coresmith couldn't install that on {$server}. Install it there, then try again.",
            'missing' => "{$database} didn't exist yet at that moment. Pick a later one.",
            'elsewhere' => $this->elsewhere($connection->server()),
            'full' => "There isn't room for it on {$server}. Free some space, then try again.",
            'dump' => "Coresmith rebuilt that moment but couldn't read {$database} from it. Try again.",
            default => in_array($result->exitCode, self::TIMED_OUT, true) ? "Rebuilding that moment took longer than 39 minutes, so Coresmith stopped it. {$server} may be busy: try again when it's quieter." : SSHCommandFailedException::reason(new SSHCommandFailedException($result->output, $result->exitCode)),
        });
    }

    /**
     * @param  list<string>  $arguments
     * @param  list<string>  $under
     */
    protected function run(SSHConnection $connection, string $script, array $arguments, int $seconds, array $under = [], bool $record = true): SSHResult
    {
        return $connection->execute(implode(' ', array_map(escapeshellarg(...), [...$under, 'bash', '-c', $script, 'history', ...$arguments])), sudo: true, timeout: $seconds, record: $record);
    }
}
