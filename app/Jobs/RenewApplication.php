<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PowerState;
use App\Events\FleetChanged;
use App\Exceptions\ProcessDidNotStart;
use App\Models\Application;
use App\Models\ServerLink;
use App\Services\Deployment\AppShell;
use App\Services\Deployment\EnvironmentFile;
use App\Services\Deployment\LogSanitizer;
use App\Services\Deployment\ReleasePaths;
use App\Services\Links\ServerLinks;
use App\Services\Process\ProcessManager;
use App\Services\SSH\SSHConnectionManager;
use App\Stacks\Php;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class RenewApplication implements ShouldQueue
{
    use Queueable;

    public const PATIENCE_SECONDS = 600;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly Application $application)
    {
        $this->onQueue('deployments');
    }

    public function handle(SSHConnectionManager $connections, ServerLinks $links, EnvironmentFile $environment, ProcessManager $processes, AppShell $shell): void
    {
        $lock = Cache::lock('deploy:' . $this->application->getKey(), $this->timeout);
        $lock->block(self::PATIENCE_SECONDS);
        $application = $this->application->refresh();

        try {
            if ($application->current_release === null || $application->server === null) {
                return;
            }

            foreach ($links->needed($application)->where('state', '!=', ServerLink::LINKED) as $link) {
                $unlinked = $links->join($link);
                $unlinked === null || throw new RuntimeException($unlinked);
            }

            $connection = $connections->for($application->server);
            $environment->write($connection, $application);

            if ($application->framework === 'laravel') {
                $directory = (new ReleasePaths($application))->appDirectory((new ReleasePaths($application))->release((string) $application->current_release));
                $connection->execute($shell->run($application, 'test ! -f bootstrap/cache/config.php || ' . Php::LARAVEL_CACHES[0], $directory, $application->runtimeVersions()), sudo: true)->throw();
            }

            if (!in_array($application->power_state, [PowerState::Stopped, PowerState::Sleeping], true)) {
                $processes->refresh($connection, $application, restart: true);
                $processes->verifyStarted($connection, $application);
            }

            $application->forceFill(['settings_at' => now()])->save();
            activity()->performedOn($application)->log('application_renewed');
        } finally {
            $lock->release();
            $application->server === null || $connections->disconnect($application->server);
            FleetChanged::forApplication($application);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $said = $exception instanceof ProcessDidNotStart || $exception instanceof RuntimeException ? app(LogSanitizer::class)->sanitize($exception->getMessage(), $this->application) : '';

        activity()->performedOn($this->application)->withProperties(['error' => Str::limit($said, 500)])->log('application_not_renewed');
        FleetChanged::forApplication($this->application);
    }
}
