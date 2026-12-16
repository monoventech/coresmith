<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Database\BackupWatch;
use Illuminate\Console\Command;

final class WatchBackupsCommand extends Command
{
    protected $signature = 'coresmith:watch-backups';

    protected $description = 'Email about databases whose backups failed or stopped, and again once they work';

    public function handle(BackupWatch $watch): int
    {
        ['failed' => $failed, 'working' => $working] = $watch->look();

        $this->info("{$failed} " . ($failed === 1 ? 'database' : 'databases') . " stopped being backed up, {$working} working again.");

        return self::SUCCESS;
    }
}
