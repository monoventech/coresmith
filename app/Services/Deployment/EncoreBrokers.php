<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\DeploymentStatus;
use App\Models\Application;
use App\Models\EncoreBroker;
use App\Models\Server;
use App\Services\Runtime\AsdfManager;
use App\Services\Runtime\Stack;
use App\Services\Server\PortScanner;
use App\Services\Server\Selinux;
use App\Services\SSH\SSHConnection;
use App\Stacks\GoFrameworks;
use App\Stacks\GoTooling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final readonly class EncoreBrokers
{
    public const FIRST_PORT = 14150;

    public const LAST_PORT = 14348;

    public const MODULE = 'github.com/nsqio/nsq@v1.3.0';

    public const BINARY = '/opt/coresmith/nsqd/v1.3.0/nsqd';

    public const UNITS = '/etc/systemd/system';

    public const DATA = '/var/lib/coresmith-nsqd';

    private const SCRIPT = <<<'BASH'
        set -eu
        port={port}
        http={http}
        user={user}
        unit={unit}
        binary={binary}
        units={units}
        data={data}
        fresh={fresh}
        go={go}
        if [ ! -x "$binary" ]; then
            work=$(mktemp -d)
            trap 'rm -rf "$work"' EXIT
            (
                export GOPATH="$work/go" GOMODCACHE="$work/mod" GOCACHE="$work/cache" GOPROXY=https://proxy.golang.org GOSUMDB=sum.golang.org GONOSUMDB= GONOPROXY= GOPRIVATE= GOINSECURE= GOFLAGS= GOWORK=off GOTOOLCHAIN=local CGO_ENABLED=0
                cd "$work"
                source=$("$go" mod download -json {module} | sed -n 's/^[[:space:]]*"Dir": "\(.*\)",*$/\1/p')
                [ -n "$source" ] || { echo "Coresmith couldn't download Pub/Sub for this server. Check that the server can reach proxy.golang.org, then deploy again." >&2; exit 1; }
                cd "$source"
                "$go" build -trimpath -o "$work/nsqd" ./apps/nsqd
            )
            mkdir -p "$(dirname "$binary")"
            cp "$work/nsqd" "$binary.tmp"
            chmod 755 "$binary.tmp"
            mv "$binary.tmp" "$binary"
        fi
        id -u "$user" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin --user-group "$user"
        mkdir -p "$data"
        chmod 755 "$data"
        if [ "$fresh" = 1 ]; then
            rm -rf "${data:?}/$port"
        fi
        mkdir -p "$data/$port"
        chmod 700 "$data/$port"
        chown "$user:$user" "$data/$port"
        mkdir -p "$units"
        tmp=$(mktemp "$units/.$unit.XXXXXX")
        cat > "$tmp" <<UNIT
        [Unit]
        Description=Coresmith Pub/Sub on port $port
        After=network.target

        [Service]
        Type=simple
        User=$user
        Group=$user
        ExecStartPre=+/usr/sbin/nft -f {guards}
        ExecStart={start} $binary -tcp-address=127.0.0.1:$port -http-address=127.0.0.1:$http -broadcast-address=127.0.0.1 -data-path=$data/$port -log-level=warn
        Restart=always
        RestartSec=2
        LimitNOFILE=10032
        UMask=0077
        NoNewPrivileges=true
        ProtectSystem=strict
        ProtectHome=true
        PrivateTmp=true
        PrivateDevices=true
        ProtectKernelTunables=true
        ProtectKernelModules=true
        ProtectControlGroups=true
        RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
        ReadWritePaths=$data/$port

        [Install]
        WantedBy=multi-user.target
        UNIT
        chmod 644 "$tmp"
        changed=0
        if cmp -s "$tmp" "$units/$unit"; then
            rm -f "$tmp"
        else
            mv "$tmp" "$units/$unit"
            changed=1
        fi
        systemctl daemon-reload
        systemctl enable "$unit" >/dev/null 2>&1
        if [ "$changed" = 1 ] || [ "$fresh" = 1 ] || ! systemctl is-active --quiet "$unit"; then
            systemctl reset-failed "$unit" 2>/dev/null || true
            systemctl restart "$unit"
        fi
        for attempt in $(seq 1 30); do
            if curl -fsS --max-time 2 "http://127.0.0.1:$http/ping" >/dev/null 2>&1; then
                exit 0
            fi
            sleep 1
        done
        echo "Pub/Sub didn't start on port $port. These are its last lines, so fix what they name, then deploy again:" >&2
        journalctl -u "$unit" -n 20 --no-pager >&2 || true
        exit 1
        BASH;

    private const REMOVE = <<<'BASH'
        set -eu
        unit={unit}
        user={user}
        data={data}
        systemctl disable --now "$unit" >/dev/null 2>&1 || true
        rm -f {units}/"$unit"
        systemctl daemon-reload
        rm -rf "$data"
        userdel "$user" >/dev/null 2>&1 || true
        BASH;

    public function __construct(private EncoreGuards $guards, private AsdfManager $asdf, private PortScanner $ports, private int $wait = 660) {}

    public static function user(int $port): string
    {
        return "coresmith-nsqd-{$port}";
    }

    public static function unit(int $port): string
    {
        return self::user($port) . '.service';
    }

    /**
     * @param  array<string, mixed>|null  $stack
     */
    public static function uses(Application $application, ?array $stack = null): bool
    {
        $stack ??= (array) $application->stack;

        return $application->framework === GoFrameworks::ENCORE && (GoTooling::fromArray($stack['language_tooling'] ?? null)?->encore['pubsub']['topics'] ?? []) !== [];
    }

    public function for(Application $application): ?EncoreBroker
    {
        return EncoreBroker::query()->where('server_id', $application->server_id)->where(EncoreServices::scope($application))->first();
    }

    /**
     * @param  array<string, mixed>  $stack
     */
    public function prepare(SSHConnection $connection, Application $application, array $stack): ?EncoreBroker
    {
        if (!self::uses($application, $stack)) {
            return null;
        }

        $version = Stack::fromArray($stack)->versions()['go'] ?? null;

        if ($version === null) {
            throw new RuntimeException("Coresmith couldn't tell which Go version builds {$application->name}, so it couldn't start Pub/Sub for it. Deploy again.");
        }

        return $this->ensure($connection, $application, $this->asdf->binaryPath('go', $version), $stack);
    }

    /**
     * @param  array<string, mixed>|null  $stack
     */
    public function ensure(SSHConnection $connection, Application $application, string $go, ?array $stack = null): EncoreBroker
    {
        $server = $application->server;

        return Cache::lock('encore-brokers:' . $server->getKey(), 900)->block($this->wait, function () use ($connection, $application, $server, $go, $stack): EncoreBroker {
            $broker = $this->for($application);
            $fresh = $broker === null;
            $broker ??= EncoreBroker::query()->create(['server_id' => $server->getKey(), ...EncoreServices::scope($application), 'port' => $this->free($server, array_keys($this->ports->listeners($connection)))]);

            try {
                $this->guards->sync($connection, $server, deploying: $application, stack: $stack);
                $connection->execute($this->script($broker, $go, $fresh), sudo: true, timeout: 600)->throw();
            } catch (Throwable $failed) {
                if ($fresh) {
                    $broker->delete();
                }

                throw $failed;
            }

            return $broker;
        });
    }

    /**
     * @param  array<string, mixed>|null  $stack
     */
    public function sweep(SSHConnection $connection, Server $server, ?Application $without = null, ?Application $deploying = null, ?array $stack = null): void
    {
        Cache::lock('encore-brokers:' . $server->getKey(), 900)->block($this->wait, function () use ($connection, $server, $without, $deploying, $stack): void {
            $busy = Application::query()
                ->where('server_id', $server->getKey())
                ->where('framework', GoFrameworks::ENCORE)
                ->whereKeyNot(array_filter([$without?->getKey(), $deploying?->getKey()]))
                ->whereHas('deployments', fn(Builder $query) => $query->whereIn('status', [DeploymentStatus::Pending->value, DeploymentStatus::Running->value]))
                ->get();
            $used = $this->guards->apps($server, $without, $deploying, $stack)
                ->filter(fn(Application $application): bool => self::uses($application))
                ->concat($busy)
                ->map(fn(Application $application): string => json_encode(EncoreServices::scope($application), JSON_THROW_ON_ERROR))
                ->unique();

            foreach (EncoreBroker::query()->where('server_id', $server->getKey())->orderBy('port')->get() as $broker) {
                if (!$used->contains(json_encode(['repository' => $broker->repository, 'branch' => $broker->branch], JSON_THROW_ON_ERROR))) {
                    $connection->execute(strtr(self::REMOVE, [
                        '{unit}' => escapeshellarg(self::unit($broker->port)),
                        '{user}' => escapeshellarg(self::user($broker->port)),
                        '{data}' => escapeshellarg(self::DATA . '/' . $broker->port),
                        '{units}' => self::UNITS,
                    ]), sudo: true)->throw();
                    $broker->delete();
                }
            }
        });
    }

    /**
     * @param  array{binary?: string, units?: string, data?: string}  $paths
     */
    public function script(EncoreBroker $broker, string $go, bool $fresh, array $paths = []): string
    {
        $port = (int) $broker->port;

        return strtr(self::SCRIPT, [
            '{port}' => escapeshellarg((string) $port),
            '{http}' => escapeshellarg((string) ($port + 1)),
            '{user}' => escapeshellarg(self::user($port)),
            '{unit}' => escapeshellarg(self::unit($port)),
            '{binary}' => escapeshellarg($paths['binary'] ?? self::BINARY),
            '{units}' => escapeshellarg($paths['units'] ?? self::UNITS),
            '{data}' => escapeshellarg($paths['data'] ?? self::DATA),
            '{fresh}' => escapeshellarg($fresh ? '1' : '0'),
            '{go}' => escapeshellarg($go),
            '{module}' => escapeshellarg(self::MODULE),
            '{start}' => Selinux::START_UNCONFINED,
            '{guards}' => EncoreGuards::FILE,
        ]);
    }

    /**
     * @param  list<int>  $listening
     */
    private function free(Server $server, array $listening): int
    {
        $taken = [...EncoreBroker::query()->where('server_id', $server->getKey())->pluck('port')->map(fn(mixed $port): int => (int) $port)->all(), ...$listening];

        foreach (range(self::FIRST_PORT, self::LAST_PORT, 2) as $port) {
            if (!in_array($port, $taken, true) && !in_array($port + 1, $taken, true)) {
                return $port;
            }
        }

        throw new RuntimeException("Every Pub/Sub port Coresmith keeps for Encore apps on {$server->name} is taken. Remove an Encore app with topics from this server, or deploy this one to another server.");
    }
}
