<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Models\Deployment;
use App\Notifications\Mail\Step;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Panel\DeploymentPresenter;

final class DeploySteps
{
    /**
     * @return list<Step>
     */
    public static function of(Deployment $deployment): array
    {
        $phases = self::phases($deployment);
        $states = array_column($phases, 'state');

        if (!in_array('done', $states, true) && !in_array('failed', $states, true)) {
            return [];
        }

        $steps = array_map(fn(array $phase): Step => match ($phase['state']) {
            'done' => Step::done($phase['label'], $phase['key'] === DeploymentPhases::SWAP ? null : $phase['duration']),
            'failed' => Step::failed($phase['label'], $phase['duration']),
            default => Step::skipped($phase['label']),
        }, $phases);

        return in_array('failed', $states, true) ? $steps : [...$steps, Step::failed($deployment->start_failed ? 'Processes' : 'Finish up')];
    }

    /**
     * @return array{key: string, label: string, state: string, duration: string}|null
     */
    public static function failed(Deployment $deployment): ?array
    {
        return collect(self::phases($deployment))->firstWhere('state', 'failed');
    }

    /**
     * @return list<array{key: string, label: string, state: string, duration: string}>
     */
    private static function phases(Deployment $deployment): array
    {
        $phases = app(DeploymentPhases::class)->states($deployment);
        $last = array_key_last(array_filter($phases, fn(array $phase): bool => $phase['state'] === 'done'));

        if ($last === null || in_array('failed', array_column($phases, 'state'), true) || DeploymentPresenter::reachedUsers($deployment)) {
            return $phases;
        }

        $phases[$last]['state'] = 'failed';

        return $phases;
    }
}
