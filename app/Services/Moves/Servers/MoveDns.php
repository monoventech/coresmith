<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Jobs\PointDefaultAddress;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Server;
use App\Models\ServerFrontDoor;
use App\Models\ServerTunnel;
use App\Services\Address\CloudflareDns;
use App\Services\Address\DefaultAddress;
use App\Services\Address\DefaultDomainCheck;
use App\Services\Address\DefaultDomains;
use App\Services\Address\DomainRouting;
use App\Services\FrontDoor\FrontDoorSync;
use Throwable;

final readonly class MoveDns
{
    public const RECORDS = 'records';

    public const TUNNEL = 'tunnel';

    public const FRONT_DOOR = 'front_door';

    public const YOURS = 'yours';

    public const DROPPED = 'dropped';

    public function __construct(
        private DefaultDomains $domains,
        private DefaultDomainCheck $check,
        private DefaultAddress $addresses,
        private CloudflareDns $dns,
        private DomainRouting $routing,
    ) {}

    /**
     * @return list<array{host: string, how: string}>
     */
    public function cutOver(ApplicationMove $move): array
    {
        $application = $move->application;
        $from = $move->fromServer;
        $to = $move->toServer;

        if ($application === null || $to === null) {
            return [];
        }

        $token = $this->domains->token();
        $tunnel = $from?->tunnel()->where('state', ServerTunnel::OPEN)->first();
        $door = $from?->frontDoor()->where('state', ServerFrontDoor::OPEN)->with('door')->first();
        $restore = self::carried($to) ? [] : array_map(fn(array $target): array => ['type' => $target['type'], 'value' => $target['value']], DefaultDomainCheck::open($to));
        $default = $application->default_domain;
        $address = $this->defaultAddress($application, $to);
        $hosts = $address === self::DROPPED ? [['host' => strtolower((string) $default), 'how' => self::DROPPED]] : [];

        foreach ($application->allDomains() as $host) {
            $host = strtolower($host);
            $how = match (true) {
                $token !== null && $tunnel?->carries($host) === true && $this->away($token, $host, fn(string $zone) => $this->dns->routeAway($token, $zone, $host, (string) $tunnel->target(), $restore)) => self::TUNNEL,
                $token !== null && $door?->door !== null && $door->carries($host) && $this->away($token, $host, fn(string $zone) => $this->dns->pointBack($token, $zone, $host, array_column(FrontDoorSync::targets($door->door), 'value'), $restore)) => self::FRONT_DOOR,
                $host === $application->default_domain && $address === self::RECORDS => self::RECORDS,
                default => self::YOURS,
            };

            $hosts[] = ['host' => $host, 'how' => $how];
        }

        if ($address === self::RECORDS) {
            if (self::carried($to) && $token !== null && ($zone = $this->domains->zone((string) $this->domains->for($application->team))) !== null) {
                $this->dns->forget($token, $zone['id'], (string) $application->default_domain, ['A', 'AAAA']);
            } else {
                PointDefaultAddress::dispatch($application);
            }
        }

        return $hosts;
    }

    public static function carried(Server $server): bool
    {
        return $server->tunnel()->where('state', ServerTunnel::OPEN)->exists() || $server->frontDoor()->where('state', ServerFrontDoor::OPEN)->exists();
    }

    private function defaultAddress(Application $application, Server $to): ?string
    {
        $host = $application->default_domain;
        $domain = $this->domains->for($application->team);

        if ($host === null || $domain === null || !DefaultAddress::under($host, $domain)) {
            return null;
        }

        if ($this->domains->zone($domain) !== null) {
            return self::RECORDS;
        }

        if ($this->check->server($to, $domain, $application->team?->servers()->get() ?? [])->usable) {
            return null;
        }

        $before = $application->allDomains();
        $this->addresses->drop($application);
        $this->routing->changed($application, $before, $application->allDomains());
        activity()->performedOn($application)->withProperties(['domain' => $host, 'server' => $to->name])->log('default_domain_dropped');

        return self::DROPPED;
    }

    private function away(string $token, string $host, callable $change): bool
    {
        try {
            $zone = $this->dns->zone($token, $host);

            if ($zone === null) {
                return false;
            }

            $change($zone['id']);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
