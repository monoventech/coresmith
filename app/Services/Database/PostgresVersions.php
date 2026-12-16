<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\Server;

final class PostgresVersions
{
    public const OFFERED = [19, 18, 17, 16];

    private const SYSTEMS = ['ubuntu' => ['22.04', '24.04', '26.04'], 'debian' => ['12', '13']];

    public static function canChangeOn(Server $server): bool
    {
        return in_array((string) $server->os_version, self::SYSTEMS[(string) $server->os_name] ?? [], true);
    }

    public static function major(?string $version): ?int
    {
        return $version !== null && preg_match('/^(\d+)/', $version, $major) === 1 ? (int) $major[1] : null;
    }

    /**
     * @return list<int>
     */
    public static function newerThan(?string $version): array
    {
        $major = self::major($version);

        return $major === null ? [] : array_values(array_filter(self::OFFERED, fn(int $offered): bool => $offered > $major));
    }
}
