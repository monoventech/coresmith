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

    private const PIECE = '~/log/([0-9A-F]{24})\.(\d+)\.gz$~';

    public function __construct(private OffsiteBackups $offsite) {}

    public static function mark(BackupDestination $destination): string
    {
        return hash('sha256', implode('|', [$destination->endpoint, $destination->region, $destination->bucket]));
    }

    public static function folder(BackupDestination $destination, DatabaseHistory $history): string
    {
        $names = array_map(fn(string $name): string => (string) preg_replace('/[^A-Za-z0-9._-]/', '-', $name), [(string) $history->server?->team?->slug, (string) $history->server?->name]);

        return implode('/', array_filter([trim((string) $destination->prefix, '/'), ...$names, 'postgresql-history', (string) $history->getKey()], fn(string $part): bool => $part !== ''));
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
     * @return array<string, string>
     */
    public function logUpTo(BackupDestination $destination, DatabaseHistoryCopy $copy, int $moment): array
    {
        $history = $copy->history;
        $each = intdiv(0x100000000, max(1, (int) $history->segment_bytes));
        $number = fn(string $name): int => (int) hexdec(substr($name, 8, 8)) * $each + (int) hexdec(substr($name, 16, 8));
        $folder = "{$copy->folder}/{$copy->line}/log/";
        $found = [];
        $last = 0;
        $next = $number((string) $copy->starts_at);

        foreach ($this->offsite->everything($destination, $folder, $folder . $copy->starts_at, self::PAGES) as $object) {
            if (preg_match(self::PIECE, $object['key'], $piece) !== 1 || isset($found[$piece[1]])) {
                continue;
            }

            if ($number($piece[1]) !== $next) {
                throw new HistoryRefused("Some of PostgreSQL's changes are missing from the bucket, so Coresmith can't rebuild that moment. " . ($last === 0 ? 'Pick a later one.' : 'The last one before the hole is ' . gmdate('M j, H:i', $last) . '.'));
            }

            $found[$piece[1]] = $this->offsite->presignedGet($destination, $object['key'], self::COPY_MINUTES);
            $last = (int) $piece[2];
            $next++;

            if ($last >= $moment) {
                break;
            }
        }

        if ($found === []) {
            throw new HistoryRefused("PostgreSQL's changes from that time aren't in the bucket any more, so Coresmith can't rebuild it. Pick a later moment.");
        }

        return $found;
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
