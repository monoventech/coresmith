<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Notifications\Mail\Bar;
use App\Notifications\Mail\Fill;
use Carbon\CarbonImmutable;

final class TrialDays
{
    public static function of(int $days, int $total, CarbonImmutable $ends, bool $whole): Bar
    {
        $total = max(1, $total);
        $left = max(1, min($days, $total));
        $summary = match (true) {
            $days === 0 => 'The last day',
            $whole => "{$days} of {$total} days left",
            $days === 1 => '1 day left',
            default => "{$days} days left",
        };
        $started = ($whole ? 'Started ' : '') . $ends->subDays($total)->format('M j');
        $ending = 'Ends ' . $ends->format('M j');

        return new Bar(
            $summary,
            [...array_fill(0, $total - $left, Fill::Used), ...array_fill(0, $left, Fill::Warning)],
            $started,
            $ending,
            'Each bar is a day.',
            array_values(array_filter([$summary, $whole ? $started : null, $ending])),
        );
    }
}
