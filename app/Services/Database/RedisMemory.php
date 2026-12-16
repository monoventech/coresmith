<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\Server;
use App\Services\Server\ServerMemory;

final class RedisMemory
{
    public const SMALLEST_MB = 32;

    public const DEFAULT_SHARE = 10;

    public const DEFAULT_FLOOR_MB = 64;

    public const LARGEST_SHARE = 75;

    public const HEADROOM_PERCENT = 150;

    public static function defaultFor(?Server $server): int
    {
        return max(self::DEFAULT_FLOOR_MB, intdiv(ServerMemory::mb($server) * self::DEFAULT_SHARE, 100));
    }

    public static function roomFor(int $usedMb): int
    {
        return intdiv($usedMb * self::HEADROOM_PERCENT + 99, 100);
    }

    public static function largestFor(?Server $server): int
    {
        return max(self::SMALLEST_MB, intdiv(ServerMemory::mb($server) * self::LARGEST_SHARE, 100));
    }
}
