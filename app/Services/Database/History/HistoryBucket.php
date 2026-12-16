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
use App\Models\Server;
use App\Services\Database\OffsiteBackups;

final readonly class HistoryBucket
{
    public const COPY_MINUTES = 720;

    public const PAGES = 1000;

    public const DELETES_A_RUN = 5000;

    private const PIECE = '~/log/([0-9A-F]{24})\.(\d+)\.gz$~';

    public function __construct(private OffsiteBackups $offsite) {}

    public static function mark(BackupDestination $destination): string
    {
        return hash('sha256', implode('|', [$destination->endpoint, $destination->region, $destination->bucket]));
    }

    public static function folder(BackupDestination $destination, Server $server): string
    {
        $names = array_map(fn(string $name): string => (string) preg_replace('/[^A-Za-z0-9._-]/', '-', $name), [(string) $server->team?->slug, (string) $server->name]);

        return implode('/', array_filter([trim((string) $destination->prefix, '/'), ...$names, 'postgresql-history'], fn(string $part): bool => $part !== ''));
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
        $folder = "{$history->folder}/{$copy->line}/log/";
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

    public function forget(BackupDestination $destination, DatabaseHistoryCopy $copy): void
    {
        $this->deleteUnder($destination, "{$copy->history->folder}/{$copy->line}/copies/{$copy->getKey()}/");
    }

    public function forgetLog(BackupDestination $destination, DatabaseHistory $history, string $line, ?string $before = null): void
    {
        $this->deleteUnder($destination, "{$history->folder}/{$line}/log/", $before);
    }

    public function forgetAll(BackupDestination $destination, DatabaseHistory $history): void
    {
        $this->deleteUnder($destination, "{$history->folder}/");
    }

    private function copyKey(DatabaseHistoryCopy $copy, int $number): string
    {
        return sprintf('%s/%s/copies/%s/%05d', $copy->history->folder, $copy->line, $copy->getKey(), $number);
    }

    private function deleteUnder(BackupDestination $destination, string $folder, ?string $before = null): void
    {
        $keys = [];

        foreach ($this->offsite->everything($destination, $folder, pages: self::PAGES) as $object) {
            if (($before !== null && basename($object['key']) >= $before) || count($keys) >= self::DELETES_A_RUN) {
                break;
            }

            $keys[] = $object['key'];
        }

        $this->offsite->deleteAll($destination, $keys);
    }
}
