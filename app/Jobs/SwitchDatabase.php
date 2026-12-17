<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseHandOver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SwitchDatabase implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly Application $application, public readonly ManagedDatabase $from, public readonly ManagedDatabase $to)
    {
        $this->onQueue('deployments');
    }

    public function handle(DatabaseHandOver $handOver): void
    {
        $handOver->switch($this->application, $this->from, $this->to);
    }

    public function failed(?Throwable $exception): void
    {
        app(DatabaseHandOver::class)->stopped($this->application, $this->from, $this->to, $exception);
    }
}
