<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

final readonly class ReplicaReading
{
    private function __construct(
        public bool $answers,
        public bool $live,
        public ?int $major,
        public bool $follows,
        public int $behind,
        public float $seconds,
        public bool $lost,
        public ?int $copied,
        public ?int $total,
        public ?string $events = null,
    ) {}

    public static function from(string $output): self
    {
        $live = preg_match('/^@@live ([01]) (\d+)$/m', $output, $said) === 1 ? $said : null;
        $follows = preg_match('/^@@follows \w+ (-?\d+) (\d+(?:\.\d+)?)$/m', $output, $said) === 1 ? $said : null;
        $copied = preg_match('/^@@copied (\d+) (\d+)$/m', $output, $said) === 1 ? $said : null;

        return new self(
            answers: $live !== null,
            live: ($live[1] ?? '0') === '1',
            major: $live === null ? null : (int) $live[2],
            follows: $follows !== null,
            behind: max(0, (int) ($follows[1] ?? 0)),
            seconds: (float) ($follows[2] ?? 0),
            lost: preg_match('/^@@slot lost$/m', $output) === 1,
            copied: $copied === null ? null : (int) $copied[1],
            total: $copied === null ? null : (int) $copied[2],
            events: preg_match('/^@@events ([A-Za-z0-9+\/=]*)$/m', $output, $said) === 1 ? $said[1] : null,
        );
    }
}
