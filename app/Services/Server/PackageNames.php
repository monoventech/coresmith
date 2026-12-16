<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

use App\Models\Server;

final class PackageNames
{
    private const NAMES = [
        'debian' => ['libmysqlclient-dev' => 'default-libmysqlclient-dev', 'mysql-server' => 'default-mysql-server'],
        'amzn' => ['ncdu' => null, 'mysql-devel' => 'mariadb-connector-c-devel', 'mysql-server' => 'mariadb118-server', 'postgresql-server' => 'postgresql17-server', 'postgresql-contrib' => 'postgresql17-contrib', 'redis' => 'redis6'],
        'el10' => ['mysql-devel' => 'mysql8.4-devel', 'mysql-server' => 'mysql8.4-server', 'redis' => 'valkey'],
    ];

    public static function on(Server $server, string $package): ?string
    {
        $names = self::NAMES[self::system($server)] ?? [];

        return array_key_exists($package, $names) ? $names[$package] : $package;
    }

    private static function system(Server $server): string
    {
        return in_array($server->os_name, ['rocky', 'almalinux'], true) && (int) $server->os_version >= 10 ? 'el10' : (string) $server->os_name;
    }
}
