<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use Carbon\CarbonImmutable;

final readonly class CopyReading
{
    private function __construct(
        public bool $copying,
        public bool $done,
        public ?string $failed,
        public bool $kept,
        public bool $runs,
        public bool $replica,
        public bool $receives,
        public ?CarbonImmutable $lastChange,
        public ?string $said,
        public ?int $copied,
        public ?int $total,
    ) {}

    public static function from(string $output): self
    {
        $copied = preg_match('/^@@copied (\d+) (\d+)$/m', $output, $bytes) === 1 ? $bytes : null;
        $engine = preg_match('/^@@replica ([01]) (\d+) (\d+)$/m', $output, $said) === 1 ? $said : null;

        return new self(
            copying: preg_match('/^@@copying$/m', $output) === 1,
            done: preg_match('/^@@copy done \d+$/m', $output) === 1,
            failed: preg_match('/^@@copy failed ?(?:kept\b)?(.*)$/m', $output, $failed) === 1 ? trim($failed[1]) : null,
            kept: preg_match('/^@@copy failed kept\b/m', $output) === 1,
            runs: $engine !== null,
            replica: ($engine[1] ?? '0') === '1',
            receives: ($engine[3] ?? '0') !== '0',
            lastChange: ($engine[2] ?? '0') === '0' ? null : CarbonImmutable::createFromTimestamp((int) $engine[2]),
            said: preg_match('/^@@said (?:FATAL|PANIC|ERROR): *(.+)$/m', $output, $line) === 1 ? trim($line[1]) : null,
            copied: $copied === null ? null : (int) $copied[1],
            total: $copied === null ? null : (int) $copied[2],
        );
    }
}
