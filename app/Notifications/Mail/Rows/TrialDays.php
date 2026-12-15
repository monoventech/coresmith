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
    public static function of(int $days, int $total, CarbonImmutable $ends): Bar
    {
        $left = max(1, min($days, $total));
        $summary = $days === 0 ? 'The last day' : "{$days} of {$total} days left";
        $started = 'Started ' . $ends->subDays($total)->format('M j');
        $ending = 'Ends ' . $ends->format('M j');

        return new Bar(
            $summary,
            [...array_fill(0, $total - $left, Fill::Used), ...array_fill(0, $left, Fill::Warning)],
            $started,
            $ending,
            'Each bar is a day of the trial.',
            [$summary, $started, $ending],
        );
    }
}
