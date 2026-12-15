<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\ManagedDatabase;
use RuntimeException;

final class BackupServerBusy extends RuntimeException
{
    public static function on(ManagedDatabase $database): self
    {
        return new self("Another backup on {$database->server?->name} was still running, so Coresmith skipped this one of {$database->name}. The next one runs on schedule, or back up now.");
    }
}
