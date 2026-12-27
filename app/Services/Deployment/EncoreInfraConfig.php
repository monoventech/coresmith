<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Deployment;

use App\Enums\DatabaseType;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Services\Database\DatabaseConnections;
use App\Stacks\GoFrameworks;
use App\Stacks\GoTooling;
use Illuminate\Support\Collection;

final readonly class EncoreInfraConfig
{
    public function __construct(private DatabaseConnections $connections, private EnvironmentFile $environment, private EncoreServices $services) {}

    /**
     * @param  array<string, mixed>|null  $stack
     * @return array{postgres: ?string, migrations: ?string, redis: ?string, secrets: list<string>}|null
     */
    public static function declared(Application $application, ?array $stack = null): ?array
    {
        $stack ??= (array) $application->stack;
        $encore = $application->framework === GoFrameworks::ENCORE ? GoTooling::fromArray($stack['language_tooling'] ?? null)?->encore : null;

        return $encore === null || ($encore['postgres'] === null && $encore['redis'] === null && $encore['secrets'] === [] && $encore['calls'] === []) ? null : $encore;
    }

    /**
     * @param  array<string, mixed>|null  $stack
     * @return array<string, mixed>|null
     */
    public function for(Application $application, ?array $stack = null, ?string $environment = null): ?array
    {
        $encore = self::declared($application, $stack);

        if ($encore === null) {
            return null;
        }

        $databases = $application->databases()->get();
        $variables = $this->environment->parse($environment ?? (string) $application->env_variables);
        $postgres = $this->connected($application, $databases, DatabaseType::Postgresql, $variables['DATABASE_URL'] ?? null);
        $redis = $this->connected($application, $databases, DatabaseType::Redis, $variables['REDIS_URL'] ?? null);
        $config = ['metadata' => ['app_id' => (string) $application->slug, 'env_name' => 'production', 'env_type' => 'production'], ...$this->calls($application, $encore['calls'])];

        if ($encore['postgres'] !== null && $postgres !== null) {
            [$host, $port, $password] = $this->connections->address($application, $postgres);
            $config['sql_servers'] = [['host' => "{$host}:{$port}", 'tls_config' => ['disabled' => true], 'databases' => [$encore['postgres'] => ['name' => (string) $postgres->name, 'username' => (string) $postgres->db_user, 'password' => $password]]]];
        }

        if ($encore['redis'] !== null && $redis !== null) {
            [$host, $port, $password] = $this->connections->address($application, $redis);
            $config['redis'] = [$encore['redis'] => ['host' => "{$host}:{$port}", 'tls_config' => ['disabled' => true], ...($password === '' ? [] : ['auth' => ['type' => 'auth_string', 'auth_string' => $password]])]];
        }

        $secrets = array_intersect_key($variables, array_flip($encore['secrets']));

        return $secrets === [] ? $config : [...$config, 'secrets' => $secrets];
    }

    /**
     * @param  list<string>  $calls
     * @return array<string, mixed>
     */
    private function calls(Application $application, array $calls): array
    {
        if ($calls === []) {
            return [];
        }

        $discovery = [];

        foreach ($calls as $name) {
            $target = $this->services->target($application, $name);
            $discovery[$name] = ['base_url' => ($target === null ? null : $this->services->url($application, $target)) ?? EncoreServices::UNREACHABLE];
        }

        $service = EncoreServices::name($application);

        return [...($service === null ? [] : ['hosted_services' => [$service]]), 'service_discovery' => $discovery];
    }

    /**
     * @param  Collection<int, ManagedDatabase>  $databases
     */
    private function connected(Application $application, Collection $databases, DatabaseType $type, ?string $url): ?ManagedDatabase
    {
        $candidates = $databases->filter(fn(ManagedDatabase $database): bool => $database->type === $type)->values();

        return $candidates->first(function (ManagedDatabase $database) use ($application, $url): bool {
            [$host, $port] = $this->connections->address($application, $database);

            return $url !== null && $this->connections->url($database, $host, $port) === $url;
        }) ?? $candidates->first();
    }
}
