<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Enums\PowerState;
use App\Models\Application;
use App\Notifications\Mail\Fill;
use App\Notifications\Mail\Step;
use App\Services\Panel\SmartToggles;

final class Switches
{
    /**
     * @return list<Step>
     */
    public static function of(Application $application): array
    {
        $toggles = app(SmartToggles::class);
        $app = match ($application->power_state) {
            PowerState::Stopped => new Step('App', 'Stopped', Fill::Empty),
            PowerState::Sleeping => new Step('App', 'Sleeping', Fill::Used),
            default => new Step('App', 'On', Fill::Success),
        };

        return [
            $app,
            ...array_map(function (string $key) use ($application, $toggles, $app): Step {
                $on = $toggles->isOn($application, $key);

                return new Step($toggles->label($key), $on ? 'On' : 'Off', match (true) {
                    !$on => Fill::Empty,
                    $app->fill !== Fill::Success => Fill::Used,
                    $key === SmartToggles::MAINTENANCE => Fill::Warning,
                    default => Fill::Success,
                });
            }, $toggles->available($application)),
        ];
    }
}
