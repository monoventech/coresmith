<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\ManagedDatabase;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class RedisUsage
{
    public const CACHE_SECONDS = 120;

    public const READ_SECONDS = 10;

    public function __construct(private readonly SSHConnectionManager $connections, private readonly RedisInstance $redis) {}

    /**
     * @return array{used_mb: int|null}|null
     */
    public function cached(ManagedDatabase $database): ?array
    {
        $reading = Cache::get($this->key($database));

        return is_array($reading) ? $reading : null;
    }

    /**
     * @return array{used_mb: int|null}
     */
    public function refresh(ManagedDatabase $database): array
    {
        $server = $database->server;
        $used = null;

        if ($server !== null && is_string($database->db_password)) {
            $connection = $this->connections->brief($server, self::READ_SECONDS);

            try {
                $used = $this->redis->usedMb($connection, (int) $database->port, $database->db_password);
            } catch (Throwable) {
                $used = null;
            } finally {
                $connection->disconnect();
            }
        }

        $reading = ['used_mb' => $used];

        Cache::put($this->key($database), $reading, self::CACHE_SECONDS);

        return $reading;
    }

    public function forget(ManagedDatabase $database): void
    {
        Cache::forget($this->key($database));
    }

    private function key(ManagedDatabase $database): string
    {
        return 'redis-usage:' . $database->getKey();
    }
}
