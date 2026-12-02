<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Services\Address\DomainTwins;
use App\Services\Caddy\CaddyApiClient;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;

final class CaddyCertificates
{
    public const STORE = '/var/lib/caddy/.local/share/caddy';

    public const SECONDS = 120;

    public function __construct(private readonly CaddyApiClient $caddy, private readonly DomainTwins $twins) {}

    /**
     * @param  list<string>  $hosts
     * @return list<string>
     */
    public function copy(SSHConnection $from, SSHConnection $to, array $hosts): array
    {
        $hosts = $this->withTwins(array_map(fn(string $host): string => strtolower(SafeName::assertDomain($host)), $hosts));

        if ($hosts === []) {
            return [];
        }

        $lines = preg_split('/\r\n|\n|\r/', trim($from->execute(self::pack($hosts), sudo: true, timeout: self::SECONDS)->throw()->output)) ?: [];
        $folders = array_values(array_filter(explode(' ', trim($lines[0] ?? ''))));
        $payload = trim($lines[1] ?? '');

        if ($folders === [] || $payload === '') {
            return [];
        }

        $to->executeWithInput(self::unpack(), $payload, self::SECONDS, sudo: true)->throw();

        return array_values(array_unique(array_map(fn(string $folder): string => basename($folder), $folders)));
    }

    /**
     * @param  list<string>  $hosts
     * @return list<string>
     */
    public function forget(SSHConnection $connection, array $hosts): array
    {
        $hosts = $this->withTwins(array_map(strtolower(...), array_values(array_filter($hosts, SafeName::isDomain(...)))));
        $config = $hosts === [] ? null : $this->caddy->config($connection);

        if ($config === null) {
            return [];
        }

        $named = [];
        array_walk_recursive($config, function (mixed $value) use (&$named): void {
            if (is_string($value)) {
                $named[strtolower($value)] = true;
            }
        });

        $unused = array_values(array_filter($hosts, fn(string $host): bool => !isset($named[$host]) && !isset($named['*.' . (explode('.', $host, 2)[1] ?? '')])));

        if ($unused !== []) {
            $connection->execute(self::remove($unused), sudo: true, timeout: self::SECONDS)->throw();
        }

        return $unused;
    }

    /**
     * @param  list<string>  $hosts
     */
    public static function pack(array $hosts): string
    {
        $names = implode(' ', array_map(fn(string $host): string => escapeshellarg(self::folder($host)), $hosts));

        return 'cd ' . self::STORE . ' 2>/dev/null || exit 0; set --; for host in ' . $names . '; do for dir in certificates/*/"$host"; do if [ -d "$dir" ]; then set -- "$@" "$dir"; fi; done; done; '
            . 'if [ $# -eq 0 ]; then exit 0; fi; echo "$*"; tar -czf - "$@" | base64 -w0; echo';
    }

    public static function unpack(): string
    {
        return 'install -d -o caddy -g caddy -m 700 ' . self::STORE . ' && base64 -d | tar -xzf - -C ' . self::STORE . ' && chown -R caddy:caddy ' . self::STORE . '/certificates';
    }

    /**
     * @param  list<string>  $hosts
     */
    public static function remove(array $hosts): string
    {
        return 'cd ' . self::STORE . ' 2>/dev/null || exit 0; rm -rf ' . implode(' ', array_map(fn(string $host): string => 'certificates/*/' . escapeshellarg(self::folder($host)), $hosts));
    }

    /**
     * @param  list<string>  $hosts
     * @return list<string>
     */
    private function withTwins(array $hosts): array
    {
        return array_values(array_unique([...$hosts, ...array_filter(array_map($this->twins->twin(...), $hosts), is_string(...))]));
    }

    private static function folder(string $host): string
    {
        return str_starts_with($host, '*.') ? 'wildcard_.' . substr($host, 2) : $host;
    }
}
