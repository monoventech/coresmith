<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiTask;
use App\Enums\DeploymentStatus;
use App\Http\Controllers\Concerns\AnswersAi;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DeploymentAiController extends Controller
{
    use AnswersAi;

    public function store(Request $request, Server $server, Application $application, Deployment $deployment): JsonResponse
    {
        $this->authorize('viewLogs', $application);

        abort_unless($application->server_id === $server->id && $deployment->application_id === $application->id, 404);
        abort_unless($deployment->status === DeploymentStatus::Failed, 422, 'Only a failed deploy can be explained.');

        return $this->askAi($request, $application->team()->firstOrFail(), AiTask::ExplainDeploy, $deployment);
    }
}
