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
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class AppPause
{
    private const HELD_HOURS = 6;

    /** @var list<Application> */
    private array $stopped = [];

    /** @var list<Application> */
    private array $held = [];

    /**
     * @param  list<Application>  $applications
     * @param  list<Application>  $resting
     */
    private function __construct(private readonly array $applications, private readonly array $resting) {}

    /**
     * @param  list<string>  $ids
     * @param  list<string>  $databases
     */
    public static function of(?string $server, array $ids, array $databases = []): self
    {
        return new self(
            Application::query()
                ->near((string) $server)
                ->whereIn('id', $ids)
                ->where('power_state', PowerState::Active->value)
                ->whereNotNull('current_release')
                ->orderBy('name')
                ->orderBy('id')
                ->get()
                ->all(),
            $databases === [] ? [] : Application::query()
                ->where('power_state', PowerState::Sleeping->value)
                ->whereNotNull('current_release')
                ->whereHas('databases', fn(Builder $database): Builder => $database->whereKey($databases))
                ->orderBy('name')
                ->orderBy('id')
                ->get()
                ->all(),
        );
    }

    public static function holds(Application $application): bool
    {
        return Cache::has(self::mark($application));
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
        foreach ($this->resting as $application) {
            try {
                Cache::put(self::mark($application), true, now()->addHours(self::HELD_HOURS));
                $this->held[] = $application;
                $this->on($application, fn(ProcessManager $processes, SSHConnection $connection) => $processes->hold($connection, $application));
            } catch (Throwable $e) {
                throw AppWouldNotStop::because($application, $e);
            }
        }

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

    public function release(): void
    {
        foreach ($this->held as $application) {
            rescue(fn() => $this->on($application, fn(ProcessManager $processes, SSHConnection $connection) => $processes->rest($connection, $application->fresh() ?? $application)));
            Cache::forget(self::mark($application));
        }

        $this->held = [];
    }

    private function on(Application $application, Closure $work): void
    {
        $connections = app(SSHConnectionManager::class);

        try {
            $work(app(ProcessManager::class), $connections->for($application->server));
        } finally {
            $connections->disconnect($application->server);
        }
    }

    private static function mark(Application $application): string
    {
        return 'app-held:' . $application->getKey();
    }
}
