<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CheckIns\CheckInWatch;
use Illuminate\Console\Command;

final class WatchCheckInsCommand extends Command
{
    protected $signature = 'coresmith:watch-check-ins';

    protected $description = 'Email about check-in links nothing has called for too long';

    public function handle(CheckInWatch $watch): int
    {
        $quiet = $watch->look();

        $this->info("{$quiet} " . ($quiet === 1 ? 'check-in' : 'check-ins') . ' went quiet.');

        return self::SUCCESS;
    }
}
