<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Caddy;

use App\Models\Application;
use App\Services\SSH\SSHConnection;

final readonly class StaleSites
{
    private const APP_ROUTE = '/^app-([0-9a-z]{26})$/D';

    public function __construct(private CaddyApiClient $caddy) {}

    /**
     * @return list<string>
     */
    public function clear(SSHConnection $connection): array
    {
        $found = $this->appRoutes($this->caddy->config($connection) ?? []);

        if ($found === []) {
            return [];
        }

        $applications = Application::withTrashed()->whereIn('id', array_keys($found))->get()->keyBy(fn(Application $application): string => (string) $application->getKey());
        $hosts = [];

        foreach ($found as $id => $names) {
            $application = $applications->get($id);

            if ($application instanceof Application && !$application->trashed()) {
                continue;
            }

            if ($application instanceof Application) {
                $this->caddy->removeSite($connection, $application);
            } else {
                $this->caddy->removeRoute($connection, CaddyRouteBuilder::routeIdFor($id));
            }

            $hosts = [...$hosts, ...$names];
        }

        return array_values(array_unique($hosts));
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @return array<string, list<string>>
     */
    private function appRoutes(array $config): array
    {
        $found = [];

        foreach ((array) ($config['apps']['http']['servers'] ?? []) as $server) {
            foreach ((array) (is_array($server) ? ($server['routes'] ?? []) : []) as $route) {
                if (is_array($route) && is_string($route['@id'] ?? null) && preg_match(self::APP_ROUTE, $route['@id'], $matches) === 1) {
                    $found[$matches[1]] = [...($found[$matches[1]] ?? []), ...self::hosts($route)];
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<array-key, mixed>  $route
     * @return list<string>
     */
    private static function hosts(array $route): array
    {
        $hosts = [];

        foreach ((array) ($route['match'] ?? []) as $match) {
            foreach ((array) (is_array($match) ? ($match['host'] ?? []) : []) as $host) {
                if (is_string($host)) {
                    $hosts[] = strtolower($host);
                }
            }
        }

        return $hosts;
    }
}
