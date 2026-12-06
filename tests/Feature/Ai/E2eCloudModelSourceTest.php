<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\AiTask;
use App\Enums\Plan;
use App\Models\Team;
use App\Services\Ai\E2eCloudModelSource;
use Tests\Support\CloudBilling;

beforeEach(function () {
    CloudBilling::enable();
});

test('the browser tests on Coresmith Cloud see AI help as not in a starter plan and unavailable otherwise', function () {
    $source = app(E2eCloudModelSource::class);

    expect($source->status(Team::factory()->subscribed(Plan::Starter)->owned()->create())->off)->toBe(AiOffReason::NotInPlan)
        ->and($source->status(Team::factory()->subscribed(Plan::Pro)->owned()->create())->off)->toBe(AiOffReason::Unavailable)
        ->and($source->status(Team::factory()->trialEnded()->owned()->create())->off)->toBe(AiOffReason::Unavailable)
        ->and($source->choose(Team::factory()->subscribed(Plan::Starter)->owned()->create(), AiTask::ExplainDeploy, 100))->toBe([]);
});
