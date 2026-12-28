<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;

final readonly class EncoreGateway
{
    public const SDK = 'v2.0.6';

    public const SDK_GO = '1.27.4';

    private const SECTION = ['expose', 'cors', 'csrf', 'paths', 'tags'];

    private const CORS = ['allow_origins_with_credentials' => 'list', 'allow_origins_without_credentials' => 'list', 'allow_headers' => 'list', 'expose_headers' => 'list', 'auto_allow_headers' => 'flag', 'auto_expose_headers' => 'flag', 'debug' => 'drop', 'local' => 'drop'];

    private const CSRF = ['trusted_origins' => 'list', 'insecure_bypass_patterns' => 'list'];

    private const PATHS = ['encoded_slashes' => 'mode', 'duplicate_slashes' => 'mode'];

    private const MODES = ['reject', 'normalize'];

    private const MAX_RULES = 200;

    /**
     * @param  array<mixed>  $service
     */
    public function __construct(private array $service, private string $file = 'encore.service.json') {}

    public static function from(RepositoryFacts $facts): self
    {
        if ($facts->has('encore.gateway.json') && !$facts->has('encore.service.json') && !$facts->has('go.mod')) {
            $gateway = $facts->json('encore.gateway.json');

            return new self(['name' => $gateway['name'] ?? null, 'gateway' => array_diff_key($gateway, ['name' => true])], 'encore.gateway.json');
        }

        return new self($facts->json('encore.service.json'));
    }

    public function codeless(): bool
    {
        return $this->file === 'encore.gateway.json';
    }

    public function name(): ?string
    {
        $name = $this->service['name'] ?? null;

        return is_string($name) && preg_match(GoTooling::ENCORE_NAME, $name) === 1 ? $name : null;
    }

    public function hosts(): bool
    {
        return is_array($this->service['gateway'] ?? null);
    }

    /**
     * @return array{routes: list<array{service: string, path: string, service_path?: string}>, settings: array<string, mixed>, auto: array{allow_headers: bool, expose_headers: bool}}|null
     */
    public function gateway(): ?array
    {
        if (!$this->hosts()) {
            return null;
        }

        $section = (array) $this->service['gateway'];
        $cors = is_array($section['cors'] ?? null) ? $section['cors'] : [];

        return ['routes' => self::routes($section['expose'] ?? [], 'service'), 'settings' => self::settings($section), 'auto' => ['allow_headers' => ($cors['auto_allow_headers'] ?? true) !== false, 'expose_headers' => ($cors['auto_expose_headers'] ?? true) !== false]];
    }

    /**
     * @return list<array{gateway: string, path: string, service_path?: string}>
     */
    public function expose(): array
    {
        $api = $this->service['api'] ?? null;

        return is_array($api) ? self::routes($api['expose'] ?? [], 'gateway') : [];
    }

    public function problem(): ?Blocker
    {
        $gateway = $this->name() === null ? 'a gateway' : "the gateway {$this->name()}";

        if ($this->codeless() && $this->name() === null) {
            return new Blocker('framework', "encore.gateway.json doesn't give the gateway a name Coresmith can use.", 'Give it a "name" of lowercase letters, digits and dashes that starts with a letter, like "api".');
        }

        if ($this->hosts() && array_key_exists('api', $this->service)) {
            return new Blocker('framework', "encore.service.json hosts {$gateway} and also declares an api, and a service that hosts a gateway can't have endpoints of its own.", 'Move the endpoints into another service and expose them on the gateway.');
        }

        $sides = [['service', $this->hosts() ? (((array) $this->service['gateway'])['expose'] ?? []) : []], ['gateway', is_array($this->service['api'] ?? null) ? ($this->service['api']['expose'] ?? []) : []]];

        foreach ($sides as [$names, $rules]) {
            if (!is_array($rules) || !array_is_list($rules) || count($rules) > self::MAX_RULES) {
                return $this->unreadable($rules, $names);
            }

            foreach ($rules as $rule) {
                if (self::kind($rule, $names) === null) {
                    return $this->unreadable($rule, $names);
                }
            }

            $count = count(self::routes($rules, $names));

            if ($count > self::MAX_RULES) {
                return new Blocker('framework', "{$this->file} exposes {$count} routes, and Coresmith routes up to " . self::MAX_RULES . ' through one gateway.', 'Expose fewer routes, or list whole gRPC services instead of each of their methods.');
            }
        }

        return $this->hosts() ? $this->settingsProblem((array) $this->service['gateway']) : null;
    }

    public static function template(mixed $path): bool
    {
        if (!is_string($path) || !str_starts_with($path, '/') || strlen($path) > 512) {
            return false;
        }

        $segments = explode('/', substr($path, 1));
        $names = [];

        foreach ($segments as $index => $segment) {
            if (preg_match('/^\{(\*?)([A-Za-z_][A-Za-z0-9_]*)\}$/', $segment, $parameter) === 1) {
                if (($parameter[1] === '*' && $index !== count($segments) - 1) || in_array($parameter[2], $names, true)) {
                    return false;
                }

                $names[] = $parameter[2];

                continue;
            }

            if (preg_match('/^[^{}\s?#]*$/', $segment) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public static function parameters(string $path): array
    {
        preg_match_all('/\{\*?([A-Za-z_][A-Za-z0-9_]*)\}/', $path, $matches);

        return $matches[1];
    }

    public static function shape(string $path): string
    {
        return (string) preg_replace(['/\{\*[A-Za-z_][A-Za-z0-9_]*\}/', '/\{[A-Za-z_][A-Za-z0-9_]*\}/'], ['{*}', '{}'], $path);
    }

    /**
     * @param  'service'|'gateway'  $names
     * @return list<array<string, string>>
     */
    public static function routes(mixed $rules, string $names): array
    {
        if (!is_array($rules) || !array_is_list($rules)) {
            return [];
        }

        $routes = [];

        foreach (array_slice($rules, 0, self::MAX_RULES) as $rule) {
            $kind = self::kind($rule, $names);

            if ($kind === null) {
                continue;
            }

            $found = match (true) {
                $kind === 'grpc' => array_merge(...array_map(fn(string $name): array => array_map(fn(string $path): array => [$names => $rule[$names], 'path' => $path], self::grpcPaths($name)), $rule['grpc'])),
                array_key_exists('path', $rule) => [[$names => $rule[$names], 'path' => $rule['path']]],
                default => [[$names => $rule[$names], 'path' => $rule['src'], 'service_path' => $rule['dst']]],
            };

            foreach ($found as $route) {
                if (!in_array($route, $routes, true)) {
                    $routes[] = $route;
                }
            }
        }

        return $routes;
    }

    /**
     * @param  array<mixed>  $section
     * @return array<string, mixed>
     */
    public static function settings(array $section): array
    {
        $settings = [];

        foreach (['cors' => self::CORS, 'csrf' => self::CSRF, 'paths' => self::PATHS] as $key => $schema) {
            $value = $section[$key] ?? null;

            if ($key === 'csrf' && $value === false) {
                $settings['csrf'] = false;

                continue;
            }

            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                continue;
            }

            $kept = [];

            foreach ($schema as $name => $type) {
                $setting = $value[$name] ?? null;

                if (($type === 'list' && self::strings($setting)) || ($type === 'mode' && in_array($setting, self::MODES, true))) {
                    $kept[$name] = $setting;
                }
            }

            if ($kept !== []) {
                $settings[$key] = $kept;
            }
        }

        return $settings;
    }

    /**
     * @param  'service'|'gateway'  $names
     * @return 'route'|'grpc'|null
     */
    private static function kind(mixed $rule, string $names): ?string
    {
        if (!is_array($rule) || array_is_list($rule) || !is_string($rule[$names] ?? null) || preg_match(GoTooling::ENCORE_NAME, $rule[$names]) !== 1) {
            return null;
        }

        $keys = array_values(array_diff(array_keys($rule), [$names]));
        sort($keys);

        return match ($keys) {
            ['grpc'] => self::grpcNames($rule['grpc']) ? 'grpc' : null,
            ['path'] => self::template($rule['path']) ? 'route' : null,
            ['dst', 'src'] => self::template($rule['src']) && self::template($rule['dst']) && array_diff(self::parameters($rule['dst']), self::parameters($rule['src'])) === [] ? 'route' : null,
            default => null,
        };
    }

    /**
     * @param  'service'|'gateway'  $names
     */
    private function unreadable(mixed $rule, string $names): Blocker
    {
        $json = json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $reason = "{$this->file} has an expose rule Coresmith can't read: " . mb_strimwidth((string) $json, 0, 200, '…') . '.';

        if (is_array($rule) && array_key_exists('grpc', $rule)) {
            $side = $names === 'service' ? '"service": "users"' : '"gateway": "api"';

            return new Blocker('framework', $reason, "Write it like {{$side}, \"grpc\": [\"users.v1.UserService.GetUser\"]}, naming each gRPC service or method in full.");
        }

        $example = $names === 'service' ? '{"service": "users", "path": "/users/{id}"}' : '{"gateway": "api", "path": "/products/{id}"}';

        return new Blocker('framework', $reason, "Write it like {$example}, or with \"src\" and \"dst\" to rewrite the path.");
    }

    private static function grpcNames(mixed $names): bool
    {
        if (!is_array($names) || $names === [] || !array_is_list($names) || count($names) > self::MAX_RULES) {
            return false;
        }

        foreach ($names as $name) {
            if (!is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)+$/', $name) !== 1 || strlen($name) > 255) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function grpcPaths(string $name): array
    {
        $segments = explode('.', $name);
        $method = array_pop($segments);
        $service = (string) end($segments);
        $packages = array_slice($segments, 0, -1);
        $plain = array_filter($packages, fn(string $package): bool => !ctype_upper($package[0])) === $packages && ctype_upper($method[0]);
        $methodPath = '/' . implode('.', $segments) . '/' . $method;

        return match (true) {
            $plain && ctype_upper($service[0]) => [$methodPath],
            $plain => ["/{$name}/{*method}"],
            default => [$methodPath, "/{$name}/{*method}"],
        };
    }

    /**
     * @param  array<mixed>  $section
     */
    private function settingsProblem(array $section): ?Blocker
    {
        $where = $this->codeless() ? 'encore.gateway.json' : "encore.service.json's gateway section";

        foreach (array_keys($section) as $key) {
            if (!in_array($key, self::SECTION, true)) {
                return new Blocker('framework', "{$where} has {$key}, which isn't one of Encore's gateway settings.", 'Remove it, or correct its name.');
            }
        }

        if (($section['cors'] ?? null) === false) {
            return new Blocker('framework', "{$where} sets \"cors\": false, and the config Coresmith writes for Encore gateways has no setting for that.", 'Remove "cors": false and list the origins and headers the gateway should allow, or deploy with Encore.');
        }

        foreach (['cors' => self::CORS, 'csrf' => self::CSRF, 'paths' => self::PATHS] as $key => $schema) {
            if (!array_key_exists($key, $section) || ($key === 'csrf' && $section[$key] === false)) {
                continue;
            }

            $value = $section[$key];

            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                return new Blocker('framework', "{$where} sets {$key} to something Encore doesn't take.", $key === 'csrf' ? 'Set it to false, or to an object with trusted_origins or insecure_bypass_patterns.' : "Write it as an object of Encore's {$key} settings.");
            }

            foreach ($value as $name => $setting) {
                $type = $schema[$name] ?? null;

                if ($type === null) {
                    return new Blocker('framework', "{$where} has {$name} under {$key}, which isn't one of Encore's gateway settings.", 'Remove it, or correct its name.');
                }

                if ($type === 'list' && !self::strings($setting)) {
                    return new Blocker('framework', "{$where} sets {$name} under {$key} to something Coresmith can't pass on.", 'Set it to a list of up to 100 strings, each 1 to 512 characters long.');
                }

                if ($type === 'flag' && !is_bool($setting)) {
                    return new Blocker('framework', "{$where} sets {$name} under {$key} to something Encore doesn't take.", 'Set it to true or false.');
                }

                if ($type === 'mode' && !in_array($setting, self::MODES, true)) {
                    return new Blocker('framework', "{$where} sets {$name} under {$key} to something Encore doesn't take.", 'Set it to "reject" or "normalize".');
                }
            }
        }

        if (in_array('*', (array) ($section['cors']['allow_origins_with_credentials'] ?? []), true)) {
            return new Blocker('framework', "{$where} lists * in allow_origins_with_credentials under cors, which Encore refuses.", 'List the origins that may send credentials, like https://app.example.com.');
        }

        return null;
    }

    private static function strings(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
            return false;
        }

        foreach ($value as $item) {
            if (!is_string($item) || $item === '' || strlen($item) > 512) {
                return false;
            }
        }

        return true;
    }
}
