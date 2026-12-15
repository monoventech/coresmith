<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Notifications\Mail\Rows;

use App\Enums\MonitorKind;
use App\Jobs\DeployApplication;
use App\Notifications\Mail\Bar;
use App\Notifications\Mail\Fill;
use App\Services\Monitors\MonitorLimit;

final class Reading
{
    private const BARS = 20;

    private const PERCENT = 5.0;

    private const ROUNDING = 0.0001;

    public static function of(MonitorKind $kind, float $value, MonitorLimit $limit): Bar
    {
        return match ($kind) {
            MonitorKind::Disk => self::disk((int) floor($value), $limit->threshold),
            MonitorKind::Load => self::load($value, $limit->threshold),
            MonitorKind::Memory => self::share((int) floor($value) . '% used', $value, $limit->threshold, 'memory'),
            default => self::share((int) floor($value) . '% busy', $value, $limit->threshold, 'processor'),
        };
    }

    public static function disk(int $percent, float $limit): Bar
    {
        $stop = (float) DeployApplication::DISK_ABORT_PERCENT;

        return self::bar(
            "{$percent}% used",
            self::segments((float) $percent, self::PERCENT, $limit, $stop),
            'Alerts start at ' . self::number($limit) . '%',
            'Deploys stop at ' . self::number($stop) . '%',
            'Each bar is 5% of the disk.',
        );
    }

    private static function share(string $summary, float $value, float $limit, string $of): Bar
    {
        return self::bar($summary, self::segments($value, self::PERCENT, $limit), 'Alerts start at ' . self::number($limit) . '%', null, "Each bar is 5% of the {$of}.");
    }

    private static function load(float $value, float $limit): Bar
    {
        $width = $limit / (self::BARS / 2);

        return self::bar(
            number_format($value, 2) . ' per core',
            self::segments($value, $width, $limit),
            'Alerts start at ' . self::number($limit) . ' per core',
            null,
            'Each bar is ' . self::number($width) . ' per core.',
        );
    }

    /**
     * @return list<Fill>
     */
    private static function segments(float $value, float $width, float $limit, ?float $stop = null): array
    {
        return array_map(function (int $index) use ($value, $width, $limit, $stop): Fill {
            $filled = $value > $index * $width + self::ROUNDING;
            $end = ($index + 1) * $width - self::ROUNDING;

            return match (true) {
                $stop !== null && $end > $stop => $filled ? Fill::Danger : Fill::Stop,
                !$filled => Fill::Empty,
                $end > $limit => Fill::Warning,
                default => Fill::Used,
            };
        }, range(0, self::BARS - 1));
    }

    /**
     * @param  list<Fill>  $segments
     */
    private static function bar(string $summary, array $segments, string $left, ?string $right, string $key): Bar
    {
        return new Bar($summary, $segments, $left, $right, $key, array_values(array_filter([$summary, $left, $right])));
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
