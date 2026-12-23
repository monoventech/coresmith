<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use App\Models\Server;

final class PostgresVersions
{
    public const OFFERED = [19, 18, 17, 16];

    public const USUAL = 18;

    private const SHIPPED = [
        'ubuntu' => ['22.04' => 14, '24.04' => 16, '26.04' => 18],
        'debian' => ['12' => 15, '13' => 17],
        'rocky' => ['9' => 13, '10' => 16],
        'almalinux' => ['9' => 13, '10' => 16],
        'amzn' => ['2023' => 17],
    ];

    private const RED_HAT = ['rocky', 'almalinux', 'amzn'];

    public static function canChangeOn(Server $server): bool
    {
        return self::shippedOn($server) !== null;
    }

    public static function shippedOn(Server $server): ?int
    {
        $system = (string) $server->os_name;
        $version = (string) $server->os_version;

        return self::SHIPPED[$system][self::redHat($server) ? (string) (int) $version : $version] ?? null;
    }

    public static function redHat(Server $server): bool
    {
        return in_array($server->os_name, self::RED_HAT, true);
    }

    public static function usualOn(Server $server): ?int
    {
        $shipped = self::shippedOn($server);

        return match (true) {
            $shipped === null => null,
            $shipped < min(self::OFFERED) && self::redHat($server) => self::USUAL,
            default => $shipped,
        };
    }

    /**
     * @return list<int>
     */
    public static function toStartOn(Server $server, ?bool $holdsDatabases = null): array
    {
        $usual = self::usualOn($server);
        $installed = in_array(DatabaseType::Postgresql->value, (array) (((array) $server->meta)['installed_databases'] ?? []), true)
            || ($holdsDatabases ?? ManagedDatabase::query()->where('server_id', $server->getKey())->where('type', DatabaseType::Postgresql)->exists());

        $shipped = (int) self::shippedOn($server);

        return $usual === null || $installed ? [] : array_values(array_unique([$usual, $shipped, ...array_reverse(self::newerThan((string) $shipped))]));
    }

    public static function install(Server $server, int $major): string
    {
        $script = self::redHat($server)
            ? PostgresRepository::RED_HAT . "repository {$major}\npackages postgresql{$major}-server postgresql{$major}-contrib || exit 3\n" . PostgresRedHat::PLACES . PostgresRedHat::begin($major)
            : PostgresRepository::FUNCTIONS . "repository\npackages postgresql-{$major}";

        return 'bash -c ' . escapeshellarg("export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l\nsay() { echo \"\$*\" >&2; }\n{$script}");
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
