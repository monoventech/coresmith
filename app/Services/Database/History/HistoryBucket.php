<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

use App\Exceptions\HistoryRefused;
use App\Models\BackupDestination;
use App\Models\DatabaseHistory;
use App\Models\DatabaseHistoryCopy;
use App\Services\Database\OffsiteBackups;
use Closure;

final readonly class HistoryBucket
{
    public const COPY_MINUTES = 720;

    public const PAGES = 1000;

    public const SWEEP_SECONDS = 600;

    public const DELETES_AT_ONCE = 500;

    public function __construct(private OffsiteBackups $offsite, private HistoryEngines $engines) {}

    public static function mark(BackupDestination $destination): string
    {
        return hash('sha256', implode('|', [$destination->endpoint, $destination->region, $destination->bucket]));
    }

    public static function folder(BackupDestination $destination, DatabaseHistory $history): string
    {
        $names = array_map(fn(string $name): string => (string) preg_replace('/[^A-Za-z0-9._-]/', '-', $name), [(string) $history->server?->team?->slug, (string) $history->server?->name]);

        return implode('/', array_filter([trim((string) $destination->prefix, '/'), ...$names, "{$history->type->value}-history", (string) $history->getKey()], fn(string $part): bool => $part !== ''));
    }

    public function pieceAddress(BackupDestination $destination, DatabaseHistory $history, string $name, int $at): string
    {
        return $this->offsite->presignedPut($destination, "{$history->folder}/{$history->line}/log/{$name}.{$at}.gz");
    }

    /**
     * @return list<string>
     */
    public function copyAddresses(BackupDestination $destination, DatabaseHistoryCopy $copy, int $pieces): array
    {
        return array_map(fn(int $number): string => $this->offsite->presignedPut($destination, $this->copyKey($copy, $number), self::COPY_MINUTES), range(1, $pieces));
    }

    /**
     * @return list<array{size: int, url: string}>
     */
    public function copyPieces(BackupDestination $destination, DatabaseHistoryCopy $copy): array
    {
        return array_map(fn(int $size, int $index): array => ['size' => $size, 'url' => $this->offsite->presignedGet($destination, $this->copyKey($copy, $index + 1), self::COPY_MINUTES)], (array) $copy->sizes, array_keys((array) $copy->sizes));
    }

    /**
     * @return list<array{name: string, at: int, url: string, line?: int, trim?: ?int}>
     */
    public function logUpTo(BackupDestination $destination, DatabaseHistoryCopy $copy, int $moment): array
    {
        $engine = $this->engines->for($copy->history->type);
        $name = $engine->nameOn($copy->history->server);
        $found = [];
        $turns = [];
        $last = null;
        $until = 0;
        $hole = function () use (&$last, &$until, $name): HistoryRefused {
            return new HistoryRefused("Some of {$name}'s changes are missing from the bucket, so Coresmith can't rebuild that moment. " . ($last === null ? 'Pick a later one.' : 'The last one before the hole is ' . gmdate('M j, H:i', $until) . '.'));
        };
        $lines = [['folder' => (string) $copy->folder, 'line' => (string) $copy->line], ...app(DatabaseHistories::class)->after($copy->history, (string) $copy->line)];

        foreach ($lines as $later => $line) {
            $folder = "{$line['folder']}/{$line['line']}/log/";
            $next = $lines[$later + 1] ?? null;
            $read = false;

            foreach ($this->offsite->everything($destination, $folder, $later === 0 ? $folder . $copy->starts_at : '', self::PAGES) as $object) {
                if ($later > 0 && $engine->turn() !== null && preg_match('~/log/(' . $engine->turn() . ')\.(\d+)\.gz$~', $object['key'], $turn) === 1) {
                    $turns[] = ['name' => $turn[1], 'at' => (int) $turn[2], 'url' => $this->offsite->presignedGet($destination, $object['key'], self::COPY_MINUTES)];

                    continue;
                }

                if (preg_match('~/log/(' . $engine->piece() . ')\.(\d+)\.gz$~', $object['key'], $piece) !== 1) {
                    continue;
                }

                $cut = $next === null ? LogCut::Keep : $engine->cut($copy->history, $piece[1], $next);

                if ($cut === LogCut::Drop) {
                    continue;
                }

                $step = $later > 0 && !$read ? $engine->joins($copy, $last['name'] ?? null, $piece[1], $line) : $engine->step($copy, $last['name'] ?? null, $piece[1]);
                $read = true;

                if ($step !== LogStep::Again && ($last['at'] ?? 0) >= $moment) {
                    break 2;
                }

                if ($step === LogStep::Hole) {
                    throw $hole();
                }

                if ($step === LogStep::Again) {
                    array_pop($found);
                }

                $at = match (true) {
                    $next === null => (int) $piece[2],
                    $cut === LogCut::Trim => $next['at'],
                    default => min((int) $piece[2], $next['at']),
                };
                $last = ['name' => $piece[1], 'at' => $at, 'url' => $this->offsite->presignedGet($destination, $object['key'], self::COPY_MINUTES), 'line' => $later, 'trim' => $cut === LogCut::Trim ? $engine->trim($next) : null];
                $until = max($until, $last['at']);
                $found[] = $last;
            }

            if ($later > 0 && !$read) {
                throw $hole();
            }
        }

        if ($found === []) {
            throw new HistoryRefused("{$name}'s changes from that time aren't in the bucket any more, so Coresmith can't rebuild it. Pick a later moment.");
        }

        return [...$turns, ...$found];
    }

    /**
     * @param  Closure(string, string, string): bool  $needed
     */
    public function sweep(BackupDestination $destination, string $folder, Closure $needed): bool
    {
        $until = now()->addSeconds(self::SWEEP_SECONDS);
        $keys = [];

        foreach ($this->offsite->everything($destination, "{$folder}/", pages: PHP_INT_MAX) as $object) {
            [$line, $kind, $name] = [...explode('/', substr($object['key'], strlen($folder) + 1), 3), '', ''];

            if ($needed($line, $kind, $name)) {
                continue;
            }

            $keys[] = $object['key'];

            if (count($keys) >= self::DELETES_AT_ONCE) {
                $this->offsite->deleteAll($destination, $keys);
                $keys = [];

                if (now()->gte($until)) {
                    return false;
                }
            }
        }

        $this->offsite->deleteAll($destination, $keys);

        return true;
    }

    private function copyKey(DatabaseHistoryCopy $copy, int $number): string
    {
        return sprintf('%s/%s/copies/%s/%05d', $copy->folder, $copy->line, $copy->getKey(), $number);
    }
}
