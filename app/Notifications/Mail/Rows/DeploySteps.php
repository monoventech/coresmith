<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Models\Deployment;
use App\Notifications\Mail\Step;
use App\Services\Deployment\DeploymentPhases;

final class DeploySteps
{
    /**
     * @return list<Step>
     */
    public static function of(Deployment $deployment): array
    {
        $phases = app(DeploymentPhases::class)->states($deployment);
        $states = array_column($phases, 'state');

        if (!in_array('done', $states, true) && !in_array('failed', $states, true)) {
            return [];
        }

        $steps = array_map(fn(array $phase): Step => match ($phase['state']) {
            'done' => Step::done($phase['label'], $phase['duration']),
            'failed' => Step::failed($phase['label'], $phase['duration']),
            default => Step::skipped($phase['label']),
        }, $phases);

        return in_array('failed', $states, true) ? $steps : [...$steps, Step::failed('Processes')];
    }
}
