<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use App\Models\DatabaseReplica;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

final class ReplicaTurn
{
    public const SECONDS = 180;

    /** @var array<string, Lock> */
    private static array $held = [];

    public static function take(DatabaseReplica $replica, Closure $work): bool
    {
        $key = self::key($replica);
        $lock = Cache::lock($key, self::SECONDS);

        if (!$lock->get()) {
            return false;
        }

        self::$held[$key] = $lock;

        try {
            $work();
        } finally {
            unset(self::$held[$key]);
            $lock->release();
        }

        return true;
    }

    public static function hold(DatabaseReplica $replica, int $seconds = self::SECONDS): void
    {
        $lock = self::$held[self::key($replica)] ?? null;
        $lock === null || $lock->refresh($seconds);
    }

    public static function key(DatabaseReplica $replica): string
    {
        return "database-replica:{$replica->getKey()}";
    }
}
