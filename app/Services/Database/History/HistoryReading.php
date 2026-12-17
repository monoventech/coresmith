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
     * @param  array{id: string, failed: string}|array{id: string, at: int, from: string, sizes: list<int>}|null  $copied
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
        preg_match_all('/^@@piece ([0-9A-F]{8}(?:[0-9A-F]{16}|\.history)|\d{10}\.\d{10}\.\d{12}-\d{12}) (\d+) (\d+)$/m', $output, $pieces, PREG_SET_ORDER);
        $engine = preg_match('/^@@engine ([01]) ([01]) (\d+) (\d+) (\d+)$/m', $output, $said) === 1 ? $said : null;

        return new self(
            now: preg_match('/^@@now (\d+)$/m', $output, $now) === 1 ? (int) $now[1] : 0,
            pieces: array_map(fn(array $piece): array => ['name' => $piece[1], 'size' => (int) $piece[2], 'at' => (int) $piece[3]], $pieces),
            waiting: preg_match('/^@@waiting (\d+)$/m', $output, $waiting) === 1 ? (int) $waiting[1] : 0,
            queued: (int) ($engine[3] ?? 0),
            gap: preg_match('/^@@gap$/m', $output) === 1,
            disk: preg_match('/^@@disk (\d+)$/m', $output, $disk) === 1 ? (int) $disk[1] : 0,
            answers: $engine !== null,
            keeps: ($engine[1] ?? '0') === '1',
            stuck: ($engine[2] ?? '0') === '1',
            major: $engine === null ? null : (int) $engine[4],
            bytes: (int) ($engine[5] ?? 0),
            copying: preg_match('/^@@copying$/m', $output) === 1,
            copied: self::copied($output),
        );
    }

    /**
     * @return array{id: string, failed: string}|array{id: string, at: int, from: string, sizes: list<int>}|null
     */
    private static function copied(string $output): ?array
    {
        if (preg_match('/^@@copy done (\w{26}) (\d+) ([0-9A-F]{24}|\d{10}) ([\d,]+)$/m', $output, $done) === 1) {
            return ['id' => $done[1], 'at' => (int) $done[2], 'from' => $done[3], 'sizes' => array_map(intval(...), array_values(array_filter(explode(',', $done[4]), fn(string $size): bool => $size !== '')))];
        }

        return preg_match('/^@@copy failed (\w{26}) ?(.*)$/m', $output, $failed) === 1 ? ['id' => $failed[1], 'failed' => trim($failed[2])] : null;
    }
}
