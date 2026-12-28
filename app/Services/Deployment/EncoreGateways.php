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
use App\Stacks\OpenApiHeaders;

final readonly class EncoreGateways
{
    private const MAX_HEADERS = 100;

    public function __construct(private EncoreServices $services) {}

    /**
     * @param  list<array{service: string, path: string, service_path?: string}>|null  $own
     * @return list<array{service: string, path: string, service_path?: string}>
     */
    public function routes(Application $gateway, ?array $own = null, ?string $name = null): array
    {
        $routes = [];

        foreach ($this->entries($gateway, $own, $name) as [$route]) {
            if ($this->clash($routes, $route) === null) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    /**
     * @param  list<array{service: string, path: string, service_path?: string}>  $own
     */
    public function problem(Application $gateway, array $own, ?string $name = null): ?Blocker
    {
        $name ??= EncoreServices::name($gateway);
        $seen = [];

        foreach ($this->entries($gateway, $own, $name) as [$route]) {
            $blocker = $route['service'] === $name
                ? new Blocker('framework', "The gateway routes {$route['path']} to {$name}, its own service, which serves only the gateway.", 'Route the path to the service that serves it.')
                : $this->unreachable($gateway, $route);

            if ($blocker !== null) {
                return $blocker;
            }

            $other = $this->clash($seen, $route);

            if ($other !== null && !self::same($other, $route)) {
                return new Blocker('framework', "The gateway has two routes it can't tell apart: {$other['path']} to {$other['service']} and {$route['path']} to {$route['service']}.", 'Give one a different public path with "src" and "dst", in its gateway section or its service\'s encore.service.json, or remove one.');
            }

            $seen[] = $route;
        }

        return null;
    }

    /**
     * @param  list<array{gateway: string, path: string, service_path?: string}>  $expose
     */
    public function clashes(Application $service, array $expose, string $name): ?Blocker
    {
        foreach (array_values(array_unique(array_column($expose, 'gateway'))) as $gatewayName) {
            $gateway = $this->host($service, $gatewayName);

            if ($gateway === null || self::encore($gateway) === null || !self::sameBranch($gateway, $service)) {
                continue;
            }

            $others = array_values(array_map(fn(array $entry): array => $entry[0], array_filter($this->entries($gateway, null, null), fn(array $entry): bool => $entry[1] !== $service->getKey())));

            foreach ($expose as $rule) {
                if ($rule['gateway'] !== $gatewayName) {
                    continue;
                }

                $route = ['service' => $name, 'path' => $rule['path'], ...(isset($rule['service_path']) ? ['service_path' => $rule['service_path']] : [])];
                $other = $this->clash($others, $route);

                if ($other !== null && !self::same($other, $route)) {
                    return new Blocker('framework', "This service exposes {$route['path']} on the gateway {$gatewayName}, which already routes {$other['path']} to {$other['service']}.", 'Give it a different public path with "src" and "dst", or remove the rule.');
                }
            }
        }

        return null;
    }

    public function lookup(Application $looker, string $name): ?Blocker
    {
        $gateway = $this->host($looker, $name);
        $tied = $gateway === null || $gateway->is($looker) ? [] : $this->services->tied($looker, $name);

        return match (true) {
            $gateway === null => new Blocker('framework', "This service looks up the gateway {$name}, and no app on this team from this repository hosts it.", "Add the service that hosts {$name} as an app, with Folder set to its folder, then deploy again."),
            $tied !== [] => new Blocker('framework', "This service looks up the gateway {$name}, and more than one app on this team hosts it from " . ($looker->repository_branch === null ? 'this repository' : "this repository's {$looker->repository_branch} branch") . ': ' . collect($tied)->map->name->join(', ', ' and ') . '.', 'Remove one, or run it from another branch.'),
            $this->addresses($looker, $gateway) === [EncoreServices::UNREACHABLE] => new Blocker('framework', "This service looks up the gateway {$name}, which runs on another server and has no domain, so the service can't reach it.", "Give {$gateway->name} a domain, or move it to the same server as this service."),
            default => null,
        };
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
     * @param  array<string, mixed>  $settings
     * @param  list<array{service: string, path: string, service_path?: string}>  $routes
     * @param  array{allow_headers: bool, expose_headers: bool}  $auto
     * @return array<string, mixed>
     */
    public function settings(Application $gateway, array $settings, array $routes, array $auto): array
    {
        $request = [];
        $response = [];

        foreach ($auto['allow_headers'] || $auto['expose_headers'] ? $routes : [] as $route) {
            $target = $this->services->target($gateway, $route['service']);

            foreach ($target === null ? [] : (self::encore($target)['headers'] ?? []) as $endpoint) {
                if (OpenApiHeaders::covers($route['service_path'] ?? $route['path'], $endpoint['path'])) {
                    OpenApiHeaders::collect($request, $endpoint['request'], self::MAX_HEADERS);
                    OpenApiHeaders::collect($response, $endpoint['response'], self::MAX_HEADERS);
                }
            }
        }

        $cors = is_array($settings['cors'] ?? null) ? $settings['cors'] : [];

        foreach (['allow_headers' => $auto['allow_headers'] ? $request : [], 'expose_headers' => $auto['expose_headers'] ? $response : []] as $key => $found) {
            $own = is_array($cors[$key] ?? null) ? $cors[$key] : [];
            $taken = array_map(fn(mixed $name): string => strtolower((string) $name), $own);
            $added = array_values(array_filter(array_map(strval(...), array_keys($found)), fn(string $name): bool => !in_array($name, $taken, true)));

            if ($added !== []) {
                $cors[$key] = array_slice([...$own, ...$added], 0, self::MAX_HEADERS);
            }
        }

        return $cors === [] ? $settings : [...$settings, 'cors' => $cors];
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
     * @return list<array{0: array{service: string, path: string, service_path?: string}, 1: int|string|null}>
     */
    private function entries(Application $gateway, ?array $own, ?string $name): array
    {
        $name ??= EncoreServices::name($gateway);
        $entries = [];

        foreach ($own ?? (self::encore($gateway)['gateway']['routes'] ?? []) as $route) {
            $entries[] = [$route, null];
        }

        foreach ($this->services->siblings($gateway) as $service) {
            $serviceName = EncoreServices::name($service);

            if ($serviceName === null || !self::sameBranch($service, $gateway) || $this->services->target($gateway, $serviceName)?->is($service) !== true) {
                continue;
            }

            foreach (self::encore($service)['expose'] ?? [] as $rule) {
                if ($rule['gateway'] === $name) {
                    $entries[] = [['service' => $serviceName, 'path' => $rule['path'], ...(isset($rule['service_path']) ? ['service_path' => $rule['service_path']] : [])], $service->getKey()];
                }
            }
        }

        $unique = [];

        foreach ($entries as $entry) {
            if (!in_array($entry[0], array_column($unique, 0), true)) {
                $unique[] = $entry;
            }
        }

        return $unique;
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

    private static function sameBranch(Application $one, Application $other): bool
    {
        return $one->repository_branch === null || $other->repository_branch === null || $one->repository_branch === $other->repository_branch;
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
            $this->services->url($gateway, $target) === null => new Blocker('framework', "The gateway routes {$route['path']} to {$service}, which runs on another server and has no domain, so the gateway can't reach it.", "Move {$target->name} to the gateway's server. Giving it a domain also works, but then all of its endpoints are public, outside the gateway."),
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public static function urls(Application $gateway): array
    {
        return array_values(array_map(fn(string $domain): string => "https://{$domain}", array_filter($gateway->allDomains(), fn(string $domain): bool => !str_starts_with($domain, '*.'))));
    }
}
