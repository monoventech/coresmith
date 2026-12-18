<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Git\GitHub;

use App\Models\GitHubApp;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Services\Git\TokenRevocations;
use Illuminate\Database\Eloquent\Builder;

final class OwnGitHub
{
    public function __construct(private readonly TokenRevocations $revocations) {}

    public function remove(string $userId, ?Team $team = null): void
    {
        $theirs = fn(Builder $query): Builder => $query
            ->where('user_id', $userId)
            ->when($team !== null, fn(Builder $query): Builder => $query->where('team_id', $team?->getKey()));

        $this->revocations->afterCommit(SourceProvider::query()->tap($theirs)->get()->all());

        foreach (SourceProvider::withTrashed()->tap($theirs)->get() as $connection) {
            $connection->trashed() ? $connection->forgetTokens() : $connection->disconnect();
        }

        GitHubApp::query()->tap($theirs)->delete();
    }
}
