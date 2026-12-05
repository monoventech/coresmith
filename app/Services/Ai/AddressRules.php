<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai;

use App\Exceptions\AiProviderRefused;
use App\Services\Network\AddressResolver;
use Symfony\Component\HttpFoundation\IpUtils;

final class AddressRules
{
    private const METADATA_HOSTS = ['metadata.google.internal', 'metadata.goog', 'metadata'];

    private const METADATA_RANGES = ['169.254.0.0/16', 'fe80::/10', 'fd00:ec2::254/128', '100.100.100.200/32'];

    private const METADATA = "That address belongs to your cloud provider's internal services. Use your model server's address.";

    public static function problem(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) (is_array($parts) ? $parts['scheme'] ?? '' : ''));
        $host = self::host($url);

        if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'Use an address that starts with http:// or https://.';
        }

        if (str_ends_with((string) ($parts['host'] ?? ''), '.')) {
            return 'Remove the dot at the end of the address.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Leave the user name and password out of the address. If the server needs a key, put it in API key.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false && preg_match('/^(0x[0-9a-f]+|[0-9.]+)$/i', $host) === 1) {
            return 'Write the address as a name, or as an IP address like 10.0.0.12.';
        }

        if (in_array($host, self::METADATA_HOSTS, true) || collect(self::addresses($host))->contains(fn(string $address): bool => IpUtils::checkIp(self::unmapped($address), self::METADATA_RANGES))) {
            return self::METADATA;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function pin(string $url): array
    {
        $problem = self::problem($url);

        if ($problem !== null) {
            throw AiProviderRefused::because($problem);
        }

        $host = self::host($url);

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return ['allow_redirects' => false];
        }

        $addresses = self::addresses($host);

        if ($addresses === []) {
            throw AiProviderRefused::because("Coresmith couldn't find {$host}. Check the address.");
        }

        $port = parse_url(trim($url), PHP_URL_PORT) ?: (strtolower((string) parse_url(trim($url), PHP_URL_SCHEME)) === 'https' ? 443 : 80);
        $pinned = implode(',', array_map(fn(string $address): string => str_contains($address, ':') ? "[{$address}]" : $address, $addresses));

        return ['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"]]];
    }

    public static function display(string $url): string
    {
        $parts = parse_url(trim($url)) ?: [];
        $host = (string) ($parts['host'] ?? '');
        $host = str_contains($host, ':') && !str_starts_with($host, '[') ? "[{$host}]" : $host;

        return rtrim(($parts['scheme'] ?? 'http') . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? ''), '/');
    }

    private static function host(string $url): string
    {
        return rtrim(strtolower(trim((string) parse_url(trim($url), PHP_URL_HOST), '[]')), '.');
    }

    /**
     * @return list<string>
     */
    private static function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        return array_values(array_filter(app(AddressResolver::class)->addresses($host), fn(string $address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false));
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
