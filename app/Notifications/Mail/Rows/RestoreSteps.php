<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Notifications\Mail\Step;

final class RestoreSteps
{
    private const LABELS = [
        'backing_up' => 'Back up first',
        'copying' => 'Get the backup',
        'stopping' => 'Stop apps',
        'restoring' => 'Restore',
        'starting' => 'Start apps',
    ];

    /**
     * @return list<Step>
     */
    public static function of(bool $succeeded, ?string $stopped, bool $restarted): array
    {
        $labels = array_values(self::LABELS);

        if ($succeeded) {
            return Step::upTo($labels, null);
        }

        $failed = array_search($stopped, array_keys(self::LABELS), true);

        if ($failed === false) {
            return [];
        }

        $steps = Step::upTo($labels, $failed);

        return $restarted ? [...array_slice($steps, 0, -1), Step::done(self::LABELS['starting'])] : $steps;
    }
}
