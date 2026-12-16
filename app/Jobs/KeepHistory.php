<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DatabaseType;
use App\Models\DatabaseEngine;
use App\Models\DatabaseHistory;
use App\Models\ManagedDatabase;
use App\Services\Database\History\DatabaseHistories;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;

final class KeepHistory implements ShouldQueue
{
    use Queueable;

    public const CONNECT_SECONDS = 15;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 1200;

    public function __construct(public readonly DatabaseHistory $history)
    {
        $this->onQueue('server-tasks');
    }

    public static function turn(DatabaseHistory $history): WithoutOverlapping
    {
        return (new WithoutOverlapping("database-history:{$history->server_id}"))->shared()->expireAfter(1260);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [self::turn($this->history)->dontRelease()];
    }

    public function handle(SSHConnectionManager $connections, DatabaseHistories $histories): void
    {
        $history = $this->history->fresh('server');

        if ($history === null || $history->state !== DatabaseHistory::ON || $history->server === null || DatabaseEngine::of($history->server, DatabaseType::Postgresql)->upgrading()) {
            return;
        }

        if (ManagedDatabase::query()->where('server_id', $history->server_id)->where('type', DatabaseType::Postgresql)->where('is_external', false)->doesntExist()) {
            $history->forceFill(['state' => DatabaseHistory::STOPPING])->save();
            EndHistory::dispatch($history);

            return;
        }

        $connection = $connections->brief($history->server, self::CONNECT_SECONDS);

        try {
            $histories->check($connection, $history);
        } catch (RuntimeException) {
            return;
        } finally {
            $connection->disconnect();
        }
    }
}
