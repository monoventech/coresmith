<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Enums;

use App\Services\Ai\Tasks\AiTaskHandler;
use App\Services\Ai\Tasks\ExplainDeployTask;
use App\Services\Ai\Tasks\ExplainErrorsTask;
use App\Services\Ai\Tasks\ExplainQueryTask;
use App\Services\Ai\Tasks\ReviewDeployScriptTask;
use App\Services\Ai\Tasks\SuggestSetupTask;
use App\Services\Ai\Tasks\WriteCronTask;
use App\Services\Ai\Tasks\WriteQueryTask;

enum AiTask: string
{
    case ExplainDeploy = 'explain_deploy';
    case ExplainErrors = 'explain_errors';
    case SuggestSetup = 'suggest_setup';
    case WriteCron = 'write_cron';
    case ReviewDeployScript = 'review_deploy_script';
    case ExplainQuery = 'explain_query';
    case WriteQuery = 'write_query';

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
            self::ReviewDeployScript => 5000,
            self::ExplainQuery => 1500,
            self::WriteQuery => 3000,
        };
    }

    public function handler(): AiTaskHandler
    {
        return app(match ($this) {
            self::ExplainDeploy => ExplainDeployTask::class,
            self::ExplainErrors => ExplainErrorsTask::class,
            self::SuggestSetup => SuggestSetupTask::class,
            self::WriteCron => WriteCronTask::class,
            self::ReviewDeployScript => ReviewDeployScriptTask::class,
            self::ExplainQuery => ExplainQueryTask::class,
            self::WriteQuery => WriteQueryTask::class,
        });
    }
}
