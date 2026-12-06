<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\Plan;
use Illuminate\Container\Attributes\Bind;

#[Bind(NoPlanAnswers::class)]
interface PlanAnswers
{
    public function monthly(Plan $plan): ?int;
}
