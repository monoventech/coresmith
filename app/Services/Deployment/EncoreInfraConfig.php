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
    public function __construct(private DatabaseConnections $connections, private EnvironmentFile $environment, private EncoreServices $services, private EncoreGateways $gateways, private EncoreBrokers $brokers, private EncoreFrontends $frontends) {}

    /**
     * @param  array<string, mixed>|null  $stack
     * @return array<string, mixed>|null
     */
    public static function declared(Application $application, ?array $stack = null): ?array
    {
        $stack ??= (array) $application->stack;
        $encore = $application->framework === GoFrameworks::ENCORE ? GoTooling::fromArray($stack['language_tooling'] ?? null)?->encore : null;

        return $encore === null || ($encore['postgres'] === null && $encore['redis'] === null && $encore['secrets'] === [] && $encore['calls'] === [] && $encore['gateway'] === null && $encore['gateways'] === [] && $encore['buckets'] === [] && $encore['pubsub']['topics'] === [] && $encore['frontends'] === [] && $encore['workers'] === []) ? null : $encore;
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
        $config = ['metadata' => ['app_id' => (string) $application->slug, 'env_name' => 'production', 'env_type' => 'production'], ...$this->services($application, $encore)];

        if ($encore['postgres'] !== null && $postgres !== null) {
            [$host, $port, $password] = $this->connections->address($application, $postgres);
            $config['sql_servers'] = [['host' => "{$host}:{$port}", 'tls_config' => ['disabled' => true], 'databases' => [$encore['postgres'] => ['name' => (string) $postgres->name, 'username' => (string) $postgres->db_user, 'password' => $password]]]];
        }

        if ($encore['redis'] !== null && $redis !== null) {
            [$host, $port, $password] = $this->connections->address($application, $redis);
            $config['redis'] = [$encore['redis'] => ['host' => "{$host}:{$port}", 'tls_config' => ['disabled' => true], ...($password === '' ? [] : ['auth' => ['type' => 'auth_string', 'auth_string' => $password]])]];
        }

        $bucket = $encore['buckets'] === [] ? null : $application->bucket()->first();

        if ($bucket !== null) {
            $config['object_storage'] = [[
                'type' => 's3',
                'region' => (string) $bucket->region,
                ...($bucket->endpoint === null ? [] : ['endpoint' => (string) $bucket->endpoint]),
                'access_key_id' => (string) $bucket->access_key_id,
                'secret_access_key' => (string) $bucket->secret_access_key,
                'buckets' => array_combine($encore['buckets'], array_map(function (string $declared) use ($application, $bucket): array {
                    $folder = $bucket->folder($application, $declared);

                    return ['name' => (string) $bucket->bucket, 'key_prefix' => $folder, ...($bucket->public_base_url === null ? [] : ['public_base_url' => rtrim((string) $bucket->public_base_url, '/') . '/' . rtrim($folder, '/')])];
                }, $encore['buckets'])),
            ]];
        }

        $broker = $encore['pubsub']['topics'] === [] ? null : $this->brokers->for($application);

        if ($broker !== null) {
            $subscriptions = fn(string $topic): object => (object) collect($encore['pubsub']['subscriptions'])
                ->where('topic', $topic)
                ->mapWithKeys(fn(array $subscription): array => [$subscription['name'] => ['name' => $subscription['name']]])
                ->all();

            $config['pubsub'] = [[
                'type' => 'nsq',
                'hosts' => ['127.0.0.1:' . $broker->port],
                'topics' => array_combine($encore['pubsub']['topics'], array_map(fn(string $topic): array => ['name' => $topic, 'subscriptions' => $subscriptions($topic)], $encore['pubsub']['topics'])),
            ]];
        }

        $stops = array_filter(array_column($encore['workers'], 'stop'));

        if ($stops !== []) {
            $config['graceful_shutdown'] = ['total' => max($stops)];
        }

        $secrets = array_intersect_key($variables, array_flip($encore['secrets']));

        return $secrets === [] ? $config : [...$config, 'secrets' => $secrets];
    }

    /**
     * @param  array<string, mixed>  $encore
     * @return array<string, mixed>
     */
    private function services(Application $application, array $encore): array
    {
        $service = $encore['service'] ?? EncoreServices::name($application);
        $hosted = $encore['gateway'] !== null && $service !== null;
        $discovery = [];
        $gateways = [];

        foreach ($encore['calls'] as $name) {
            $discovery[$name] = $hosted ? ['base_url' => EncoreDispatcher::url($application, $name)] : $this->address($application, $name);
        }

        if ($hosted) {
            $routes = $this->gateways->routes($application, $encore['gateway']['routes'], $service);

            foreach ($routes as $route) {
                $discovery[$route['service']] ??= ['base_url' => EncoreDispatcher::url($application, $route['service'])];
            }

            $gateways[$service] = [
                'origins' => $this->gateways->origins($application),
                'routes' => array_map(fn(array $route): array => ['path' => $route['path'], 'service' => $route['service'], ...(isset($route['service_path']) ? ['service_path' => $route['service_path']] : [])], $routes),
                ...$this->credentialed($this->gateways->settings($application, $encore['gateway']['settings'], $routes, $encore['gateway']['auto']), $this->frontends->origins($application, $service)),
            ];
        }

        foreach ($encore['gateways'] as $name) {
            $gateways[$name] ??= ['origins' => $this->gateways->addresses($application, $this->gateways->host($application, $name))];
        }

        $frontends = [];

        foreach ($encore['frontends'] as $name) {
            $frontend = $this->frontends->find($application, $name);
            $origins = $frontend === null ? [] : EncoreGateways::urls($frontend);
            $frontends[$name] = ['origins' => $origins === [] ? [EncoreServices::UNREACHABLE] : $origins];
        }

        return [
            ...($frontends === [] ? [] : ['frontends' => $frontends]),
            ...($service !== null && ($encore['calls'] !== [] || $hosted) ? ['hosted_services' => [$service]] : []),
            ...($hosted ? ['hosted_gateways' => [$service]] : []),
            ...($gateways === [] ? [] : ['gateways' => $gateways]),
            ...($discovery === [] ? [] : ['service_discovery' => $discovery]),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $origins
     * @return array<string, mixed>
     */
    private function credentialed(array $settings, array $origins): array
    {
        if ($origins === []) {
            return $settings;
        }

        $cors = is_array($settings['cors'] ?? null) ? $settings['cors'] : [];
        $own = is_array($cors['allow_origins_with_credentials'] ?? null) ? $cors['allow_origins_with_credentials'] : [];

        return [...$settings, 'cors' => [...$cors, 'allow_origins_with_credentials' => array_values(array_unique([...$own, ...$origins]))]];
    }

    /**
     * @return array{base_url: string}
     */
    private function address(Application $application, string $name): array
    {
        $target = $this->services->target($application, $name);

        return ['base_url' => ($target === null ? null : $this->services->url($application, $target)) ?? EncoreServices::UNREACHABLE];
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
