<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\Ability;
use App\Enums\DatabaseType;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Pagination\LengthAwarePaginator;

final class DeletedDatabases
{
    public const KEEP_DAYS = 7;

    public const PER_PAGE = 10;

    public function keep(ManagedDatabase $database, CarbonInterface $before): void
    {
        if (!in_array($database->type, [DatabaseType::Postgresql, DatabaseType::Mysql], true)) {
            return;
        }

        $database->forceFill(['dropped_at' => $before, 'backups_kept_until' => now()->addDays(self::KEEP_DAYS)])->saveQuietly();
    }

    public function open(ManagedDatabase $database): bool
    {
        return $database->trashed() && $database->backups_kept_until?->isFuture() === true;
    }

    /**
     * @return LengthAwarePaginator<int, ManagedDatabase>
     */
    public function listed(User $user, Server $server, int $page, string $path): LengthAwarePaginator
    {
        $team = $server->team;
        $rows = $team === null || !$user->hasTeamAbility($team, Ability::CreateDatabase) ? collect() : ManagedDatabase::onlyTrashed()
            ->where('server_id', $server->getKey())
            ->where('backups_kept_until', '>', now())
            ->with('team')
            ->orderByDesc('deleted_at')->orderByDesc('id')
            ->get()
            ->filter(fn(ManagedDatabase $database): bool => $user->can('restore', $database))
            ->values();
        $current = min(max(1, $page), max(1, (int) ceil($rows->count() / self::PER_PAGE)));

        return (new LengthAwarePaginator($rows->forPage($current, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $current, ['path' => $path, 'pageName' => 'deleted_page']))
            ->withQueryString()
            ->fragment('deleted');
    }
}
