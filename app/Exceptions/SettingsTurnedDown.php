<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class SettingsTurnedDown extends RuntimeException
{
    public function __construct(public readonly string $reason, string $now, public readonly bool $kept = false, public readonly bool $lost = false)
    {
        parent::__construct("{$reason} {$now}");
    }
}
