<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\SqliteDatabase;
use RuntimeException;

final class NoSqliteFiles extends RuntimeException
{
    public static function on(SqliteDatabase $database): self
    {
        return new self("Coresmith found no SQLite files for {$database->application?->name} on {$database->server?->name}, so there was nothing to back up. If they should be there, restore the newest backup.");
    }
}
