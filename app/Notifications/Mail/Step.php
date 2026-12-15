<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail;

final readonly class Step
{
    public function __construct(public string $label, public string $status, public Fill $fill) {}

    public static function done(string $label, ?string $took = null): self
    {
        return new self($label, filled($took) ? "Done in {$took}" : 'Done', Fill::Success);
    }

    public static function failed(string $label, ?string $took = null): self
    {
        return new self($label, filled($took) ? "Failed after {$took}" : 'Failed', Fill::Danger);
    }

    public static function skipped(string $label): self
    {
        return new self($label, 'Skipped', Fill::Empty);
    }

    public static function notRun(string $label): self
    {
        return new self($label, 'Not run', Fill::Empty);
    }

    /**
     * @param  list<string>  $labels
     * @param  array<int, string>  $times
     * @return list<self>
     */
    public static function upTo(array $labels, ?int $failed, array $times = []): array
    {
        return array_map(fn(string $label, int $index): self => match (true) {
            $failed === null || $index < $failed => self::done($label, $times[$index] ?? null),
            $index === $failed => self::failed($label, $times[$index] ?? null),
            default => self::notRun($label),
        }, $labels, array_keys($labels));
    }
}
