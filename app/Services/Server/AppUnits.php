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
        return 'units=$(systemctl list-units ' . escapeshellarg('coresmith-app-*') . ' ' . escapeshellarg(Service::USER_PREFIX . '*') . " --all --plain --no-legend 2>/dev/null | awk '{print \$1}') && [ -n \"\$units\" ]";
    }

    public static function journalMatches(): string
    {
        return '$(printf -- ' . escapeshellarg('-u %s ') . ' $units)';
    }
}
