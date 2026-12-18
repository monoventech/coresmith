<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiOffReason;
use App\Enums\AiTask;
use App\Models\Team;

final class NoCoresmithAi implements ModelSource
{
    public function status(Team $team): AiStatus
    {
        return AiStatus::off(AiOffReason::Unavailable);
    }

    public function choose(Team $team, AiTask $task, int $inputTokens, array $avoid = []): array
    {
        return [];
    }

    public function refused(ModelChoice $choice): void {}
}
