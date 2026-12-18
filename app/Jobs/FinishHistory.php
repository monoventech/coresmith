<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DatabaseHistory;
use App\Models\Server;
use App\Services\Database\History\DatabaseHistories;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

final class FinishHistory implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 20;

    public int $timeout = 900;

    /**
     * @param  array{line: string, bucket: string, folder: string}  $ended
     */
    public function __construct(public readonly DatabaseHistory $history, public readonly Server $server, public readonly array $ended)
    {
        $this->onQueue('server-tasks');
    }

    public function handle(SSHConnectionManager $connections, DatabaseHistories $histories): void
    {
        $connection = $connections->brief($this->server, KeepHistory::CONNECT_SECONDS);

        try {
            if (!$histories->finish($connection, $this->history, $this->ended) && $this->attempts() < $this->tries) {
                $this->release(30);
            }
        } catch (RuntimeException) {
            return;
        } finally {
            $connection->disconnect();
        }
    }
}
