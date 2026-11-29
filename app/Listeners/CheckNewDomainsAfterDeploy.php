<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Listeners;

use App\Events\DeploymentSucceeded;
use App\Jobs\SecureAppDomains;
use App\Services\Server\CertificateCheck;

final class CheckNewDomainsAfterDeploy
{
    public function __construct(private readonly CertificateCheck $certificates) {}

    public function handle(DeploymentSucceeded $event): void
    {
        $application = $event->deployment->application;

        if ($application === null) {
            return;
        }

        $readings = (array) $application->domain_reach;
        $unconfirmed = array_filter($application->allDomains(), fn(string $domain): bool => ($readings[$domain]['ready'] ?? null) !== true);
        $stored = $this->certificates->forApplication($application)['domains'] ?? [];
        $uncertified = array_filter(CertificateCheck::domains($application), fn(string $domain): bool => !in_array($stored[$domain]['state'] ?? 'none', ['valid', 'expiring'], true));

        if ($unconfirmed !== [] || $uncertified !== []) {
            SecureAppDomains::dispatch($application);
        }
    }
}
