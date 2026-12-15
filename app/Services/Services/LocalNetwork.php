<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Services;

use App\Models\Server;

final readonly class LocalNetwork
{
    public const META = 'local_network';

    public const PRIVATE = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '169.254.0.0/16', 'fc00::/7', 'fe80::/10'];

    public const ITSELF = ['127.0.0.0/8', '::1/128'];

    private const SEPARATOR = '--';

    /**
     * @param  list<string>  $near
     * @param  list<string>  $own
     * @param  list<string>  $names
     */
    public function __construct(public bool $holds, public array $near = [], public array $own = [], public array $names = []) {}

    public static function command(): string
    {
        return implode('; echo ' . self::SEPARATOR . '; ', [
            'stat -fc %T /sys/fs/cgroup 2>/dev/null',
            "ip -6 route show 2>/dev/null | awk '!/ via / && \$1 ~ /\\// { print \$1 }'",
            "ip -o addr show scope global 2>/dev/null | awk '{ sub(/\\/.*/, \"\", \$4); print \$4 }'",
            "awk '\$1 == \"nameserver\" { print \$2 }' /etc/resolv.conf 2>/dev/null",
        ]) . '; true';
    }

    public static function parse(string $output): self
    {
        $parts = array_map(
            fn(string $part): array => array_values(array_filter(array_map(trim(...), preg_split('/\r\n|\n|\r/', $part) ?: []))),
            array_pad(preg_split('/^' . self::SEPARATOR . '\r?$/m', $output) ?: [], 4, ''),
        );

        return new self(
            ($parts[0][0] ?? '') === 'cgroup2fs',
            array_values(array_unique(array_filter($parts[1], self::isNearby(...)))),
            array_values(array_unique(array_filter($parts[2], self::isAddress(...)))),
            array_values(array_unique(array_filter($parts[3], self::isAddress(...)))),
        );
    }

    public static function of(Server $server): ?self
    {
        $meta = ((array) $server->meta)[self::META] ?? null;

        return !is_array($meta) ? null : new self(
            (bool) ($meta['holds'] ?? false),
            array_values(array_filter((array) ($meta['near'] ?? []), self::isNearby(...))),
            array_values(array_filter((array) ($meta['own'] ?? []), self::isAddress(...))),
            array_values(array_filter((array) ($meta['names'] ?? []), self::isAddress(...))),
        );
    }

    /**
     * @return array{holds: bool, near: list<string>, own: list<string>, names: list<string>}
     */
    public function toMeta(): array
    {
        return ['holds' => $this->holds, 'near' => $this->near, 'own' => $this->own, 'names' => $this->names];
    }

    /**
     * @return list<string>
     */
    public function block(): array
    {
        return !$this->holds ? [] : [
            'IPAddressDeny=' . implode(' ', [...self::PRIVATE, ...$this->near]),
            'IPAddressAllow=' . implode(' ', array_unique([...self::ITSELF, ...$this->own, ...$this->names])),
        ];
    }

    private static function isAddress(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    private static function isNearby(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/^([0-9a-f:]+)\/(\d{1,3})$/D', $value, $match) !== 1) {
            return false;
        }

        return filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && (int) $match[2] >= 48 && (int) $match[2] <= 127 && !str_starts_with($value, 'fe80:');
    }
}
