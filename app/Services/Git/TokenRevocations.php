<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Git;

use App\Exceptions\GitProviderException;
use App\Models\SourceProvider;
use App\Services\Git\Contracts\GitProvider;
use Illuminate\Support\Facades\DB;
use Throwable;

final class TokenRevocations
{
    public function __construct(private readonly GitProviderFactory $git) {}

    /**
     * @param  list<SourceProvider>  $connections
     */
    public function afterCommit(array $connections): void
    {
        $clients = $this->clients($connections);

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
                report_if(app()->hasDebugModeEnabled(), new GitProviderException('Revoking a removed Git token failed; the stored copy was still deleted.'));
            }
        }
    }
}
