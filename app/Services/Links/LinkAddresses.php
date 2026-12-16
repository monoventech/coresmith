<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Links;

use App\Models\Server;
use App\Models\ServerLink;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class LinkAddresses
{
    public const PREFIX = '10.206.';

    public static function of(Server $server): string
    {
        return $server->link_address ?? Cache::lock("link-addresses:{$server->team_id}", 20)->block(10, fn(): string => self::give($server));
    }

    public static function endpoint(Server $of, Server $for): ?string
    {
        [$own, $other] = [self::families($of), self::families($for)];
        $family = isset($own['ipv6']) && isset($other['ipv6']) && !isset($other['ipv4']) ? 'ipv6' : (isset($own['ipv4']) ? 'ipv4' : 'ipv6');
        $address = $own[$family] ?? null;

        if ($address === null || $address === ($other[$family] ?? null)) {
            $address = filter_var($of->ip_address, FILTER_VALIDATE_IP) !== false && !str_starts_with((string) $of->ip_address, '127.') && $of->ip_address !== '::1' ? (string) $of->ip_address : null;
        }

        return $address === null ? null : (str_contains($address, ':') ? "[{$address}]" : $address) . ':' . ServerLink::PORT;
    }

    public static function apart(Server $one, Server $other): bool
    {
        [$first, $second] = [self::families($one), self::families($other)];

        return $first !== [] && $second !== [] && array_intersect_key($first, $second) === [];
    }

    private static function give(Server $server): string
    {
        $given = $server->fresh()?->link_address;

        if (is_string($given)) {
            return $server->forceFill(['link_address' => $given])->syncOriginal()->link_address;
        }

        $taken = Server::withTrashed()->where('team_id', $server->team_id)->whereNotNull('link_address')->pluck('link_address')->flip();

        for ($number = 1; $number < 65_000; $number++) {
            $address = self::PREFIX . intdiv($number, 256) . '.' . ($number % 256);

            if (!in_array($number % 256, [0, 255], true) && !$taken->has($address)) {
                $server->forceFill(['link_address' => $address])->save();

                return $address;
            }
        }

        throw new RuntimeException('This team has no link addresses left.');
    }

    /**
     * @return array{ipv4?: string, ipv6?: string}
     */
    private static function families(Server $server): array
    {
        $known = (array) $server->public_addresses;
        $ipv6 = array_values(array_filter((array) ($known['ipv6'] ?? []), is_string(...)))[0] ?? null;

        return array_filter(['ipv4' => is_string($known['ipv4'] ?? null) ? $known['ipv4'] : null, 'ipv6' => $ipv6]);
    }
}
