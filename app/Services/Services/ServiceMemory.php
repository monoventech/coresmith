<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Services;

use App\Enums\ServiceKind;
use App\Models\Server;
use App\Services\Database\RedisMemory;
use App\Services\Server\ServerMemory;

final class ServiceMemory
{
    public const STEPS = [256, 512, 1024, 2048, 4096, 8192, 16384, 32768, 65536];

    public const COMMAND_MB = 512;

    public const AGENT_MB = 4096;

    /**
     * @return non-empty-list<int>
     */
    public static function options(Server $server, ?int $current = null): array
    {
        $largest = RedisMemory::largestFor($server);
        $options = array_filter(self::STEPS, fn(int $step): bool => $step <= $largest || $step === $current);

        return $options === [] ? [self::STEPS[0]] : array_values($options);
    }

    public static function defaultFor(Server $server, ServiceKind $kind): int
    {
        $wanted = $kind->isAgent() ? self::AGENT_MB : self::COMMAND_MB;
        $half = intdiv(ServerMemory::mb($server), 2);
        $fitting = array_filter(self::options($server), fn(int $step): bool => $step <= min($wanted, $half));

        return $fitting === [] ? self::options($server)[0] : max($fitting);
    }
}
