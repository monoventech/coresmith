<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Panel;

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\Server;
use App\Services\Server\PortAllocator;
use App\Services\SSH\SSHConnection;
use App\Stacks\RustFrameworks;

final class SsrRoutes
{
    public const FILE = '/etc/coresmith/ssr-routes.nft';

    private const SCRIPT = <<<'BASH'
        set -eu
        file={file}
        elements=''
        for route in {routes}; do
            uid=$(id -u "${route%:*}" 2>/dev/null) || continue
            elements="${elements:+$elements, }$uid : ${route##*:}"
        done
        if [ -z "$elements" ]; then
            if command -v nft >/dev/null 2>&1; then
                nft delete table ip coresmith_ssr 2>/dev/null || true
            fi
            rm -f "$file"
            exit 0
        fi
        if ! command -v nft >/dev/null 2>&1; then
            DEBIAN_FRONTEND=noninteractive apt-get install -y -o DPkg::Lock::Timeout=120 nftables >/dev/null
        fi
        mkdir -p "$(dirname "$file")"
        cat > "$file.tmp" <<NFT
        table ip coresmith_ssr
        delete table ip coresmith_ssr
        table ip coresmith_ssr {
            map routes {
                type uid : inet_service
                elements = { $elements }
            }
            chain output {
                type nat hook output priority dstnat; policy accept;
                ip daddr 127.0.0.1 tcp dport {default} redirect to : meta skuid map @routes
            }
        }
        NFT
        chmod 644 "$file.tmp"
        mv "$file.tmp" "$file"
        nft -f "$file"
        BASH;

    /**
     * @return array<string, int>
     */
    public function routes(Server $server, ?Application $without = null): array
    {
        return $server->applications()
            ->where('type', ApplicationType::Rust->value)
            ->where('framework', RustFrameworks::LARAVEL)
            ->whereNotNull('ssr_port')
            ->when($without, fn($query, Application $leaving) => $query->whereKeyNot($leaving->getKey()))
            ->orderBy('ssr_port')
            ->pluck('ssr_port', 'system_user')
            ->filter(fn(mixed $port, mixed $user): bool => is_string($user) && $user !== '')
            ->map(fn(mixed $port): int => (int) $port)
            ->all();
    }

    /**
     * @param  array<string, int>  $routes
     */
    public function script(array $routes, string $file = self::FILE): string
    {
        return strtr(self::SCRIPT, [
            '{file}' => escapeshellarg($file),
            '{routes}' => implode(' ', array_map(fn(string $user, int $port): string => escapeshellarg($user . ':' . $port), array_keys($routes), $routes)),
            '{default}' => (string) PortAllocator::SSR_DEFAULT_PORT,
        ]);
    }

    public function sync(SSHConnection $connection, Server $server, ?Application $without = null): bool
    {
        return $connection->execute($this->script($this->routes($server, $without)), sudo: true)->successful();
    }
}
