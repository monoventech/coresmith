<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Deployment\CronExpression;

final readonly class GoTooling
{
    public const PACKAGE = '~^(?:\.|[A-Za-z0-9_][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_][A-Za-z0-9_.-]*)*)\z~';

    public const BINARY = '/^[A-Za-z0-9_][A-Za-z0-9_.-]*\z/';

    public const FLAG = '/^--?[a-z][\w-]*=(?:127\.0\.0\.1:)?\$\{PORT\}\z/';

    public const TEMPL = '/^(?:tool|v\d+\.\d+\.\d+(?:-[\w.]+)?)\z/';

    public const VERSION = '/^v\d+\.\d+\.\d+(?:-[\w.]+)?\z/';

    public const ENCORE_NAME = '/^[a-z][a-z0-9_-]{0,62}\z/';

    public const ENCORE_SECRET = '/^[A-Za-z][A-Za-z0-9_]{0,127}\z/';

    public const ENCORE_JOB = '/^[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    public const ENCORE_PATH = '~^/[A-Za-z0-9/_.\~-]*\z~';

    /**
     * @param  array<string, string>  $mains
     * @param  array<string, string>  $listen
     */
    public function __construct(
        public array $mains,
        public ?string $web,
        public bool $vendored,
        public ?string $templ,
        public array $listen,
        public ?string $flag,
        public bool $grpc,
        public ?string $goose,
        public ?array $encore = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): ?self
    {
        if (!is_array($data) || !is_array($data['mains'] ?? null)) {
            return null;
        }

        $mains = [];

        foreach ($data['mains'] as $package => $binary) {
            if (is_string($package) && is_string($binary) && preg_match(self::PACKAGE, $package) === 1 && !str_contains($package, '..') && preg_match(self::BINARY, $binary) === 1) {
                $mains[$package] = $binary;
            }
        }

        $web = is_string($data['web'] ?? null) && isset($mains[$data['web']]) ? $data['web'] : null;
        $listen = array_filter((array) ($data['listen'] ?? []), fn(mixed $kind, int|string $name): bool => is_string($name) && isset(GoSource::VARIABLES[$name]) && $kind === GoSource::VARIABLES[$name], ARRAY_FILTER_USE_BOTH);
        $flag = is_string($data['flag'] ?? null) && preg_match(self::FLAG, $data['flag']) === 1 ? $data['flag'] : null;
        $templ = is_string($data['templ'] ?? null) && preg_match(self::TEMPL, $data['templ']) === 1 ? $data['templ'] : null;
        $goose = is_string($data['goose'] ?? null) && preg_match(self::VERSION, $data['goose']) === 1 ? $data['goose'] : null;

        return new self($mains, $web, ($data['vendored'] ?? false) === true, $templ, $listen, $flag, ($data['grpc'] ?? false) === true, $goose, self::encore($data['encore'] ?? null));
    }

    /**
     * @return array{postgres: ?string, migrations: ?string, redis: ?string, secrets: list<string>, cron: list<array{id: string, path: string, schedule: string, every?: int}>, service: ?string, calls: list<string>, gateway: array{routes: list<array{service: string, path: string, service_path?: string}>, settings: array<string, mixed>, auto: array{allow_headers: bool, expose_headers: bool}}|null, expose: list<array{gateway: string, path: string, service_path?: string}>, gateways: list<string>, generated: bool, headers: list<array{path: string, request: list<string>, response: list<string>}>, buckets: list<string>, pubsub: array{topics: list<string>, subscriptions: list<array{topic: string, name: string}>}, frontends: list<string>, workers: list<array{name: string, binary: string, args: list<string>, stop: ?int}>}|null
     */
    public static function encore(mixed $data): ?array
    {
        if (!is_array($data)) {
            return null;
        }

        $name = fn(mixed $value): ?string => is_string($value) && preg_match(self::ENCORE_NAME, $value) === 1 ? $value : null;
        $migrations = $data['migrations'] ?? null;

        return [
            'postgres' => $name($data['postgres'] ?? null),
            'migrations' => is_string($migrations) && $migrations !== '.' && preg_match(self::PACKAGE, $migrations) === 1 && !str_contains($migrations, '..') ? $migrations : null,
            'redis' => $name($data['redis'] ?? null),
            'secrets' => array_values(array_filter((array) ($data['secrets'] ?? []), fn(mixed $secret): bool => is_string($secret) && preg_match(self::ENCORE_SECRET, $secret) === 1)),
            'cron' => array_values(array_filter((array) ($data['cron'] ?? []), fn(mixed $job): bool => is_array($job)
                && is_string($job['id'] ?? null) && preg_match(self::ENCORE_JOB, $job['id']) === 1
                && is_string($job['path'] ?? null) && preg_match(self::ENCORE_PATH, $job['path']) === 1 && !str_contains($job['path'], '..')
                && is_string($job['schedule'] ?? null) && CronExpression::problem($job['schedule']) === null
                && (!array_key_exists('every', $job) || (is_int($job['every']) && $job['every'] >= 1 && 1440 % $job['every'] === 0)))),
            'service' => $name($data['service'] ?? null),
            'calls' => array_values(array_unique(array_filter((array) ($data['calls'] ?? []), fn(mixed $call): bool => is_string($call) && preg_match(self::ENCORE_NAME, $call) === 1))),
            'gateway' => self::encoreGateway($data['gateway'] ?? null),
            'expose' => self::encoreRoutes($data['expose'] ?? [], 'gateway'),
            'gateways' => array_values(array_unique(array_filter((array) ($data['gateways'] ?? []), fn(mixed $name): bool => is_string($name) && preg_match(self::ENCORE_NAME, $name) === 1))),
            'generated' => ($data['generated'] ?? false) === true,
            'headers' => self::encoreHeaders($data['headers'] ?? []),
            'buckets' => array_values(array_unique(array_filter((array) ($data['buckets'] ?? []), fn(mixed $name): bool => is_string($name) && preg_match(self::ENCORE_NAME, $name) === 1))),
            'pubsub' => self::encorePubSub($data['pubsub'] ?? null),
            'frontends' => array_values(array_unique(array_filter((array) ($data['frontends'] ?? []), fn(mixed $name): bool => is_string($name) && preg_match(EncoreFrontend::NAME, $name) === 1))),
            'workers' => array_values(array_filter(array_map(fn(mixed $worker): ?array => is_array($worker) && is_string($worker['name'] ?? null) && preg_match(self::ENCORE_JOB, $worker['name']) === 1 && is_string($worker['binary'] ?? null) && preg_match(self::BINARY, $worker['binary']) === 1
                ? ['name' => $worker['name'], 'binary' => $worker['binary'], 'args' => array_values(array_filter((array) ($worker['args'] ?? []), 'is_string')), 'stop' => is_int($worker['stop'] ?? null) && $worker['stop'] > 0 ? $worker['stop'] : null]
                : null, (array) ($data['workers'] ?? [])))),
        ];
    }

    /**
     * @return array{topics: list<string>, subscriptions: list<array{topic: string, name: string}>}
     */
    private static function encorePubSub(mixed $data): array
    {
        $data = is_array($data) ? $data : [];
        $topics = array_values(array_unique(array_filter((array) ($data['topics'] ?? []), fn(mixed $name): bool => is_string($name) && preg_match(self::ENCORE_JOB, $name) === 1)));
        $subscriptions = [];

        foreach ((array) ($data['subscriptions'] ?? []) as $subscription) {
            if (is_array($subscription) && in_array($subscription['topic'] ?? null, $topics, true) && is_string($subscription['name'] ?? null) && preg_match(self::ENCORE_JOB, $subscription['name']) === 1) {
                $subscriptions["{$subscription['topic']}/{$subscription['name']}"] = ['topic' => $subscription['topic'], 'name' => $subscription['name']];
            }
        }

        return ['topics' => $topics, 'subscriptions' => array_values($subscriptions)];
    }

    /**
     * @return list<array{path: string, request: list<string>, response: list<string>}>
     */
    private static function encoreHeaders(mixed $headers): array
    {
        $kept = [];

        foreach (is_array($headers) && array_is_list($headers) ? array_slice($headers, 0, 200) : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['path'] ?? null) || preg_match('~^/\S{0,511}$~', $entry['path']) !== 1) {
                continue;
            }

            $request = OpenApiHeaders::names($entry['request'] ?? []);
            $response = OpenApiHeaders::names($entry['response'] ?? []);

            if ($request !== [] || $response !== []) {
                $kept[] = ['path' => $entry['path'], 'request' => $request, 'response' => $response];
            }
        }

        return $kept;
    }

    /**
     * @return array{routes: list<array{service: string, path: string, service_path?: string}>, settings: array<string, mixed>, auto: array{allow_headers: bool, expose_headers: bool}}|null
     */
    private static function encoreGateway(mixed $gateway): ?array
    {
        if (!is_array($gateway)) {
            return null;
        }

        $settings = $gateway['settings'] ?? [];
        $auto = is_array($gateway['auto'] ?? null) ? $gateway['auto'] : [];

        return ['routes' => self::encoreRoutes($gateway['routes'] ?? [], 'service'), 'settings' => EncoreGateway::settings(is_array($settings) ? $settings : []), 'auto' => ['allow_headers' => ($auto['allow_headers'] ?? false) === true, 'expose_headers' => ($auto['expose_headers'] ?? false) === true]];
    }

    /**
     * @param  'service'|'gateway'  $names
     * @return list<array<string, string>>
     */
    private static function encoreRoutes(mixed $routes, string $names): array
    {
        $rules = array_map(fn(mixed $route): mixed => is_array($route) && is_string($route['path'] ?? null) && array_key_exists('service_path', $route) ? [$names => $route[$names] ?? null, 'src' => $route['path'], 'dst' => $route['service_path']] : $route, is_array($routes) && array_is_list($routes) ? $routes : []);

        return EncoreGateway::routes($rules, $names);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'mains' => $this->mains,
            'web' => $this->web,
            'vendored' => $this->vendored,
            'templ' => $this->templ,
            'listen' => $this->listen,
            'flag' => $this->flag,
            'grpc' => $this->grpc,
            'goose' => $this->goose,
            'encore' => $this->encore,
        ];
    }

    public function webBinary(): ?string
    {
        return $this->web === null ? null : $this->mains[$this->web];
    }

    /**
     * @param  list<string>  $packages
     * @return array<string, string>
     */
    public static function binaries(array $packages, string $moduleName): array
    {
        $binaries = [];

        foreach ($packages as $package) {
            $name = $package === '.' ? $moduleName : (string) preg_replace('/[^A-Za-z0-9_.-]+/', '-', basename($package));
            $name = preg_match(self::BINARY, $name) === 1 ? $name : 'app';
            $unique = $name;

            for ($count = 2; in_array($unique, $binaries, true); $count++) {
                $unique = "{$name}-{$count}";
            }

            $binaries[$package] = $unique;
        }

        return $binaries;
    }
}
