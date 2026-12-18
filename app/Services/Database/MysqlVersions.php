<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\Server;

final class MysqlVersions
{
    public const PACKAGES = 'mysql-server mysql mysql-common mysql-errmsg';

    private const UPGRADES = [
        'rocky' => ['9' => [800 => 804]],
        'almalinux' => ['9' => [800 => 804]],
    ];

    public static function canChangeOn(Server $server): bool
    {
        return !MysqlDriver::isMariaDb($server->os_name) && self::upgradesOn($server) !== [];
    }

    public static function major(?string $version): ?int
    {
        return $version !== null && preg_match('/^(\d+)\.(\d+)/', $version, $major) === 1 ? (int) $major[1] * 100 + (int) $major[2] : null;
    }

    public static function label(int $major): string
    {
        return intdiv($major, 100) . '.' . $major % 100;
    }

    /**
     * @return list<int>
     */
    public static function newerThan(Server $server, ?string $version): array
    {
        $to = self::upgradesOn($server)[self::major($version) ?? 0] ?? null;

        return $to === null ? [] : [$to];
    }

    public static function stream(Server $server, ?string $version): ?string
    {
        $major = self::major($version);

        return $major === null ? null : self::streamFor($server, $major);
    }

    /**
     * @return list<int>
     */
    public static function readers(int $major): array
    {
        $later = [];

        foreach (self::UPGRADES as $versions) {
            foreach ($versions as $upgrades) {
                $later[] = $upgrades[$major] ?? $major;
            }
        }

        return array_values(array_unique([$major, ...$later]));
    }

    public static function streamFor(Server $server, int $major): ?string
    {
        return in_array($major, self::upgradesOn($server), true) ? 'mysql:' . self::label($major) : null;
    }

    /**
     * @return array<int, int>
     */
    private static function upgradesOn(Server $server): array
    {
        return self::UPGRADES[(string) $server->os_name][(string) (int) $server->os_version] ?? [];
    }
}
