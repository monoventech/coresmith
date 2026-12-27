<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Caddy;

use App\Exceptions\SSHCommandFailedException;
use App\Models\Application;
use App\Models\InstanceSetting;
use App\Models\Server;
use App\Models\ServerFrontDoor;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use JsonException;

final class CaddyApiClient
{
    public const ADMIN_PORT = 2019;

    public const ADMIN_ORIGIN = 'http://localhost:' . self::ADMIN_PORT;

    public const ADMIN_SOCKET = '/run/caddy-admin/admin.sock';

    public const ADMIN_LISTEN = 'unix/' . self::ADMIN_SOCKET;

    public const SERVER_PATH = '/config/apps/http/servers/' . CaddyInstaller::SERVER;

    public const ROUTES_PATH = self::SERVER_PATH . '/routes';

    public const AFTER_CORESMITH_SITE = self::ROUTES_PATH . '/1';

    public const FIRST_ROUTE = self::ROUTES_PATH . '/0';

    public const POLICIES_PATH = '/config/apps/tls/automation/policies';

    public const FIRST_POLICY = self::POLICIES_PATH . '/0';

    public const THIS_MACHINE_LOCK = 'caddy-config:this-machine';

    public const THIS_MACHINE_PERSIST = '/usr/local/libexec/coresmith/persist-caddy-config';

    private const FORMER_ROUTE = '/^app-[0-9a-z]{26}$/D';

    public const LOCK_SECONDS = 120;

    public const LOCK_WAIT_SECONDS = 60;

    public const STAGED_CONFIG_FILE = '/etc/caddy/caddy-config.staged.json';

    public const LOOPBACK = ['127.0.0.1/32', '::1/128'];

    public const RETRIES = 3;

    public const RETRY_SECONDS = 2;

    private const BUSY_EXIT_CODES = [7, 28, 52, 56];

    private const IDEMPOTENT_METHODS = ['GET', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private readonly CaddyRouteBuilder $builder,
        private readonly RouteConfigValidator $validator,
    ) {}

    public function addSite(SSHConnection $connection, Application $application): void
    {
        $config = $this->buildValidated($application);

        $this->changing($connection, function () use ($connection, $application, $config): void {
            $this->insertSite($connection, $application, $config);
            $this->persistConfig($connection);
        });
    }

    public function updateSite(SSHConnection $connection, Application $application): void
    {
        $config = $this->buildValidated($application);

        $this->changing($connection, function () use ($connection, $application, $config): void {
            $this->request($connection, 'PATCH', '/id/' . CaddyRouteBuilder::routeId($application), $config);
            $this->updatePolicy($connection, $application);
            $this->persistConfig($connection);
        });
    }

    public function putSite(SSHConnection $connection, Application $application): void
    {
        $config = $this->buildValidated($application);
        $path = '/id/' . CaddyRouteBuilder::routeId($application);

        $this->changing($connection, function () use ($connection, $application, $config, $path): void {
            if ($this->exists($connection, $path)) {
                $this->request($connection, 'PATCH', $path, $config);
                $this->updatePolicy($connection, $application);
            } elseif (!$this->adopt($connection, $application, $config)) {
                $this->insertSite($connection, $application, $config);
            }

            $this->forgetFormerRoute($connection, $application);
            $this->persistConfig($connection);
        });
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function config(SSHConnection $connection): ?array
    {
        $config = $this->read($connection, '/config/');

        return is_array($config) ? $config : null;
    }

    public function retryCertificates(SSHConnection $connection): void
    {
        $socket = $connection->server()->caddyAdminOnSocket();
        $read = 'curl -fsS --max-time 30 ' . self::address($socket, '/config/') . ' -o "$f"';
        $load = 'curl -fsS --max-time 60 -X POST ' . self::address($socket, '/load')
            . ' -H ' . escapeshellarg('Content-Type: application/json')
            . ' -H ' . escapeshellarg('Cache-Control: must-revalidate')
            . ' --data-binary @"$f"';

        $this->changing($connection, fn() => $this->script($connection, 'f=$(mktemp) && ' . $read . ' && grep -q \'"apps"\' "$f" && ' . $load . '; s=$?; rm -f "$f"; exit $s'));
    }

    public function closeUnknownHosts(SSHConnection $connection): void
    {
        $this->changing($connection, function () use ($connection): void {
            if (!$this->exists($connection, '/id/' . CaddyInstaller::UNKNOWN_HOSTS_ROUTE)) {
                $this->request($connection, 'POST', self::ROUTES_PATH, CaddyInstaller::unknownHostsRoute(), retry: false);
            }

            $this->persistConfig($connection);
        });
    }

    public function openTimeouts(SSHConnection $connection): void
    {
        $this->changing($connection, function () use ($connection): void {
            $this->request($connection, 'POST', self::SERVER_PATH . '/read_timeout', CaddyInstaller::READ_TIMEOUT, retry: false);
            $this->delete($connection, self::SERVER_PATH . '/write_timeout');
            $this->persistConfig($connection);
        });
    }

    public function trustLoopback(SSHConnection $connection, bool $trust): void
    {
        $this->trustProxies($connection, $trust ? self::LOOPBACK : [], ['Cf-Connecting-Ip', 'X-Forwarded-For']);
    }

    /**
     * @param  list<string>  $ranges
     * @param  list<string>  $headers
     */
    public function trustProxies(SSHConnection $connection, array $ranges, array $headers = ['X-Forwarded-For']): void
    {
        $this->changing($connection, function () use ($connection, $ranges, $headers): void {
            $proxies = $this->read($connection, self::SERVER_PATH . '/trusted_proxies');
            $names = $this->read($connection, self::SERVER_PATH . '/client_ip_headers');

            if ($proxies !== false && $names !== false && $proxies == ($ranges === [] ? null : ['source' => 'static', 'ranges' => $ranges]) && $names === ($ranges === [] ? null : $headers)) {
                return;
            }

            $this->delete($connection, self::SERVER_PATH . '/trusted_proxies');
            $this->delete($connection, self::SERVER_PATH . '/client_ip_headers');

            if ($ranges !== []) {
                $this->request($connection, 'PUT', self::SERVER_PATH . '/trusted_proxies', ['source' => 'static', 'ranges' => $ranges], retry: false);
                $this->request($connection, 'PUT', self::SERVER_PATH . '/client_ip_headers', $headers, retry: false);
            }

            $this->persistConfig($connection);
        });
    }

    /**
     * @param  list<string>  $hosts
     */
    public function putDoor(SSHConnection $connection, ServerFrontDoor $frontDoor, array $hosts): void
    {
        $route = $this->builder->door($frontDoor, $hosts);
        $path = '/id/' . CaddyRouteBuilder::doorRouteId($frontDoor);

        $this->changing($connection, function () use ($connection, $frontDoor, $hosts, $route, $path): void {
            if ($this->exists($connection, $path)) {
                $this->request($connection, 'PATCH', $path, $route);
                $this->updateDoorPolicy($connection, $frontDoor, $hosts);
            } else {
                $this->request($connection, 'PUT', $this->onCoresmithsMachine($connection) ? self::AFTER_CORESMITH_SITE : self::FIRST_ROUTE, $route, retry: false);

                if ($this->writesPolicies($connection)) {
                    $this->request($connection, 'PUT', self::FIRST_POLICY, $this->doorPolicy($frontDoor, $hosts), retry: false);
                }
            }

            $this->persistConfig($connection);
        });
    }

    public function removeDoor(SSHConnection $connection, ServerFrontDoor $frontDoor): void
    {
        $this->changing($connection, function () use ($connection, $frontDoor): void {
            $id = CaddyRouteBuilder::doorRouteId($frontDoor);
            $removed = $this->delete($connection, '/id/' . $id);

            if ($this->writesPolicies($connection)) {
                $removed = $this->delete($connection, '/id/' . $id . '-tls') || $removed;
            }

            if ($removed) {
                $this->persistConfig($connection);
            }
        });
    }

    public function removeSite(SSHConnection $connection, Application $application): void
    {
        $this->changing($connection, function () use ($connection, $application): void {
            $removed = $this->deleteRoute($connection, CaddyRouteBuilder::routeId($application));
            $removed = $this->forgetFormerRoute($connection, $application) || $removed;

            if ($removed) {
                $this->persistConfig($connection);
            }
        });
    }

    public function removeRoute(SSHConnection $connection, string $id): void
    {
        $this->changing($connection, function () use ($connection, $id): void {
            if ($this->deleteRoute($connection, $id)) {
                $this->persistConfig($connection);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function adopt(SSHConnection $connection, Application $application, array $config): bool
    {
        $former = self::formerRoute($application);

        if ($former === null || !$this->exists($connection, '/id/' . $former)) {
            return false;
        }

        $this->request($connection, 'PATCH', '/id/' . $former, $config);

        if (!$this->writesPolicies($connection)) {
            return true;
        }

        try {
            $this->request($connection, 'PATCH', '/id/' . $former . '-tls', $this->policy($application));
        } catch (SSHCommandFailedException $e) {
            if (!$this->missing($e)) {
                throw $e;
            }

            $this->request($connection, 'PUT', self::FIRST_POLICY, $this->policy($application), retry: false);
        }

        return true;
    }

    private static function formerRoute(Application $application): ?string
    {
        $former = $application->former_route_id;

        return is_string($former) && preg_match(self::FORMER_ROUTE, $former) === 1 && $former !== CaddyRouteBuilder::routeId($application) ? $former : null;
    }

    private function forgetFormerRoute(SSHConnection $connection, Application $application): bool
    {
        $former = self::formerRoute($application);

        if ($former === null) {
            return false;
        }

        $removed = $this->delete($connection, '/id/' . $former);
        $removed = $this->delete($connection, '/id/' . $former . '-tls') || $removed;
        $application->forceFill(['former_route_id' => null])->saveQuietly();

        return $removed;
    }

    public function putAddress(SSHConnection $connection, Application $application, string $kind, string $listen): void
    {
        $server = $this->builder->addressServer($application, $listen, $kind);

        $this->changing($connection, function () use ($connection, $application, $kind, $server): void {
            $this->request($connection, 'POST', self::addressPath($application, $kind), $server);
            $this->persistConfig($connection);
        });
    }

    public function removeAddress(SSHConnection $connection, Application $application, string $kind): bool
    {
        $removed = false;

        $this->changing($connection, function () use ($connection, $application, $kind, &$removed): void {
            $removed = $this->exists($connection, self::addressPath($application, $kind)) && $this->delete($connection, self::addressPath($application, $kind));

            if ($removed) {
                $this->persistConfig($connection);
            }
        });

        return $removed;
    }

    /**
     * @param  array<string, mixed>|null  $server
     */
    public function syncAddress(SSHConnection $connection, Application $application, string $kind, ?array $server): void
    {
        $path = self::addressPath($application, $kind);

        $this->changing($connection, function () use ($connection, $path, $server): void {
            $current = $this->read($connection, $path);

            if ($server === null) {
                if (is_array($current) && $this->delete($connection, $path)) {
                    $this->persistConfig($connection);
                }

                return;
            }

            if (is_array($current) && $current == $server) {
                return;
            }

            $this->request($connection, 'POST', $path, $server);
            $this->persistConfig($connection);
        });
    }

    public static function addressPath(Application $application, string $kind): string
    {
        return '/config/apps/http/servers/' . CaddyRouteBuilder::addressServerId($application, $kind);
    }

    public static function policyId(Application $application): string
    {
        return CaddyRouteBuilder::routeId($application) . '-tls';
    }

    public function persistConfig(SSHConnection $connection): void
    {
        $this->script($connection, $this->onCoresmithsMachine($connection) ? self::THIS_MACHINE_PERSIST : self::persistScript($connection->server()->caddyAdminOnSocket()));
    }

    public static function exclusively(Server $server, callable $change): mixed
    {
        if (!$server->runs_coresmith) {
            return $change();
        }

        return Cache::lock(self::THIS_MACHINE_LOCK, self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, $change);
    }

    public static function persistScript(bool $socket): string
    {
        return 'curl -fsS --max-time 30 -X GET ' . self::address($socket, '/config/') . ' > ' . self::STAGED_CONFIG_FILE . ' && mv -f ' . self::STAGED_CONFIG_FILE . ' ' . CaddyInstaller::CONFIG_FILE;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function insertSite(SSHConnection $connection, Application $application, array $config): void
    {
        $this->request($connection, 'PUT', $this->onCoresmithsMachine($connection) ? self::AFTER_CORESMITH_SITE : self::FIRST_ROUTE, $config, retry: false);

        if ($this->writesPolicies($connection)) {
            $this->request($connection, 'PUT', self::FIRST_POLICY, $this->policy($application), retry: false);
        }
    }

    /**
     * @param  list<string>  $hosts
     */
    private function updateDoorPolicy(SSHConnection $connection, ServerFrontDoor $frontDoor, array $hosts): void
    {
        if (!$this->writesPolicies($connection)) {
            return;
        }

        try {
            $this->request($connection, 'PATCH', '/id/' . CaddyRouteBuilder::doorRouteId($frontDoor) . '-tls', $this->doorPolicy($frontDoor, $hosts));
        } catch (SSHCommandFailedException $e) {
            if (!$this->missing($e)) {
                throw $e;
            }

            $this->request($connection, 'PUT', self::FIRST_POLICY, $this->doorPolicy($frontDoor, $hosts), retry: false);
        }
    }

    /**
     * @param  list<string>  $hosts
     * @return array<string, mixed>
     */
    private function doorPolicy(ServerFrontDoor $frontDoor, array $hosts): array
    {
        return CaddyInstaller::appPolicy(CaddyRouteBuilder::doorRouteId($frontDoor), $hosts, CaddyInstaller::issuers(InstanceSetting::get('notification_email')));
    }

    private function updatePolicy(SSHConnection $connection, Application $application): void
    {
        if (!$this->writesPolicies($connection)) {
            return;
        }

        try {
            $this->request($connection, 'PATCH', '/id/' . self::policyId($application), $this->policy($application));
        } catch (SSHCommandFailedException $e) {
            if (!$this->missing($e)) {
                throw $e;
            }

            $this->request($connection, 'PUT', self::FIRST_POLICY, $this->policy($application), retry: false);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function policy(Application $application): array
    {
        return CaddyInstaller::appPolicy(
            CaddyRouteBuilder::routeId($application),
            $this->builder->hosts($application),
            CaddyInstaller::issuers(InstanceSetting::get('notification_email')),
        );
    }

    private function deleteRoute(SSHConnection $connection, string $id): bool
    {
        $removed = $this->delete($connection, '/id/' . $id);

        if ($this->writesPolicies($connection)) {
            $removed = $this->delete($connection, '/id/' . $id . '-tls') || $removed;
        }

        return $removed;
    }

    private function delete(SSHConnection $connection, string $path): bool
    {
        try {
            $this->request($connection, 'DELETE', $path);
        } catch (SSHCommandFailedException $e) {
            if ($this->missing($e)) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    private function onCoresmithsMachine(SSHConnection $connection): bool
    {
        return (bool) $connection->server()->runs_coresmith;
    }

    private function writesPolicies(SSHConnection $connection): bool
    {
        return $connection->server()->installedByCoresmith();
    }

    private function changing(SSHConnection $connection, callable $change): void
    {
        self::exclusively($connection->server(), $change);
    }

    private function script(SSHConnection $connection, string $script): void
    {
        $this->run($connection, 'sh -c ' . escapeshellarg($script));
    }

    private function exists(SSHConnection $connection, string $path): bool
    {
        try {
            $this->run($connection, $this->curl($connection->server(), 'GET', $path) . ' >/dev/null');

            return true;
        } catch (SSHCommandFailedException $e) {
            if ($this->missing($e)) {
                return false;
            }

            throw $e;
        }
    }

    private function missing(SSHCommandFailedException $e): bool
    {
        return str_contains($e->output(), 'returned error: 404');
    }

    private function run(SSHConnection $connection, string $command, bool $retry = true): SSHResult
    {
        for ($attempt = 0; ; $attempt++) {
            $result = $connection->execute($command, sudo: true);

            if ($result->successful() || !$retry || $attempt >= self::RETRIES || !$this->busy($result)) {
                return $result->throw();
            }

            Sleep::for(self::RETRY_SECONDS)->seconds();
        }
    }

    private function busy(SSHResult $result): bool
    {
        return in_array($result->exitCode, self::BUSY_EXIT_CODES, true)
            || preg_match('/returned error: 5\d\d/', $result->output) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildValidated(Application $application): array
    {
        $config = $this->builder->build($application);

        $this->validator->validate($config, $application);

        return $config;
    }

    public static function probe(Server $server, int $timeout = 10): string
    {
        return self::probeAt($server->caddyAdminOnSocket(), $timeout);
    }

    public static function probeAt(bool $socket, int $timeout = 10): string
    {
        return 'curl -fsS --max-time ' . $timeout . ' ' . self::address($socket, '/config/') . ' >/dev/null';
    }

    public static function address(bool $socket, string $path): string
    {
        if ($socket) {
            return '--unix-socket ' . self::ADMIN_SOCKET . ' ' . escapeshellarg('http://localhost' . $path);
        }

        return escapeshellarg(self::ADMIN_ORIGIN . $path) . ' -H ' . escapeshellarg('Origin: ' . self::ADMIN_ORIGIN);
    }

    /**
     * @param  array<string, mixed>|string|null  $payload
     */
    private function read(SSHConnection $connection, string $path): mixed
    {
        $result = $connection->execute($this->curl($connection->server(), 'GET', $path), sudo: true);

        try {
            return $result->successful() ? json_decode(trim($result->output), true, 512, JSON_THROW_ON_ERROR) : false;
        } catch (JsonException) {
            return false;
        }
    }

    private function request(SSHConnection $connection, string $method, string $path, array|string|null $payload = null, ?bool $retry = null): void
    {
        $this->run($connection, $this->curl($connection->server(), $method, $path, $payload), retry: $retry ?? in_array($method, self::IDEMPOTENT_METHODS, true));
    }

    /**
     * @param  array<string, mixed>|string|null  $payload
     */
    private function curl(Server $server, string $method, string $path, array|string|null $payload = null): string
    {
        $command = 'curl -fsS --max-time 30 -X ' . $method . ' ' . self::address($server->caddyAdminOnSocket(), $path);

        if ($payload !== null) {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $command .= ' -H ' . escapeshellarg('Content-Type: application/json') . ' -d ' . escapeshellarg($json);
        }

        return $command;
    }
}
