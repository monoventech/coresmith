<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Notifications\Mail\Step;

final class RestoreSteps
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    private const LABELS = [
        'bringing' => 'Copy the data',
        'backing_up' => 'Back up first',
        'copying' => 'Get the backup',
        'rebuilding' => 'Rebuild that moment',
        'stopping' => 'Stop apps',
        'restoring' => 'Restore',
        'hiding' => 'Hide personal data',
        'starting' => 'Start apps',
    ];

    private const ONLY_WHEN_RUN = ['bringing', 'backing_up', 'rebuilding', 'stopping', 'hiding', 'starting'];

    /**
     * @param  array<string, string>  $states
     * @return list<Step>
     */
    public static function of(array $states): array
    {
        if (array_intersect_key(self::LABELS, $states) === []) {
            return [];
        }

        $labels = isset($states['bringing']) || isset($states['rebuilding']) ? array_diff_key(self::LABELS, ['copying' => true]) : self::LABELS;
        $shown = array_filter($labels, fn(string $key): bool => isset($states[$key]) || !in_array($key, self::ONLY_WHEN_RUN, true), ARRAY_FILTER_USE_KEY);

        return array_values(array_map(fn(string $label, string $key): Step => match ($states[$key] ?? null) {
            self::DONE => Step::done($label),
            self::FAILED => Step::failed($label),
            default => Step::notRun($label),
        }, $shown, array_keys($shown)));
    }
}
