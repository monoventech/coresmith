<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database;

use App\Enums\PowerState;
use App\Exceptions\AppWouldNotStop;
use App\Jobs\StartApplication;
use App\Jobs\StopApplication;
use App\Jobs\SyncApplicationRoute;
use App\Models\Application;
use Throwable;

final class AppPause
{
    /** @var list<Application> */
    private array $stopped = [];

    /**
     * @param  list<Application>  $applications
     */
    private function __construct(private readonly array $applications) {}

    /**
     * @param  list<string>  $ids
     */
    public static function of(?string $server, array $ids): self
    {
        return new self(Application::query()
            ->near((string) $server)
            ->whereIn('id', $ids)
            ->where('power_state', PowerState::Active->value)
            ->whereNotNull('current_release')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->all());
    }

    public function isEmpty(): bool
    {
        return $this->applications === [];
    }

    public function holdsAny(): bool
    {
        return $this->stopped !== [];
    }

    public function stop(): void
    {
        foreach ($this->applications as $application) {
            try {
                app()->call([new StopApplication($application), 'handle']);
                $this->stopped[] = $application;
                app()->call([new SyncApplicationRoute($application->fresh() ?? $application), 'handle']);
            } catch (Throwable $e) {
                throw AppWouldNotStop::because($application, $e);
            }
        }
    }

    public function start(): bool
    {
        $started = array_map(fn(Application $application): bool => rescue(function () use ($application): bool {
            app()->call([new StartApplication($application), 'handle']);
            app()->call([new SyncApplicationRoute($application->fresh() ?? $application), 'handle']);

            return true;
        }, false), $this->stopped);
        $this->stopped = [];

        return !in_array(false, $started, true);
    }
}
