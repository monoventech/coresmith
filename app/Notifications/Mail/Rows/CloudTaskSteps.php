<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Notifications\Mail\Step;
use App\Services\Cloud\Tasks\CloudTask;

final class CloudTaskSteps
{
    private const START = 'Start it up';

    private const CREATE = [
        'Create it' => ['create'],
        self::START => ['boot'],
        'Sign in' => ['ssh'],
        'Finish its setup' => ['settle'],
    ];

    private const RESIZE = [
        'Shut down' => ['power_off', 'wait_off'],
        'Change the size' => ['change', 'wait_change'],
        self::START => ['power_on', 'wait_on'],
        'Sign in' => ['reconnect'],
    ];

    /**
     * @return list<Step>
     */
    public static function of(string $type, ?string $step, bool $powerCycle, ?bool $restarted): array
    {
        $steps = match ($type) {
            CloudTask::CREATE => self::CREATE,
            CloudTask::RESIZE => $powerCycle ? self::RESIZE : array_diff_key(self::RESIZE, ['Shut down' => true, self::START => true]),
            default => [],
        };

        $failed = collect($steps)->values()->search(fn(array $keys): bool => in_array($step, $keys, true));

        if ($failed === false) {
            return [];
        }

        $shown = Step::upTo(array_keys($steps), $failed);

        if ($restarted === null) {
            return $shown;
        }

        return array_map(fn(Step $one): Step => match (true) {
            $one->label !== self::START => $one,
            $restarted => Step::done(self::START),
            default => Step::failed(self::START),
        }, $shown);
    }
}
