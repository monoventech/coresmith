<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Server;

use App\Models\Server;
use App\Models\ServerMetric;

final class ServerMemory
{
    public const UNKNOWN_MB = 1024;

    public static function mb(?Server $server): int
    {
        if (!$server instanceof Server) {
            return self::UNKNOWN_MB;
        }

        $measured = ServerMetric::query()->where('server_id', $server->getKey())->whereNotNull('memory_total_mb')->latest('recorded_at')->value('memory_total_mb');
        $meta = ((array) $server->meta)['memory_mb'] ?? null;

        return match (true) {
            is_numeric($measured) && (int) $measured > 0 => (int) $measured,
            is_numeric($meta) && (int) $meta > 0 => (int) $meta,
            default => self::UNKNOWN_MB,
        };
    }
}
