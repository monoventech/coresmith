<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Moves\Servers;

use App\Services\SafeName;
use App\Services\SSH\SSHConnection;

final class CaddyCertificates
{
    public const STORE = '/var/lib/caddy/.local/share/caddy';

    public const SECONDS = 120;

    /**
     * @param  list<string>  $hosts
     * @return list<string>
     */
    public function copy(SSHConnection $from, SSHConnection $to, array $hosts): array
    {
        $hosts = array_values(array_unique(array_map(fn(string $host): string => strtolower(SafeName::assertDomain($host)), $hosts)));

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
     */
    public static function pack(array $hosts): string
    {
        $names = implode(' ', array_map(escapeshellarg(...), $hosts));

        return 'cd ' . self::STORE . ' 2>/dev/null || exit 0; set --; for host in ' . $names . '; do for dir in certificates/*/"$host"; do if [ -d "$dir" ]; then set -- "$@" "$dir"; fi; done; done; '
            . 'if [ $# -eq 0 ]; then exit 0; fi; echo "$*"; tar -czf - "$@" | base64 -w0; echo';
    }

    public static function unpack(): string
    {
        return 'install -d -o caddy -g caddy -m 700 ' . self::STORE . ' && base64 -d | tar -xzf - -C ' . self::STORE . ' && chown -R caddy:caddy ' . self::STORE . '/certificates';
    }
}
