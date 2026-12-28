<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Models\Application;
use App\Services\Caddy\CaddyApiClient;
use App\Services\Caddy\CaddyRouteBuilder;
use App\Services\SafeName;
use App\Services\SSH\SSHConnection;
use App\Stacks\GoFrameworks;
use App\Stacks\GoTooling;

final readonly class EncoreDispatcher
{
    public const KIND = 'encore';

    public const OFFSET = 9;

    public const GRPC = ['header_regexp' => ['Content-Type' => ['pattern' => '^application/grpc($|\\+|;)']]];

    public function __construct(private EncoreServices $services, private EncoreGateways $gateways, private CaddyApiClient $caddy) {}

    public static function url(Application $gateway, string $service): string
    {
        return 'http://127.0.0.1:' . ((int) $gateway->base_port + self::OFFSET) . '/' . $service;
    }

    /**
     * @return list<string>|null
     */
    public function services(Application $gateway): ?array
    {
        $encore = $gateway->framework === GoFrameworks::ENCORE ? EncoreGateways::encore($gateway) : null;

        if ($encore === null || $encore['gateway'] === null) {
            return null;
        }

        return array_values(array_unique([...$encore['calls'], ...array_column($this->gateways->routes($gateway, $encore['gateway']['routes'], $encore['service'] ?? EncoreServices::name($gateway)), 'service')]));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function server(Application $gateway): ?array
    {
        $names = $this->services($gateway);

        if ($names === null) {
            return null;
        }

        $handlers = array_map(fn(string $name): array => $this->handler($gateway, $name, false), $names);
        $grpc = array_map(fn(string $name): array => $this->handler($gateway, $name, true), $names);
        $byHeader = fn(string $name, bool $grpc): array => [['header' => ['X-Encore-Service' => [$name]], ...($grpc ? self::GRPC : [])]];
        $byPath = fn(string $name, bool $grpc): array => [['path' => ["/{$name}", "/{$name}/*"], ...($grpc ? self::GRPC : [])]];

        return [
            '@id' => CaddyRouteBuilder::addressServerId($gateway, self::KIND),
            'listen' => ['127.0.0.1:' . ((int) $gateway->base_port + self::OFFSET)],
            'protocols' => ['h1', 'h2c'],
            'automatic_https' => ['disable' => true],
            'trusted_proxies' => ['source' => 'static', 'ranges' => ['127.0.0.1/32', '::1/128']],
            'routes' => [
                ...array_map(fn(string $name, array $handler): array => ['match' => $byHeader($name, true), 'handle' => [$handler], 'terminal' => true], $names, $grpc),
                ...array_map(fn(string $name, array $handler): array => ['match' => $byHeader($name, false), 'handle' => [$handler], 'terminal' => true], $names, $handlers),
                ...array_map(fn(string $name, array $handler): array => ['match' => $byPath($name, true), 'handle' => [['handler' => 'rewrite', 'strip_path_prefix' => "/{$name}"], $handler], 'terminal' => true], $names, $grpc),
                ...array_map(fn(string $name, array $handler): array => ['match' => $byPath($name, false), 'handle' => [['handler' => 'rewrite', 'strip_path_prefix' => "/{$name}"], $handler], 'terminal' => true], $names, $handlers),
                ['handle' => [['handler' => 'static_response', 'status_code' => 404]]],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $stack
     */
    public function sync(SSHConnection $connection, Application $application): void
    {
        $server = $this->server($application);

        if ($server !== null) {
            $this->caddy->syncAddress($connection, $application, self::KIND, $server);
        }
    }

    /**
     * @param  array<string, mixed>  $previous
     */
    public function deployed(SSHConnection $connection, Application $application, array $previous): void
    {
        $server = $this->server($application);

        if ($server !== null || self::hosted($previous)) {
            $this->caddy->syncAddress($connection, $application, self::KIND, $server);
        }
    }

    /**
     * @param  array<string, mixed>  $stack
     */
    public static function hosted(array $stack): bool
    {
        return (GoTooling::fromArray($stack['language_tooling'] ?? null)?->encore['gateway'] ?? null) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    private function handler(Application $gateway, string $name, bool $grpc): array
    {
        $target = $this->services->target($gateway, $name);
        $address = $target === null ? null : $this->services->url($gateway, $target);

        if ($address === null) {
            return ['handler' => 'static_response', 'status_code' => 502, 'body' => "Coresmith can't reach the {$name} service."];
        }

        if (str_starts_with($address, 'http://127.0.0.1:')) {
            return ['handler' => 'reverse_proxy', ...($grpc ? ['transport' => ['protocol' => 'http', 'versions' => ['h2c', '2']]] : []), 'upstreams' => [['dial' => substr($address, strlen('http://'))]]];
        }

        $domain = SafeName::assertDomain(substr($address, strlen('https://')));

        return ['handler' => 'reverse_proxy', 'headers' => ['request' => ['set' => ['Host' => [$domain]]]], 'transport' => ['protocol' => 'http', 'tls' => ['server_name' => $domain], ...($grpc ? ['versions' => ['2']] : [])], 'upstreams' => [['dial' => "{$domain}:443"]]];
    }
}
