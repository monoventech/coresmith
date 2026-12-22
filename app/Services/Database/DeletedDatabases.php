<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use Carbon\CarbonInterface;

final class DeletedDatabases
{
    public const KEEP_DAYS = 7;

    public function keep(ManagedDatabase $database, CarbonInterface $before): void
    {
        if (!in_array($database->type, [DatabaseType::Postgresql, DatabaseType::Mysql], true)) {
            return;
        }

        $database->forceFill(['dropped_at' => $before, 'backups_kept_until' => now()->addDays(self::KEEP_DAYS)])->saveQuietly();
    }

    public function open(ManagedDatabase $database): bool
    {
        return $database->trashed() && $database->backups_kept_until?->isFuture() === true;
    }
}
