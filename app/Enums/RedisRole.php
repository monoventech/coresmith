<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum RedisRole: string
{
    case Mixed = 'mixed';
    case Cache = 'cache';

    public const SNAPSHOTS = '3600 1 300 100 60 10000';

    public function label(): string
    {
        return match ($this) {
            self::Mixed => 'Cache, queues and sessions',
            self::Cache => 'Cache only',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Mixed => "When it's full, Redis drops the least-used keys that expire, such as cached values, and keeps the rest, such as queued jobs. It saves to disk every second, so its keys survive a restart.",
            self::Cache => "When it's full, Redis drops the least-used keys. Nothing is saved to disk, so a restart empties it.",
        };
    }

    /**
     * @return array<string, string>
     */
    public function settings(): array
    {
        return match ($this) {
            self::Mixed => ['maxmemory-policy' => 'volatile-lru', 'appendonly' => 'yes', 'appendfsync' => 'everysec', 'save' => self::SNAPSHOTS],
            self::Cache => ['maxmemory-policy' => 'allkeys-lru', 'appendonly' => 'no', 'save' => ''],
        };
    }

    /**
     * @return list<string>
     */
    public function configLines(): array
    {
        $lines = [];

        foreach ($this->settings() as $key => $value) {
            if ($key !== 'save') {
                $lines[] = "{$key} {$value}";

                continue;
            }

            if ($value === '') {
                $lines[] = 'save ""';

                continue;
            }

            foreach (array_chunk(explode(' ', $value), 2) as [$seconds, $changes]) {
                $lines[] = "save {$seconds} {$changes}";
            }
        }

        return $lines;
    }
}
