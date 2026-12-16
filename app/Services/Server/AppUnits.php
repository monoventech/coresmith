<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

use App\Models\Service;

final class AppUnits
{
    public static function listed(): string
    {
        return self::matching('coresmith-app-*');
    }

    public static function journalMatches(): string
    {
        return '$(printf -- ' . escapeshellarg('-u %s ') . ' $units)';
    }

    public static function servicesListed(): string
    {
        return self::matching(Service::USER_PREFIX . '*');
    }

    public static function serviceEvents(): string
    {
        return self::journalMatches() . ' _PID=1';
    }

    public static function enginesListed(): string
    {
        return self::matching('postgresql*', 'mysql*', 'mariadb*', 'coresmith-redis-*', 'redis-server*');
    }

    private static function matching(string ...$units): string
    {
        return 'units=$(systemctl list-units ' . implode(' ', array_map(escapeshellarg(...), $units)) . " --all --plain --no-legend 2>/dev/null | awk '{print \$1}') && [ -n \"\$units\" ]";
    }
}
