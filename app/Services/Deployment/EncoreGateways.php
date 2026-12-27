<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Models\Application;
use App\Services\Detection\Blocker;
use App\Stacks\EncoreGateway;
use App\Stacks\GoTooling;

final readonly class EncoreGateways
{
    public function __construct(private EncoreServices $services) {}

    /**
     * @param  list<array{service: string, path: string, service_path?: string}>|null  $own
     * @return list<array{service: string, path: string, service_path?: string}>
     */
    public function routes(Application $gateway, ?array $own = null): array
    {
        $routes = [];

        foreach ($this->merged($gateway, $own) as $route) {
            if ($this->clash($routes, $route) === null) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    /**
     * @param  list<array{service: string, path: string, service_path?: string}>  $own
     */
    public function problem(Application $gateway, array $own): ?Blocker
    {
        $name = EncoreServices::name($gateway);
        $seen = [];

        foreach ($this->merged($gateway, $own) as $route) {
            $blocker = $route['service'] === $name
                ? new Blocker('framework', "The gateway routes {$route['path']} to {$name}, its own service, which serves only the gateway.", 'Route the path to the service that serves it.')
                : $this->unreachable($gateway, $route);

            if ($blocker !== null) {
                return $blocker;
            }

            $other = $this->clash($seen, $route);

            if ($other !== null && !self::same($other, $route)) {
                return new Blocker('framework', "The gateway has two routes it can't tell apart: {$other['path']} to {$other['service']} and {$route['path']} to {$route['service']}.", 'Give one a different public path with "src" and "dst", or remove one.');
            }

            $seen[] = $route;
        }

        return null;
    }

    public function host(Application $looker, string $name): ?Application
    {
        $target = $this->services->target($looker, $name);
        $encore = $target === null ? null : self::encore($target);

        return $target !== null && ($encore === null || $encore['gateway'] !== null) ? $target : null;
    }

    /**
     * @return list<string>
     */
    public function origins(Application $gateway): array
    {
        $urls = $this->urls($gateway);

        return [...($urls === [] ? ['http://127.0.0.1:' . (int) $gateway->base_port] : $urls), '*'];
    }

    /**
     * @return list<string>
     */
    public function addresses(Application $looker, ?Application $gateway): array
    {
        if ($gateway === null) {
            return [EncoreServices::UNREACHABLE];
        }

        $urls = $this->urls($gateway);

        return $urls !== [] ? $urls : [$this->services->url($looker, $gateway) ?? EncoreServices::UNREACHABLE];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function encore(Application $application): ?array
    {
        return GoTooling::fromArray(((array) $application->stack)['language_tooling'] ?? null)?->encore;
    }

    /**
     * @param  list<array{service: string, path: string, service_path?: string}>|null  $own
     * @return list<array{service: string, path: string, service_path?: string}>
     */
    private function merged(Application $gateway, ?array $own): array
    {
        $name = EncoreServices::name($gateway);
        $routes = [];

        foreach ($own ?? (self::encore($gateway)['gateway']['routes'] ?? []) as $route) {
            if (!in_array($route, $routes, true)) {
                $routes[] = $route;
            }
        }

        foreach ($this->services->siblings($gateway) as $service) {
            $serviceName = EncoreServices::name($service);

            if ($serviceName === null || $this->services->target($gateway, $serviceName)?->is($service) !== true) {
                continue;
            }

            foreach (self::encore($service)['expose'] ?? [] as $rule) {
                $route = ['service' => $serviceName, 'path' => $rule['path'], ...(isset($rule['service_path']) ? ['service_path' => $rule['service_path']] : [])];

                if ($rule['gateway'] === $name && !in_array($route, $routes, true)) {
                    $routes[] = $route;
                }
            }
        }

        return $routes;
    }

    /**
     * @param  list<array{service: string, path: string, service_path?: string}>  $routes
     * @param  array{service: string, path: string, service_path?: string}  $route
     * @return array{service: string, path: string, service_path?: string}|null
     */
    private function clash(array $routes, array $route): ?array
    {
        foreach ($routes as $other) {
            if (EncoreGateway::shape($other['path']) === EncoreGateway::shape($route['path'])) {
                return $other;
            }
        }

        return null;
    }

    /**
     * @param  array{service: string, path: string, service_path?: string}  $one
     * @param  array{service: string, path: string, service_path?: string}  $other
     */
    private static function same(array $one, array $other): bool
    {
        return $one['service'] === $other['service'] && EncoreGateway::shape($one['service_path'] ?? $one['path']) === EncoreGateway::shape($other['service_path'] ?? $other['path']);
    }

    /**
     * @param  array{service: string, path: string, service_path?: string}  $route
     */
    private function unreachable(Application $gateway, array $route): ?Blocker
    {
        $service = $route['service'];
        $target = $this->services->target($gateway, $service);
        $tied = $this->services->tied($gateway, $service);

        return match (true) {
            $target === null => new Blocker('framework', "The gateway routes {$route['path']} to {$service}, and no app on this team is the {$service} service from this repository.", "Add {$service} as an app from this repository, with Folder set to its folder, then deploy again."),
            $tied !== [] => new Blocker('framework', "The gateway routes {$route['path']} to {$service}, and more than one app on this team is that service from " . ($gateway->repository_branch === null ? 'this repository' : "this repository's {$gateway->repository_branch} branch") . ': ' . collect($tied)->map->name->join(', ', ' and ') . '.', 'Remove one, or run it from another branch.'),
            $this->services->url($gateway, $target) === null => new Blocker('framework', "The gateway routes {$route['path']} to {$service}, which runs on another server and has no domain, so the gateway can't reach it.", "Give {$target->name} a domain, or move it to the same server as the gateway."),
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function urls(Application $gateway): array
    {
        return array_values(array_map(fn(string $domain): string => "https://{$domain}", array_filter($gateway->allDomains(), fn(string $domain): bool => !str_starts_with($domain, '*.'))));
    }
}
