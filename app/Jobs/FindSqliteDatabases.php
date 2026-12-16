<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ApplicationType;
use App\Enums\ServerStatus;
use App\Models\Application;
use App\Models\Server;
use App\Services\Database\SqliteBackups;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

final class FindSqliteDatabases implements ShouldQueue
{
    use Queueable;

    public const APPS_AT_ONCE = 50;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly Server $server, public readonly ?string $application = null)
    {
        $this->onQueue('server-tasks');
    }

    /**
     * @param  Builder<Application>  $applications
     * @return Builder<Application>
     */
    public static function deployed(Builder $applications): Builder
    {
        return $applications->where('type', '!=', ApplicationType::Static->value)->whereNotNull('current_release')->whereNotNull('system_user');
    }

    public function handle(SSHConnectionManager $connections, SqliteBackups $sqlite): void
    {
        if ($this->server->fresh()?->status !== ServerStatus::Active) {
            return;
        }

        try {
            self::deployed(Application::query())
                ->where('server_id', $this->server->getKey())
                ->when($this->application !== null, fn(Builder $query) => $query->whereKey($this->application))
                ->chunkById(self::APPS_AT_ONCE, function ($applications) use ($connections, $sqlite): void {
                    $found = $sqlite->find($connections->for($this->server), $applications);

                    foreach ($applications as $application) {
                        $sqlite->keep($application, $found[strtolower((string) $application->getKey())] ?? []);
                    }
                });
        } finally {
            $connections->disconnect($this->server);
        }
    }
}
