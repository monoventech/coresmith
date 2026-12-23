<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Models\DatabaseHistory;
use App\Models\ManagedDatabase;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;

final class RestoreSources
{
    public static function server(Server $server): ?string
    {
        $made = self::made(ManagedDatabase::withTrashed()->where('server_id', $server->getKey()));

        return $made === null ? null : "Coresmith is still making {$made->name}" . self::on($made, $server) . " from what {$server->name} kept. Try again once that's done.";
    }

    public static function database(ManagedDatabase $database): ?string
    {
        $made = self::making($database);

        return $made === null ? null : "Coresmith is still making {$made->name} from {$database->name}. Delete {$database->name} once that's done.";
    }

    public static function making(ManagedDatabase $database): ?ManagedDatabase
    {
        return self::made(ManagedDatabase::withTrashed()->whereKey($database->getKey()));
    }

    public static function history(DatabaseHistory $history): ?string
    {
        $made = self::made(ManagedDatabase::withTrashed()->where('server_id', $history->server_id)->where('type', $history->type), back: true);

        return $made === null ? null : "Coresmith is still making {$made->name} from the changes it kept. Turn this off once that's done.";
    }

    /**
     * @param  Builder<ManagedDatabase>  $sources
     */
    private static function made(Builder $sources, bool $back = false): ?ManagedDatabase
    {
        return ManagedDatabase::query()
            ->where('restore->state', 'running')
            ->when($back, fn(Builder $query) => $query->where('restore->back', true))
            ->whereIn('restore->of', $sources->pluck('id'))
            ->with('server')->orderBy('name')->first();
    }

    private static function on(ManagedDatabase $made, Server $server): string
    {
        return $made->server === null || $made->server->is($server) ? '' : " on {$made->server->name}";
    }
}
