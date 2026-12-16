<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\History;

final readonly class HistoryReading
{
    /**
     * @param  list<array{name: string, size: int, at: int}>  $pieces
     * @param  array{failed: string}|array{at: int, from: string, sizes: list<int>}|null  $copied
     */
    private function __construct(
        public int $now,
        public array $pieces,
        public int $waiting,
        public int $queued,
        public bool $gap,
        public int $disk,
        public bool $answers,
        public bool $keeps,
        public bool $stuck,
        public ?int $major,
        public int $bytes,
        public bool $copying,
        public ?array $copied,
    ) {}

    public static function from(string $output): self
    {
        preg_match_all('/^@@piece ([0-9A-F]{8}(?:[0-9A-F]{16}|\.history)) (\d+) (\d+)$/m', $output, $pieces, PREG_SET_ORDER);
        $archiver = preg_match('/^@@archiver (\w+) (\d+) (\d+) (\d+) (\d+) (\d+) (\d+)$/m', $output, $said) === 1 ? $said : null;

        return new self(
            now: preg_match('/^@@now (\d+)$/m', $output, $now) === 1 ? (int) $now[1] : 0,
            pieces: array_map(fn(array $piece): array => ['name' => $piece[1], 'size' => (int) $piece[2], 'at' => (int) $piece[3]], $pieces),
            waiting: preg_match('/^@@waiting (\d+)$/m', $output, $waiting) === 1 ? (int) $waiting[1] : 0,
            queued: $archiver === null ? 0 : (int) $archiver[7],
            gap: preg_match('/^@@gap$/m', $output) === 1,
            disk: preg_match('/^@@disk (\d+)$/m', $output, $disk) === 1 ? (int) $disk[1] : 0,
            answers: $archiver !== null,
            keeps: $archiver !== null && $archiver[1] !== 'off',
            stuck: $archiver !== null && (int) $archiver[2] > 0 && (int) $archiver[3] > (int) $archiver[4],
            major: $archiver === null ? null : intdiv((int) $archiver[5], 10_000),
            bytes: $archiver === null ? 0 : (int) $archiver[6],
            copying: preg_match('/^@@copying$/m', $output) === 1,
            copied: self::copied($output),
        );
    }

    /**
     * @return array{failed: string}|array{at: int, from: string, sizes: list<int>}|null
     */
    private static function copied(string $output): ?array
    {
        if (preg_match('/^@@copy done (\d+) ([0-9A-F]{24}) ([\d,]+)$/m', $output, $done) === 1) {
            return ['at' => (int) $done[1], 'from' => $done[2], 'sizes' => array_map(intval(...), array_values(array_filter(explode(',', $done[3]), fn(string $size): bool => $size !== '')))];
        }

        return preg_match('/^@@copy failed ?(.*)$/m', $output, $failed) === 1 ? ['failed' => trim($failed[1])] : null;
    }
}
