<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

enum AiTask: string
{
    case ExplainDeploy = 'explain_deploy';
    case ExplainErrors = 'explain_errors';
    case SuggestSetup = 'suggest_setup';
    case WriteCron = 'write_cron';

    public function tier(): AiTier
    {
        return $this === self::WriteCron ? AiTier::Small : AiTier::Standard;
    }

    public function maxOutputTokens(): int
    {
        return match ($this) {
            self::ExplainDeploy => 2000,
            self::ExplainErrors => 2500,
            self::SuggestSetup => 1500,
            self::WriteCron => 200,
        };
    }
}
