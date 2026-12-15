<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Notifications\Mail\Bar;
use App\Notifications\Mail\Fill;
use App\Services\Updates\UpdateStatus;

final class UpdateSteps
{
    /**
     * @param  array<string, mixed>  $status
     */
    public static function of(array $status): ?Bar
    {
        $steps = array_slice(UpdateStatus::STEPS, 0, UpdateStatus::COUNTED);
        $failed = array_search($status['failed_step'] ?? null, array_keys($steps), true);

        if ($failed === false) {
            return null;
        }

        $labels = array_values($steps);
        $summary = 'Stopped at step ' . ($failed + 1) . ' of ' . UpdateStatus::COUNTED . ', ' . lcfirst($labels[$failed]);

        return new Bar(
            $summary,
            [
                ...array_fill(0, $failed, Fill::Success),
                ($status['state'] ?? null) === UpdateStatus::ABORTED ? Fill::Warning : Fill::Danger,
                ...array_fill(0, UpdateStatus::COUNTED - $failed - 1, Fill::Empty),
            ],
            $labels[0],
            $labels[UpdateStatus::COUNTED - 1],
            'Each bar is a step of the update.',
            [$summary],
        );
    }
}
