<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Network;

use Symfony\Component\HttpFoundation\IpUtils;

final class ProviderMetadata
{
    public const HOSTS = ['metadata.google.internal', 'metadata.goog', 'metadata'];

    public const RANGES = ['169.254.0.0/16', 'fe80::/10', 'fd00:ec2::254/128', '100.100.100.200/32'];

    /**
     * @param  list<string>  $addresses
     */
    public static function is(string $host, array $addresses = []): bool
    {
        $host = rtrim(strtolower($host), '.');
        $checked = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host, ...$addresses] : $addresses;

        return in_array($host, self::HOSTS, true) || array_filter($checked, fn(string $address): bool => IpUtils::checkIp(self::unmapped($address), self::RANGES)) !== [];
    }

    private static function unmapped(string $address): string
    {
        $packed = @inet_pton($address);

        if ($packed === false || strlen($packed) !== 16) {
            return $address;
        }

        $prefix = substr($packed, 0, 12);

        return $prefix === str_repeat("\0", 10) . "\xff\xff" || $prefix === str_repeat("\0", 12)
            ? (string) inet_ntop(substr($packed, 12))
            : $address;
    }
}
