<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum BillingInterval: string
{
    case Monthly = 'month';
    case Yearly = 'year';

    public function per(): string
    {
        return match ($this) {
            self::Monthly => 'per month',
            self::Yearly => 'per year',
        };
    }

    public function billed(): string
    {
        return match ($this) {
            self::Monthly => 'monthly',
            self::Yearly => 'yearly',
        };
    }
}
