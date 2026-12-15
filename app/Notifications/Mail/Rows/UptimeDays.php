<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Models\Application;
use App\Notifications\Mail\Bar;
use App\Notifications\Mail\Fill;
use App\Services\Monitors\AppUptime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

final class UptimeDays
{
    private const FILLS = ['full' => Fill::Success, 'gaps' => Fill::Warning, 'down' => Fill::Danger, 'none' => Fill::Empty];

    private const NOTES = [
        'gaps' => 'amber days missed some checks',
        'down' => 'red days missed most of them',
        'none' => "grey days weren't checked",
    ];

    public static function of(Application $application): ?Bar
    {
        $uptime = app(AppUptime::class)->for($application);

        if ($uptime === null) {
            return null;
        }

        $states = array_column($uptime['days'], 'state');
        $notes = array_values(array_intersect_key(self::NOTES, array_flip($states)));
        $summary = "{$uptime['percent']} of checks answered in the last " . AppUptime::DAYS . ' days';

        return new Bar(
            $summary,
            array_map(fn(string $state): Fill => self::FILLS[$state], $states),
            CarbonImmutable::parse($uptime['days'][0]['date'])->format('M j'),
            'Today',
            'Each bar is a day.' . ($notes === [] ? '' : ' ' . ucfirst(Arr::join($notes, ', ', ', and ')) . '.'),
            [$summary],
        );
    }
}
