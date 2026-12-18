<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Git\GitHub;

use App\Exceptions\GitProviderException;
use App\Models\GitHubApp;
use App\Models\SourceProvider;
use App\Models\Team;
use App\Services\Git\Contracts\GitProvider;
use App\Services\Git\GitProviderFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

final class OwnGitHub
{
    public function __construct(private readonly GitProviderFactory $git) {}

    public function remove(string $userId, ?Team $team = null): void
    {
        $theirs = fn(Builder $query): Builder => $query
            ->where('user_id', $userId)
            ->when($team !== null, fn(Builder $query): Builder => $query->where('team_id', $team?->getKey()));
        $clients = $this->clients(SourceProvider::query()->tap($theirs)->get()->all());

        foreach (SourceProvider::withTrashed()->tap($theirs)->get() as $connection) {
            $connection->trashed() ? $connection->forgetTokens() : $connection->disconnect();
        }

        GitHubApp::query()->tap($theirs)->delete();

        DB::afterCommit(fn() => defer(fn() => $this->revoke($clients))->always());
    }

    /**
     * @param  list<SourceProvider>  $connections
     * @return list<GitProvider>
     */
    private function clients(array $connections): array
    {
        $clients = [];

        foreach ($connections as $connection) {
            if (!$connection->type->usesTokens() || !$connection->connected()) {
                continue;
            }

            try {
                $clients[] = $this->git->for($connection);
            } catch (Throwable) {
                continue;
            }
        }

        return $clients;
    }

    /**
     * @param  list<GitProvider>  $clients
     */
    private function revoke(array $clients): void
    {
        foreach ($clients as $client) {
            try {
                $client->revoke();
            } catch (Throwable) {
                report_if(app()->hasDebugModeEnabled(), new GitProviderException('Revoking a removed GitHub token failed; the stored copy was still deleted.'));
            }
        }
    }
}
