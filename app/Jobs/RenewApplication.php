<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Events\FleetChanged;
use App\Exceptions\SettingsTurnedDown;
use App\Models\Application;
use App\Models\ServerLink;
use App\Services\Deployment\AppSettings;
use App\Services\Deployment\AppShell;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Deployment\LiveAnswer;
use App\Services\Deployment\LiveCheck;
use App\Services\Deployment\LogSanitizer;
use App\Services\Deployment\ReleasePaths;
use App\Services\Links\ServerLinks;
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;
use App\Stacks\Php;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class RenewApplication implements ShouldQueue
{
    use Queueable;

    public const PATIENCE_SECONDS = 600;

    private const STARTS_WITHIN_SECONDS = 60;

    private const ASK_AGAIN_SECONDS = 5;

    private const STARTING = [502, 503, 504];

    private const UNSAID = 'The restart stopped before it finished.';

    private const KEPT = ' It runs with its older settings again.';

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly Application $application, public readonly bool $fallBack = false)
    {
        $this->onQueue('deployments');
    }

    public function runNow(): void
    {
        try {
            app()->call([$this, 'handle'], ['connections' => new SSHConnectionManager]);
        } catch (Throwable $e) {
            $this->failed($e);

            throw $e;
        }
    }

    public function handle(SSHConnectionManager $connections, ServerLinks $links, EnvironmentFile $environment, ProcessManager $processes, AppShell $shell, LiveCheck $live, AppSettings $settings): void
    {
        $lock = Cache::lock('deploy:' . $this->application->getKey(), $this->timeout);
        $lock->block(self::PATIENCE_SECONDS);
        $application = $this->application->refresh();
        $written = ['settings_at' => now(), 'settings_hash' => $settings->fingerprint($application)];

        try {
            if ($application->current_release === null || $application->server === null) {
                $application->forceFill(['renewing_at' => null])->save();

                return;
            }

            foreach ($links->needed($application)->where('state', '!=', ServerLink::LINKED) as $link) {
                $unlinked = $links->join($link);
                $unlinked === null || throw new RuntimeException($unlinked);
            }

            $connection = $connections->for($application->server);
            $runs = !AppSettings::idle($application);
            $restart = function () use ($connection, $application, $processes, $shell, $runs): void {
                $this->recache($connection, $application, $shell);
                $runs && $processes->refresh($connection, $application, restart: true);
            };
            $file = escapeshellarg((new ReleasePaths($application))->envFile());
            $older = escapeshellarg((new ReleasePaths($application))->envFile() . '.before');
            $answered = $this->fallBack && $runs ? $live->ask($connection, $application) : null;
            $this->fallBack && $connection->execute("cp -p {$file} {$older}", sudo: true)->throw();

            try {
                $environment->write($connection, $application);
                $restart();
                $runs && $processes->verifyStarted($connection, $application);
                $this->expectAnswer($connection, $application, $live, $answered);
            } catch (RuntimeException $e) {
                if (!$this->fallBack) {
                    throw $e;
                }

                $connection->execute("mv -f {$older} {$file}", sudo: true)->throw();
                $restart();

                throw SettingsTurnedDown::because($e);
            }

            $this->fallBack && $connection->execute("rm -f {$older}", sudo: true);
            $application->forceFill([...$written, 'renewing_at' => null, 'settings_error' => null])->save();
            activity()->performedOn($application)->log('application_renewed');
            KeepPool::after($application);
        } finally {
            $lock->release();
            $application->server === null || $connections->disconnect($application->server);
            FleetChanged::forApplication($application);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $said = $exception instanceof RuntimeException ? app(LogSanitizer::class)->sanitize($exception->getMessage(), $this->application) : '';
        $kept = $exception instanceof SettingsTurnedDown;

        Application::query()->whereKey($this->application->getKey())->update(['renewing_at' => null, 'settings_error' => Str::limit($said === '' ? self::UNSAID : $said, 440) . ($kept ? self::KEPT : '')]);
        activity()->performedOn($this->application)->withProperties(['error' => Str::limit($said, 500), 'kept' => $kept])->log('application_not_renewed');
        FleetChanged::forApplication($this->application);
    }

    private function recache(SSHConnection $connection, Application $application, AppShell $shell): void
    {
        if ($application->framework === 'laravel') {
            $paths = new ReleasePaths($application);
            $connection->execute($shell->run($application, 'test ! -f bootstrap/cache/config.php || ' . Php::LARAVEL_CACHES[0], $paths->appDirectory($paths->release((string) $application->current_release)), $application->runtimeVersions()), sudo: true)->throw();
        }
    }

    private function expectAnswer(SSHConnection $connection, Application $application, LiveCheck $live, ?LiveAnswer $before): void
    {
        if ($before === null || $before->status >= 500) {
            return;
        }

        for ($waited = 0; ($answer = $live->ask($connection, $application)) !== null && $answer->status >= 500; $waited += self::ASK_AGAIN_SECONDS) {
            if ($waited >= self::STARTS_WITHIN_SECONDS || !in_array($answer->status, self::STARTING, true)) {
                throw new RuntimeException("It answered with error {$answer->status} after the restart." . ($answer->detail === null ? '' : " It logged: {$answer->detail}"));
            }

            Sleep::for(self::ASK_AGAIN_SECONDS)->seconds();
        }
    }
}
