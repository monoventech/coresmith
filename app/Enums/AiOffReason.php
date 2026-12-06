<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum AiOffReason: string
{
    case NotSetUp = 'not_set_up';
    case TurnedOff = 'turned_off';
    case KeyRefused = 'key_refused';
    case ReadOnly = 'read_only';
    case NotInPlan = 'not_in_plan';
    case AllowanceUsed = 'allowance_used';
    case Paused = 'paused';
    case Unavailable = 'unavailable';
}
