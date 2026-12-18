<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Exceptions;

use App\Services\Database\TestCopies\HiddenColumn;
use RuntimeException;

final class HidingRefused extends RuntimeException
{
    public function __construct(public readonly ?string $table, public readonly string $reason, public readonly ?string $missing = null)
    {
        parent::__construct($missing === null ? trim("{$table}: {$reason}", ': ') : "{$missing} is missing");
    }

    public static function missing(HiddenColumn $hide): self
    {
        return new self($hide->table, '', $hide->label());
    }
}
