<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;

final class LiveConnections
{
    public function close(User $user): void
    {
        $this->closeIds([(string) $user->getKey()]);
    }

    /**
     * @param  iterable<string>  $ids
     */
    public function closeIds(iterable $ids): void
    {
        foreach ($ids as $id) {
            DB::afterCommit(fn() => defer(fn() => $this->terminate($id), "live-connections:{$id}")->always());
        }
    }

    private function terminate(string $id): void
    {
        if (!Realtime::available()) {
            return;
        }

        $broadcaster = rescue(fn() => Broadcast::connection(), null, report: false);

        if ($broadcaster instanceof PusherBroadcaster) {
            rescue(fn() => $broadcaster->getPusher()->terminateUserConnections($id), report: false);
        }
    }
}
