<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Application;
use App\Services\Deployment\EncoreServices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RefreshEncoreCallers implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Application $target) {}

    public function handle(EncoreServices $services): void
    {
        foreach ($services->callers($this->target) as $caller) {
            RefreshEncoreConfig::dispatch($caller);
        }
    }
}
