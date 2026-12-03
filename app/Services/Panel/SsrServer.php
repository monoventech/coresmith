<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Exceptions\ProcessDidNotStart;
use App\Models\Application;
use App\Services\Process\ProcessManager;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\Server\PortAllocator;
use App\Services\SSH\SSHConnection;

final class SsrServer
{
    public const PRELOAD = '/usr/local/lib/coresmith/inertia-ssr-port.cjs';

    private const PROCESS = 'ssr';

    public function __construct(
        private readonly ProcessManager $processes,
        private readonly SmartToggles $toggles,
        private readonly SystemdUnitBuilder $units,
    ) {}

    public function install(SSHConnection $connection): void
    {
        $directory = escapeshellarg(dirname(self::PRELOAD));

        $connection->execute("mkdir -p {$directory} && chmod 755 {$directory}", sudo: true)->throw();
        $connection->uploadContent((string) file_get_contents(resource_path('server/inertia-ssr-port.cjs')), self::PRELOAD);
        $connection->execute('chmod 644 ' . escapeshellarg(self::PRELOAD), sudo: true)->throw();
    }

    public function unit(Application $application): ?string
    {
        $runs = collect((array) $application->processes)->contains(fn(mixed $process): bool => is_array($process) && ($process['name'] ?? null) === self::PROCESS);

        return $runs ? $this->units->unitName($application, self::PROCESS) : null;
    }

    public function confirm(SSHConnection $connection, Application $application, string $unit): bool
    {
        if ($this->answers($connection, $application, $unit)) {
            $this->toggles->started($application, SmartToggles::INERTIA_SSR);

            return true;
        }

        $this->stop($connection, $application);

        return false;
    }

    public function stop(SSHConnection $connection, Application $application): void
    {
        $this->processes->removeUnits($connection, $application, [self::PROCESS]);

        $this->toggles->failedToStart($application, SmartToggles::INERTIA_SSR, self::PROCESS, match (true) {
            $this->toggles->laravelRustSsr($application) => "The SSR server didn't start on port {$application->ssr_port}, or the app couldn't reach it there. Check that build:ssr writes " . SmartToggles::SSR_BUNDLE . ', then deploy again.',
            $this->toggles->bundledSsr($application) => "The SSR server didn't start on port {$application->ssr_port}. Check that build:ssr writes " . SmartToggles::SSR_BUNDLE . ', then deploy again.',
            default => "The SSR server did not start on port {$application->ssr_port}. It has to listen on the port in INERTIA_SSR_PORT: pass Number(process.env.INERTIA_SSR_PORT) as the port in your SSR entry, or as ssr.port to inertia() in vite.config. Then deploy again.",
        });
    }

    private function answers(SSHConnection $connection, Application $application, string $unit): bool
    {
        try {
            $this->processes->verifyStarted($connection, $application, [$unit]);
        } catch (ProcessDidNotStart) {
            return false;
        }

        $check = 'curl -fsS --max-time 2 --retry 3 --retry-delay 1 --retry-connrefused -o /dev/null ';

        if (!$connection->execute($check . escapeshellarg('http://127.0.0.1:' . $application->ssr_port . '/health'))->successful()) {
            return false;
        }

        return !$this->toggles->laravelRustSsr($application)
            || $connection->execute('runuser -u ' . escapeshellarg((string) $application->system_user) . ' -- ' . $check . escapeshellarg('http://127.0.0.1:' . PortAllocator::SSR_DEFAULT_PORT . '/health'), sudo: true)->successful();
    }
}
