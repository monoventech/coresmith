<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ServerStatus;
use App\Events\FleetChanged;
use App\Models\Application;
use App\Services\Address\DomainReachRecorder;
use App\Services\Server\CertificateCheck;
use App\Services\Server\CertificateRetry;
use App\Services\Server\ServerReachability;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Sleep;
use Throwable;

final class SecureAppDomains implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const WAIT_SECONDS = 120;

    public const POLL_SECONDS = 10;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 1;

    public int $timeout = 420;

    public int $uniqueFor = 600;

    public function __construct(public readonly Application $application)
    {
        $this->onQueue('server-tasks');
    }

    public function uniqueId(): string
    {
        return (string) $this->application->getKey();
    }

    public function handle(DomainReachRecorder $recorder, SSHConnectionManager $connections, CertificateCheck $certificates, CertificateRetry $retry): void
    {
        $application = $this->application->fresh();
        $server = $application?->server;

        if ($application === null || $server === null || $application->current_release === null || CertificateCheck::domains($application) === []) {
            return;
        }

        if ($server->status !== ServerStatus::Active || $server->unreachable_since !== null || $server->pending_host_key_fingerprint !== null) {
            return;
        }

        $readings = $recorder->record($application);
        $ready = array_values(array_intersect(CertificateCheck::domains($application), array_keys(array_filter($readings, fn(array $reading): bool => $reading['ready'] === true))));

        if ($ready === []) {
            return;
        }

        try {
            $connection = $connections->for($server);
            $certificates->run($connection, $ready);
            $missing = array_values(array_intersect($ready, $certificates->missing($application)));

            if ($missing === []) {
                return;
            }

            $retry->askFor($connection, $missing);

            for ($waited = 0; $waited < self::WAIT_SECONDS && $missing !== []; $waited += self::POLL_SECONDS) {
                Sleep::for(self::POLL_SECONDS)->seconds();
                $certificates->run($connection, $missing);
                $missing = array_values(array_intersect($missing, $certificates->missing($application)));
            }
        } catch (Throwable $e) {
            if (!ServerReachability::isConnectionFailure($e)) {
                throw $e;
            }

            return;
        } finally {
            $connections->disconnect($server);
        }

        FleetChanged::forApplication($application);
    }
}
