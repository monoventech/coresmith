<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Cron;

use App\Services\Deployment\CronExpression;
use DateTimeZone;
use Throwable;

final class CronUtc
{
    private const DAYS = 400;

    public static function local(string $schedule, string $timezone): ?string
    {
        $offsets = self::offsets($timezone);

        if ($offsets === [0]) {
            return null;
        }

        [$minute, $hour] = explode(' ', $schedule);
        $minutes = [];
        $hours = [];

        foreach (CronExpression::values($hour, 1) as $at) {
            foreach (CronExpression::values($minute, 0) as $past) {
                foreach ($offsets as $offset) {
                    $local = (($at * 60 + $past + $offset) % 1440 + 1440) % 1440;
                    $hours[intdiv($local, 60)] = true;
                    $minutes[$local % 60] = true;
                }
            }
        }

        return self::field(array_keys($minutes), 60) . ' ' . self::field(array_keys($hours), 24) . ' * * *';
    }

    public static function covering(int $minutes): string
    {
        $minute = [];
        $hour = [];

        for ($moment = 0; $moment < 1440; $moment += $minutes) {
            $minute[$moment % 60] = true;
            $hour[intdiv($moment, 60)] = true;
        }

        return self::field(array_keys($minute), 60) . ' ' . self::field(array_keys($hour), 24) . ' * * *';
    }

    public static function every(int $minutes): string
    {
        return "set -- \$(date -u '+%-H %-M')\n[ \$(( (\$1 * 60 + \$2) % {$minutes} )) -eq 0 ] || exit 0";
    }

    public static function guard(string $schedule): string
    {
        [$minute, $hour, $day, $month, $weekday] = explode(' ', $schedule);
        $lines = ["set -- \$(date -u '+%-M %-H %-d %-m %w')"];

        foreach ([[$minute, 0, '$1'], [$hour, 1, '$2'], [$month, 3, '$4']] as [$field, $position, $value]) {
            if ($field !== '*') {
                $lines[] = self::match($field, $position, $value, 'exit 0');
            }
        }

        if (!str_starts_with($day, '*') && !str_starts_with($weekday, '*')) {
            $lines[] = self::match($day, 2, '$3', self::match($weekday, 4, '$5', 'exit 0'));
        } else {
            foreach ([[$day, 2, '$3'], [$weekday, 4, '$5']] as [$field, $position, $value]) {
                if ($field !== '*') {
                    $lines[] = self::match($field, $position, $value, 'exit 0');
                }
            }
        }

        return implode("\n", $lines);
    }

    private static function match(string $field, int $position, string $value, string $otherwise): string
    {
        return "case '," . implode(',', CronExpression::values($field, $position)) . ",' in *\",{$value},\"*) ;; *) {$otherwise} ;; esac";
    }

    /**
     * @param  list<int>  $values
     */
    private static function field(array $values, int $count): string
    {
        sort($values);

        return count($values) === $count ? '*' : implode(',', $values);
    }

    /**
     * @return list<int>
     */
    private static function offsets(string $timezone): array
    {
        try {
            $zone = new DateTimeZone($timezone);
        } catch (Throwable) {
            return [0];
        }

        $now = now()->getTimestamp();
        $offsets = [];

        foreach ($zone->getTransitions($now, $now + self::DAYS * 86400) ?: [] as $transition) {
            $offsets[intdiv((int) $transition['offset'], 60)] = true;
        }

        $offsets = array_keys($offsets);
        sort($offsets);

        return $offsets === [] ? [0] : $offsets;
    }
}
