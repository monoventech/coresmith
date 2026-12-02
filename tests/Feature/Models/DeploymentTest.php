<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Models\Application;
use App\Models\Deployment;

test('newest first puts the later of two deploys made in the same second first', function () {
    $application = Application::factory()->create();
    $second = now()->startOfSecond();
    $earlier = Deployment::factory()->for($application)->create(['created_at' => $second]);
    $later = Deployment::factory()->for($application)->create(['created_at' => $second]);

    expect($application->deployments()->newestFirst()->pluck('id')->all())->toBe([$later->id, $earlier->id]);
});
