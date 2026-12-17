<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Jobs\RenewApplication;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\User;
use App\Services\Links\ServerLinks;
use Illuminate\Support\Collection;

final readonly class DatabaseHandOver
{
    public function __construct(private DatabaseConnections $connections, private ServerLinks $links) {}

    public function source(ManagedDatabase $database): ?ManagedDatabase
    {
        $restore = (array) $database->restore;
        $of = ($restore['state'] ?? null) === 'done' ? ($restore['of'] ?? null) : null;

        return is_string($of) ? ManagedDatabase::query()->where('team_id', $database->team_id)->with('server')->find($of) : null;
    }

    /**
     * @return Collection<int, Application>
     */
    public function apps(User $user, ManagedDatabase $database): Collection
    {
        return collect($this->source($database)?->applications()->with('server')->orderBy('name')->get())
            ->filter(fn(Application $application): bool => $user->can('manageEnvironment', $application))
            ->values();
    }

    public function refusal(User $user, ManagedDatabase $database): ?string
    {
        return $this->apps($user, $database)
            ->map(fn(Application $application): ?string => $application->server === null ? null : $this->links->refusal($user, $database->server, $application->server))
            ->filter()->first();
    }

    /**
     * @return Collection<int, Application>
     */
    public function move(User $user, ManagedDatabase $database): Collection
    {
        $source = $this->source($database);

        return $source === null ? collect() : $this->apps($user, $database)->each(function (Application $application) use ($source, $database): void {
            $this->connections->disconnect($application, $source);
            $this->connections->connect($application, $database);
            $application->current_release === null || RenewApplication::dispatch($application);
        });
    }
}
