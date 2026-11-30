<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Application;
use App\Models\ServerFrontDoor;
use App\Models\ServerTunnel;
use App\Services\Address\CloudflareDns;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomainCheck;
use App\Services\Address\DefaultDomains;
use App\Services\Address\DomainRouting;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class PointDefaultAddress implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const SETTLE_SECONDS = 30;

    public bool $deleteWhenMissingModels = true;

    public int $tries = 3;

    public int $timeout = 120;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly Application $application)
    {
        $this->onQueue('server-tasks');
    }

    public function uniqueId(): string
    {
        return (string) $this->application->getKey();
    }

    public function handle(DefaultDomains $domains, CloudflareDns $dns, DefaultAddress $addresses, DomainRouting $routing): void
    {
        $application = $this->application->fresh();
        $host = $application?->default_domain;
        $server = $application?->carrier();
        $domain = $domains->for($application?->team);

        if ($host === null || $server === null || $domain === null || !DefaultAddress::under($host, $domain)) {
            return;
        }

        if ($server->tunnel()->where('state', ServerTunnel::OPEN)->exists() || $server->frontDoor()->where('state', ServerFrontDoor::OPEN)->exists()) {
            return;
        }

        $zone = $domains->zone($domain);
        $token = $domains->token();

        if ($zone === null || $token === null) {
            return;
        }

        $targets = DefaultDomainCheck::open($server);

        foreach (['A', 'AAAA'] as $type) {
            $value = array_values(array_filter($targets, fn(array $target): bool => $target['type'] === $type))[0]['value'] ?? null;

            if ($value === null) {
                $dns->forget($token, $zone['id'], $host, [$type]);
            } elseif (!$dns->claim($token, $zone['id'], $host, $type, $value)) {
                $before = $application->allDomains();
                $addresses->drop($application);
                $routing->changed($application, $before, $application->allDomains());
                activity()->performedOn($application)->withProperties(['domain' => $host])->log('default_domain_taken');

                return;
            }
        }

        if ($application->current_release !== null) {
            SecureAppDomains::dispatch($application)->delay(now()->addSeconds(self::SETTLE_SECONDS));
        }
    }
}
