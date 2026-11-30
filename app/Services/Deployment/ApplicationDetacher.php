<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Models\Application;
use App\Services\Caddy\CaddyApiClient;
use App\Services\Process\ProcessManager;
use App\Services\Server\FirewallManagerFactory;
use App\Services\SSH\SSHConnection;

final readonly class ApplicationDetacher
{
    public function __construct(private ProcessManager $processes, private CaddyApiClient $caddy, private CrontabBuilder $crontab) {}

    public function detach(SSHConnection $connection, Application $application, bool $record = true): void
    {
        $server = $connection->server();

        $this->processes->uninstall($connection, $application, $record);
        $this->crontab->remove($connection, $application);

        if ($application->allDomains() !== []) {
            $this->caddy->removeSite($connection, $application);
            $this->caddy->persistConfig($connection);
        }

        if ($application->tailnet) {
            $this->caddy->removeAddress($connection, $application, 'tailnet');
        }

        if ($application->preview && $this->caddy->removeAddress($connection, $application, 'preview') && !$server->runs_coresmith) {
            $connection->execute(FirewallManagerFactory::for($server)->remove($application->addressPort()), sudo: true);
        }
    }

    public function quiet(SSHConnection $connection, Application $application): void
    {
        $this->crontab->remove($connection, $application);
        $this->processes->removeUnits($connection, $application, $this->processes->workerNames($application));
    }

    public function pause(SSHConnection $connection, Application $application): void
    {
        $this->crontab->remove($connection, $application);

        foreach ($this->processes->unitNames($application) as $unit) {
            $connection->execute('systemctl stop ' . escapeshellarg($unit) . ' || true', sudo: true);
        }

        if ($application->allDomains() !== []) {
            $application->forceFill(['toggles' => [...(array) $application->toggles, 'maintenance_mode' => true], 'former_route_id' => null])->syncOriginal();
            $this->caddy->putSite($connection, $application);
        }
    }
}
