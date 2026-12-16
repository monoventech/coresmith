<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Exceptions\DeploymentAborted;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\ServerLink;
use App\Services\Links\LinkAddresses;
use App\Services\Links\ServerLinks;
use Closure;
use Illuminate\Support\Sleep;

final readonly class DatabaseWait
{
    public const SECONDS = 240;

    private const POLL_SECONDS = 5;

    public function __construct(private ServerLinks $links) {}

    /**
     * @param  Closure(string): void  $log
     * @param  Closure(): void  $checkpoint
     */
    public function for(Application $application, Closure $log, Closure $checkpoint): void
    {
        $this->created($application, $log, $checkpoint);
        $application->refresh();

        foreach ($this->links->needed($application)->where('state', '!=', ServerLink::LINKED) as $link) {
            $checkpoint();
            $this->linked($application, $link, $log);
        }
    }

    private function created(Application $application, Closure $log, Closure $checkpoint): void
    {
        for ($waited = 0; ($names = $this->creating($application)) !== ''; $waited += self::POLL_SECONDS) {
            if ($waited >= self::SECONDS) {
                $log("database: {$names} still is not ready, so the deploy goes ahead without waiting for it");

                return;
            }

            if ($waited === 0) {
                $log("database: waiting for {$names}, which is still being created");
            }

            $checkpoint();
            Sleep::for(self::POLL_SECONDS)->seconds();
        }
    }

    private function linked(Application $application, ServerLink $link, Closure $log): void
    {
        $names = $application->databases()->where('databases.server_id', $link->database_server_id)->orderBy('name')->pluck('name')->implode(' and ');
        $log("database: linking {$link->appServer?->name} to {$link->databaseServer?->name}, so the app can reach {$names}");
        $refused = $this->links->join($link);

        if ($refused !== null && str_contains((string) $application->env_variables, LinkAddresses::of($link->databaseServer))) {
            throw new DeploymentAborted($refused);
        }
    }

    private function creating(Application $application): string
    {
        return $application->databases()->where('status', ManagedDatabase::CREATING)->orderBy('name')->pluck('name')->implode(' and ');
    }
}
