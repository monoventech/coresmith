<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Replica;

use Carbon\CarbonImmutable;

final readonly class TakeOver
{
    public function __construct(public ?CarbonImmutable $lastChange = null, public ?string $at = null, public ?string $reached = null) {}
}
