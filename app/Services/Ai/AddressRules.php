<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Services\Network\AddressResolver;
use Symfony\Component\HttpFoundation\IpUtils;

final class AddressRules
{
    private const METADATA_HOSTS = ['metadata.google.internal', 'metadata.goog', 'metadata'];

    private const METADATA_RANGES = ['169.254.0.0/16', 'fe80::/10', 'fd00:ec2::254/128', '100.100.100.200/32'];

    public static function problem(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($parts === false || !in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'Use an address that starts with http:// or https://.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Leave the user name and password out of the address. Put a key in API key instead.';
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : app(AddressResolver::class)->addresses($host);

        if (in_array($host, self::METADATA_HOSTS, true) || collect($addresses)->contains(fn(string $address): bool => IpUtils::checkIp($address, self::METADATA_RANGES))) {
            return "That address belongs to your cloud provider's internal services. Use your model server's address.";
        }

        return null;
    }

    public static function display(string $url): string
    {
        $parts = parse_url(trim($url)) ?: [];
        $host = (string) ($parts['host'] ?? '');
        $host = str_contains($host, ':') && !str_starts_with($host, '[') ? "[{$host}]" : $host;

        return rtrim((($parts['scheme'] ?? 'http') . '://' . $host) . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? ''), '/');
    }
}
