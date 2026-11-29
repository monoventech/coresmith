<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Address;

use App\Models\Server;
use App\Models\ServerFrontDoor;
use App\Models\ServerTunnel;
use App\Services\Network\AddressResolver;
use App\Services\Network\CloudflareRanges;
use App\Services\Network\ServerAddresses;
use Illuminate\Support\Str;

final readonly class DefaultDomainCheck
{
    public function __construct(private DefaultDomains $domains, private AddressResolver $resolver) {}

    /**
     * @param  iterable<Server>  $peers
     */
    public function server(Server $server, string $domain, iterable $peers = []): DefaultDomainReading
    {
        $tunnel = $server->tunnel()->first();
        $frontDoor = $server->frontDoor()->with('door')->first();
        $throughTunnel = $tunnel?->state === ServerTunnel::OPEN;
        $throughDoor = !$throughTunnel && $frontDoor?->state === ServerFrontDoor::OPEN && $frontDoor->door !== null;
        $zone = $this->domains->zone($domain);

        if ($zone !== null) {
            return match (true) {
                $throughTunnel && $domain !== strtolower($zone['name']) => new DefaultDomainReading(false, null, ["Through this server's Cloudflare tunnel, Cloudflare's free certificate only covers names one level under {$zone['name']}, like blog.{$zone['name']}. Names under {$domain} would show visitors a certificate error. Use {$zone['name']} as the default domain, or turn on Total TLS for {$zone['name']} in Cloudflare."]),
                $throughTunnel => new DefaultDomainReading(true, DefaultDomainReading::TUNNEL, ["Coresmith adds each app's record in Cloudflare, and visitors arrive through this server's tunnel."]),
                $throughDoor => new DefaultDomainReading(true, DefaultDomainReading::DOOR, ["Coresmith points each app at {$frontDoor->door->name} in Cloudflare, and {$frontDoor->door->name} passes visitors on to this server."]),
                self::open($server) === [] => new DefaultDomainReading(false, null, ["Visitors can't reach {$server->name} on any of its addresses yet, so its apps can't use this domain."]),
                default => new DefaultDomainReading(true, DefaultDomainReading::RECORDS, ["Coresmith adds each app's records in Cloudflare and points them at this server."]),
            };
        }

        if ($throughTunnel) {
            return new DefaultDomainReading(false, null, ["Coresmith's Cloudflare token can't see the zone {$domain} is in, so apps here can't use it. Add that zone to the token in Cloudflare, then check again."]);
        }

        return $this->wildcard($server, $domain, $peers);
    }

    /**
     * @return list<array{type: string, value: string, closed: bool, note?: string|null}>
     */
    public static function open(Server $server): array
    {
        return array_values(array_filter(ServerAddresses::targetsFor($server), fn(array $target): bool => !$target['closed']));
    }

    /**
     * @param  iterable<Server>  $peers
     */
    private function wildcard(Server $server, string $domain, iterable $peers): DefaultDomainReading
    {
        $answers = $this->resolver->addresses('coresmith-check-' . Str::lower(Str::random(10)) . '.' . $domain);
        $targets = self::open($server);
        $records = array_map(fn(array $target): array => ['type' => $target['type'], 'name' => "*.{$domain}", 'value' => $target['value'], 'note' => $target['note'] ?? null], $targets);

        if ($answers === []) {
            return new DefaultDomainReading(false, null, $records === []
                ? ["Nothing answers for *.{$domain} yet, and visitors can't reach {$server->name} on any of its addresses."]
                : ["Nothing answers for *.{$domain} yet. Add " . (count($records) === 1 ? 'this record' : 'these records') . " where you manage {$domain}'s DNS, then check again."], $records);
        }

        if (CloudflareRanges::containsAll($answers)) {
            return new DefaultDomainReading(true, DefaultDomainReading::PROXY, ["*.{$domain} goes through Cloudflare's proxy, so Coresmith can't tell which server it reaches. Make sure Cloudflare passes it on to {$server->name}."], [], $answers);
        }

        if (self::overlaps($answers, array_column($targets, 'value'))) {
            return new DefaultDomainReading(true, DefaultDomainReading::WILDCARD, ["*.{$domain} points here."], [], $answers);
        }

        foreach ($peers as $peer) {
            if ($peer->isNot($server) && self::overlaps($answers, array_column(self::open($peer), 'value'))) {
                return new DefaultDomainReading(false, null, ["*.{$domain} points at {$peer->name}, so apps on {$server->name} can't use it. Give them a domain of their own, or connect Cloudflare in Settings so Coresmith adds each app's record."], [], $answers);
            }
        }

        return new DefaultDomainReading(false, null, ["*.{$domain} points at " . implode(', ', $answers) . ", which isn't {$server->name}. Point it here with " . (count($records) === 1 ? 'this record' : 'these records') . '.'], $records, $answers);
    }

    /**
     * @param  list<string>  $answers
     * @param  list<string>  $addresses
     */
    public static function overlaps(array $answers, array $addresses): bool
    {
        $packed = array_filter(array_map(fn(string $address): string|false => @inet_pton($address), $addresses));

        foreach ($answers as $answer) {
            if (in_array(@inet_pton($answer), $packed, true)) {
                return true;
            }
        }

        return false;
    }
}
