<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\EncoreBroker;
use App\Models\Server;
use App\Services\Moves\Servers\MoveSnapshot;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use App\Stacks\GoFrameworks;
use App\Stacks\GoTooling;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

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
                    echo "Coresmith couldn't find the caddy account on this server, so it closed no ports. Check that Caddy is installed there, then try again." >&2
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
        tmp=$(mktemp "$file.XXXXXX")
        trap 'rm -f "$tmp"' EXIT
        cat > "$tmp" <<NFT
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
        nft -c -f "$tmp"
        chmod 644 "$tmp"
        mv "$tmp" "$file"
        nft -f "$file"
        BASH;

    public function __construct(private EncoreServices $services, private int $wait = 90) {}

    /**
     * @param  array<string, mixed>|null  $stack
     * @return array<int, list<string>>
     */
    public function rules(Server $server, ?Application $without = null, ?Application $deploying = null, ?array $stack = null): array
    {
        $apps = $this->apps($server, $without, $deploying, $stack);
        $rules = [];

        foreach ($apps as $application) {
            $name = EncoreServices::name($application);
            $callers = $apps
                ->filter(fn(Application $other): bool => $other !== $application && $name !== null && EncoreServices::sameRepository($other, $application) && in_array($name, self::encore($other)['calls'] ?? [], true) && $this->services->target($other, $name)?->is($application) === true)
                ->map(fn(Application $other): string => SafeName::assertSystemUser((string) $other->system_user));
            $rules[(int) $application->base_port] = array_values(array_unique(['caddy', SafeName::assertSystemUser((string) $application->system_user), ...$callers]));

            if ((self::encore($application)['gateway'] ?? null) !== null) {
                $rules[(int) $application->base_port + EncoreDispatcher::OFFSET] = [SafeName::assertSystemUser((string) $application->system_user)];
            }
        }

        foreach (EncoreBroker::query()->where('server_id', $server->getKey())->orderBy('port')->get() as $broker) {
            $scope = ['repository' => $broker->repository, 'branch' => $broker->branch];
            $users = $apps->filter(fn(Application $application): bool => EncoreBrokers::uses($application) && EncoreServices::scope($application) === $scope)
                ->map(fn(Application $application): string => SafeName::assertSystemUser((string) $application->system_user))
                ->unique()->sort()->values()->all();
            $rules[(int) $broker->port] = $users;
            $rules[(int) $broker->port + 1] = $users;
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

    /**
     * @param  array<string, mixed>|null  $stack
     */
    public function sync(SSHConnection $connection, Server $server, ?Application $without = null, ?Application $deploying = null, ?array $stack = null): void
    {
        Cache::lock('encore-guards:' . $server->getKey(), 120)->block($this->wait, function () use ($connection, $server, $without, $deploying, $stack): void {
            $connection->execute($this->script($this->rules($server, $without, $deploying, $stack)), sudo: true)->throw();
        });
    }

    /**
     * @param  array<string, mixed>  $stack
     */
    public static function encoreStack(array $stack): bool
    {
        return GoTooling::fromArray($stack['language_tooling'] ?? null)?->encore !== null;
    }

    /**
     * @param  array<string, mixed>|null  $stack
     * @return Collection<int, Application>
     */
    public function apps(Server $server, ?Application $without, ?Application $deploying, ?array $stack): Collection
    {
        $apps = $server->applications()
            ->where('framework', GoFrameworks::ENCORE)
            ->whereNotNull('current_release')
            ->whereNotNull('system_user')
            ->get()
            ->keyBy(fn(Application $application): string => 'app:' . $application->getKey());

        $moves = ApplicationMove::query()->where('from_server_id', $server->getKey())->whereIn('state', ApplicationMove::ACTIVE)->with(['application', 'fromServer', 'toServer'])->get();

        foreach ($moves as $move) {
            $copy = MoveSnapshot::side($move, MoveSnapshot::FROM);

            if ($copy !== null && $copy->framework === GoFrameworks::ENCORE && $copy->system_user !== null && $copy->current_release !== null) {
                $apps->put('move:' . $move->getKey(), $copy);
            }
        }

        if ($deploying !== null && $deploying->server_id === $server->getKey()) {
            $copy = clone $deploying;

            if ($stack !== null) {
                $copy->stack = $stack;
            }

            $apps->forget('app:' . $deploying->getKey());

            if ($copy->framework === GoFrameworks::ENCORE && $copy->system_user !== null) {
                $apps->put('app:' . $deploying->getKey(), $copy);
            }
        }

        return $apps->reject(fn(Application $application, string $key): bool => $without !== null && $key === 'app:' . $without->getKey() || ($without !== null && str_starts_with($key, 'move:') && $without->is($application) && $without->system_user === $application->system_user))->sortBy('base_port')->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function encore(Application $application): ?array
    {
        return GoTooling::fromArray(((array) $application->stack)['language_tooling'] ?? null)?->encore;
    }
}
