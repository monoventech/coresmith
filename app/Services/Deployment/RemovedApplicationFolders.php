<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Exceptions\SSHCommandFailedException;
use App\Models\Application;
use App\Models\Server;
use App\Models\SqliteDatabase;
use App\Services\Database\SqliteBackups;
use App\Services\Moves\Servers\CaddyCertificates;
use App\Services\Php\PhpLimits;
use App\Services\Process\FpmPoolBuilder;
use App\Services\Process\LogRotateBuilder;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final class RemovedApplicationFolders
{
    public const KEEP_DAYS = 7;

    public function __construct(private readonly CaddyCertificates $certificates, private readonly SqliteBackups $sqlite) {}

    /**
     * @return Collection<int, Application>
     */
    public function due(Server $server): Collection
    {
        return $this->pick(Application::withTrashed()->where('server_id', $server->getKey())->orderBy('deleted_at')->orderBy('id')->get());
    }

    /**
     * @param  Collection<int, Application>  $applications
     * @return Collection<int, Application>
     */
    public function pick(Collection $applications): Collection
    {
        $cutoff = now()->subDays(self::KEEP_DAYS);
        $inUse = $applications
            ->filter(fn(Application $application): bool => !$application->trashed() || !$application->deleted_at->lessThan($cutoff))
            ->pluck('slug')
            ->all();

        return $applications
            ->filter(fn(Application $application): bool => $application->trashed()
                && $application->folder_removed_at === null
                && $application->deleted_at->lessThan($cutoff)
                && !in_array($application->slug, $inUse, true))
            ->values();
    }

    public function clear(SSHConnection $connection, Server $server): int
    {
        $cleared = 0;
        $hosts = [];

        foreach ($this->due($server) as $application) {
            try {
                $connection->execute(self::command($application), sudo: true)->throw();
                $this->forgetBackups($connection, $application);
            } catch (InvalidArgumentException | SSHCommandFailedException $failure) {
                report($failure);

                continue;
            }

            $application->forceFill(['folder_removed_at' => now()])->saveQuietly();
            $hosts = [...$hosts, ...$application->allDomains()];
            $cleared++;
        }

        if ($hosts !== []) {
            rescue(fn(): array => $this->certificates->forget($connection, $hosts), [], report: true);
        }

        if ($cleared > 0) {
            activity()->performedOn($server)->withProperties(['apps' => $cleared])->log('removed_apps_cleared');
        }

        return $cleared;
    }

    private function forgetBackups(SSHConnection $connection, Application $application): void
    {
        $database = SqliteDatabase::query()->where('application_id', $application->getKey())->first();

        if ($database !== null) {
            $this->sqlite->remove($connection, $database);
            $database->forceDelete();
        }
    }

    public static function command(Application $application): string
    {
        $slug = SafeName::assertSlug($application->slug);
        $paths = new ReleasePaths($application);
        $folders = self::units($slug) . ' && rm -rf ' . implode(' ', array_map(escapeshellarg(...), [
            $paths->base(),
            CrontabBuilder::RECORDS . '/' . $slug,
            $paths->envFile(),
            $paths->encoreConfig(),
            app(FpmPoolBuilder::class)->poolPath($application),
            PhpLimits::directory($application),
            app(LogRotateBuilder::class)->path($application),
        ]));

        if ($application->system_user === null) {
            return $folders;
        }

        $user = escapeshellarg(SafeName::assertSystemUser($application->system_user));

        return "{$folders} && if id -u {$user} >/dev/null 2>&1; then pkill -KILL -u {$user}; userdel {$user}; fi && rm -rf " . escapeshellarg(AppAccount::home($application));
    }

    public static function units(string $slug): string
    {
        $prefix = 'coresmith-app-' . SafeName::assertSlug($slug) . '-';

        return 'removed=; for unit in ' . escapeshellarg(SystemdUnitBuilder::UNIT_DIR . '/' . $prefix) . '*.service; do '
            . '[ -e "$unit" ] || continue; name=${unit##*/}; process=${name#' . $prefix . '}; process=${process%.service}; '
            . 'case $process in ""|*[!a-z0-9]*) continue ;; esac; '
            . 'systemctl disable --now "$name" >/dev/null 2>&1 || true; rm -f "$unit" && removed="$removed $name"; done; '
            . 'if [ -n "$removed" ]; then systemctl daemon-reload; for name in $removed; do systemctl reset-failed "$name" >/dev/null 2>&1 || true; done; fi';
    }
}
