<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class QueueHeartbeat
{
    public const KEY = 'coresmith:queue:heartbeat';

    public const ALIVE_MINUTES = 2;

    private const EVERY_SECONDS = 30;

    private static int $written = 0;

    public static function beat(): void
    {
        $now = time();

        if ($now - self::$written < self::EVERY_SECONDS) {
            return;
        }

        self::$written = $now;
        rescue(fn() => Cache::forever(self::KEY, $now), report: false);
    }

    public static function forget(): void
    {
        self::$written = 0;
    }

    public function last(): ?CarbonImmutable
    {
        $at = rescue(fn(): mixed => Cache::get(self::KEY), report: false);

        return is_numeric($at) ? CarbonImmutable::createFromTimestamp((int) $at) : null;
    }

    public function alive(): bool
    {
        return $this->last()?->gte(now()->subMinutes(self::ALIVE_MINUTES)) ?? false;
    }
}
