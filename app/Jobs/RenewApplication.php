<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Events\FleetChanged;
use App\Exceptions\SettingsTurnedDown;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Services\Deployment\AppRestart;
use App\Services\Deployment\AppSettings;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class RenewApplication implements ShouldQueue
{
    use Queueable;

    public const PATIENCE_SECONDS = 600;

    public const WAIT_SECONDS = 15;

    private const LOCK_SECONDS = 660;

    private const WAITS_HOURS = 2;

    private const UNSAID = 'The restart stopped before it finished.';

    private const WAITED = 'A deploy took so long that Coresmith stopped waiting for it.';

    public bool $deleteWhenMissingModels = true;

    public bool $failOnTimeout = true;

    public int $maxExceptions = 1;

    public int $timeout = 600;

    public readonly string $token;

    /**
     * @param  list<string>|null  $names
     */
    public function __construct(public readonly Application $application, public readonly ?array $names = null, public readonly ?ManagedDatabase $left = null)
    {
        $this->token = Str::random(24);
        $this->onQueue('deployments');
    }

    public static function underWay(Application $application): bool
    {
        return Cache::has(self::mark($application));
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(self::WAITS_HOURS);
    }

    public function handle(AppRestart $restart): void
    {
        $lock = $this->lock();

        if (!$lock->get()) {
            Application::query()->whereKey($this->application->getKey())->update(['renewing_at' => now()]);
            $this->release(self::WAIT_SECONDS);

            return;
        }

        $this->under($lock, $restart);
    }

    public function runNow(): void
    {
        $lock = $this->lock();

        try {
            $lock->block(self::PATIENCE_SECONDS);
            $this->under($lock, app(AppRestart::class));
        } catch (Throwable $e) {
            $this->failed($e);

            throw $e;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $held = Cache::get(self::mark($this->application));

        if (is_array($held) && ($held['token'] ?? null) === $this->token) {
            Cache::forget(self::mark($this->application));
            Cache::restoreLock($this->key(), (string) $held['owner'])->release();
            app(AppSettings::class)->doubt($this->application);
        }

        $error = match (true) {
            $exception instanceof TimeoutExceededException => self::UNSAID,
            $exception instanceof MaxAttemptsExceededException => self::WAITED,
            $exception instanceof RuntimeException && $exception->getMessage() !== '' => Str::limit($exception->getMessage(), 490),
            default => self::UNSAID,
        };

        Application::query()->whereKey($this->application->getKey())->update(['renewing_at' => null, 'settings_error' => $error]);
        activity()->performedOn($this->application)->withProperties(['error' => $error, 'kept' => $exception instanceof SettingsTurnedDown && $exception->kept])->log('application_not_renewed');
        FleetChanged::forApplication($this->application);
    }

    private function under(Lock $lock, AppRestart $restart): void
    {
        Cache::put(self::mark($this->application), ['token' => $this->token, 'owner' => $lock->owner()], self::LOCK_SECONDS);

        try {
            $restart->with($this->application, $this->names, $this->left);
        } finally {
            Cache::forget(self::mark($this->application));
            $lock->release();
            FleetChanged::forApplication($this->application);
        }
    }

    private function lock(): Lock
    {
        return Cache::lock($this->key(), self::LOCK_SECONDS);
    }

    private function key(): string
    {
        return 'deploy:' . $this->application->getKey();
    }

    private static function mark(Application $application): string
    {
        return 'renewing:' . $application->getKey();
    }
}
