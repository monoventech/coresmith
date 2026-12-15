<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseManager;
use RuntimeException;

final class RestoreWouldFillDisk extends RuntimeException
{
    public static function on(ManagedDatabase $database): self
    {
        return new self("There isn't room on {$database->server?->name} for {$database->name}: it would fill the disk past " . DatabaseManager::DISK_LIMIT_PERCENT . "%. Delete {$database->name}, free some space, then restore the backup again.");
    }
}
