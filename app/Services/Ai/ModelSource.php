<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiTask;
use App\Models\Team;
use Illuminate\Container\Attributes\Bind;

#[Bind(TeamModelSource::class)]
#[Bind(E2eCloudModelSource::class, environments: 'e2e-cloud')]
interface ModelSource
{
    public function status(Team $team): AiStatus;

    /**
     * @param  list<string>  $avoid
     * @return list<ModelChoice>
     */
    public function choose(Team $team, AiTask $task, int $inputTokens, array $avoid = []): array;

    public function refused(ModelChoice $choice): void;
}
