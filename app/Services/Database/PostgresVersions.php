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

    private const SHIPPED = ['ubuntu' => ['22.04' => 14, '24.04' => 16, '26.04' => 18], 'debian' => ['12' => 15, '13' => 17]];

    public static function canChangeOn(Server $server): bool
    {
        return self::shippedOn($server) !== null;
    }

    public static function shippedOn(Server $server): ?int
    {
        return self::SHIPPED[(string) $server->os_name][(string) $server->os_version] ?? null;
    }

    /**
     * @return list<int>
     */
    public static function toStartOn(Server $server): array
    {
        $shipped = self::shippedOn($server);
        $installed = in_array(DatabaseType::Postgresql->value, (array) (((array) $server->meta)['installed_databases'] ?? []), true)
            || ManagedDatabase::query()->where('server_id', $server->getKey())->where('type', DatabaseType::Postgresql)->exists();

        return $shipped === null || $installed ? [] : [$shipped, ...array_reverse(self::newerThan((string) $shipped))];
    }

    public static function install(int $major): string
    {
        return 'bash -c ' . escapeshellarg("export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l\nsay() { echo \"\$*\" >&2; }\n" . PostgresRepository::FUNCTIONS . "repository\npackages postgresql-{$major}");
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
