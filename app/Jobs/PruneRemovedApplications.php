<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Server;
use App\Services\Caddy\StaleSites;
use App\Services\Deployment\RemovedApplicationFolders;
use App\Services\Moves\Servers\CaddyCertificates;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Sleep;
use phpseclib3\Exception\ConnectionClosedException;

final class PruneRemovedApplications implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 300;

    public const RETRY_SECONDS = 5;

    public function __construct(public readonly Server $server)
    {
        $this->onQueue('default');
    }

    public function handle(SSHConnectionManager $connections, RemovedApplicationFolders $folders, StaleSites $stale, CaddyCertificates $certificates): void
    {
        if ($folders->due($this->server)->isEmpty()) {
            return;
        }

        $connection = $connections->for($this->server);

        try {
            $hosts = rescue(fn(): array => $stale->clear($connection), [], report: true);

            if ($hosts !== []) {
                rescue(fn(): array => $certificates->forget($connection, $hosts), [], report: true);
            }

            $this->clear($folders, $connection);
        } finally {
            $connections->disconnect($this->server);
        }
    }

    private function clear(RemovedApplicationFolders $folders, SSHConnection $connection): void
    {
        try {
            $folders->clear($connection, $this->server);
        } catch (ConnectionClosedException) {
            $connection->disconnect();
            Sleep::for(self::RETRY_SECONDS)->seconds();
            $folders->clear($connection, $this->server);
        }
    }
}
