<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Models\Application;
use App\Models\Server;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use App\Stacks\GoFrameworks;

final readonly class EncoreGuards
{
    public const FILE = '/etc/coresmith/encore-guards.nft';

    private const SCRIPT = <<<'BASH'
        set -eu
        file={file}
        operator=${SUDO_UID:-0}
        ports=''
        allowed=''
        for entry in {entries}; do
            port=${entry%%=*}
            ports="${ports:+$ports, }$port"
            allowed="${allowed:+$allowed, }$port . 0"
            if [ "$operator" != 0 ]; then
                allowed="$allowed, $port . $operator"
            fi
            for user in $(printf '%s' "${entry#*=}" | tr ',' ' '); do
                if uid=$(id -u "$user" 2>/dev/null); then
                    allowed="$allowed, $port . $uid"
                elif [ "$user" = caddy ]; then
                    echo "Coresmith couldn't find the caddy account, so it can't let the web server through to Encore services. Reinstall Caddy, then deploy again." >&2
                    exit 1
                fi
            done
        done
        if [ -z "$ports" ]; then
            if command -v nft >/dev/null 2>&1; then
                nft delete table inet coresmith_encore 2>/dev/null || true
            fi
            rm -f "$file"
            exit 0
        fi
        if ! command -v nft >/dev/null 2>&1; then
            if command -v apt-get >/dev/null 2>&1; then
                DEBIAN_FRONTEND=noninteractive apt-get install -y -o DPkg::Lock::Timeout=120 nftables >/dev/null
            else
                dnf install -y nftables >/dev/null
            fi
        fi
        mkdir -p "$(dirname "$file")"
        cat > "$file.tmp" <<NFT
        table inet coresmith_encore
        delete table inet coresmith_encore
        table inet coresmith_encore {
            set guarded {
                type inet_service
                elements = { $ports }
            }
            set allowed {
                type inet_service . uid
                elements = { $allowed }
            }
            chain output {
                type filter hook output priority 0; policy accept;
                ip daddr 127.0.0.1 tcp dport @guarded tcp dport . meta skuid != @allowed reject with tcp reset
            }
        }
        NFT
        chmod 644 "$file.tmp"
        mv "$file.tmp" "$file"
        nft -f "$file"
        BASH;

    /**
     * @return array<int, list<string>>
     */
    public function rules(Server $server, ?Application $without = null): array
    {
        $apps = $server->applications()
            ->where('framework', GoFrameworks::ENCORE)
            ->whereNotNull('current_release')
            ->whereNotNull('system_user')
            ->when($without, fn($query, Application $leaving) => $query->whereKeyNot($leaving->getKey()))
            ->orderBy('base_port')
            ->get();
        $rules = [];

        foreach ($apps as $application) {
            $siblings = $apps->filter(fn(Application $other): bool => EncoreServices::sameRepository($other, $application))->map(fn(Application $other): string => SafeName::assertSystemUser((string) $other->system_user))->values()->all();
            $rules[(int) $application->base_port] = ['caddy', ...$siblings];

            if (EncoreDispatcher::hosted((array) $application->stack)) {
                $rules[(int) $application->base_port + EncoreDispatcher::OFFSET] = [SafeName::assertSystemUser((string) $application->system_user)];
            }
        }

        ksort($rules);

        return $rules;
    }

    /**
     * @param  array<int, list<string>>  $rules
     */
    public function script(array $rules, string $file = self::FILE): string
    {
        return strtr(self::SCRIPT, [
            '{file}' => escapeshellarg($file),
            '{entries}' => implode(' ', array_map(fn(int $port, array $users): string => escapeshellarg($port . '=' . implode(',', $users)), array_keys($rules), $rules)),
        ]);
    }

    public function sync(SSHConnection $connection, Server $server, ?Application $without = null): void
    {
        $connection->execute($this->script($this->rules($server, $without)), sudo: true)->throw();
    }
}
