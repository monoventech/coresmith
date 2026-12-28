<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use JsonException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class OpenApiHeaders
{
    public const MAX_SPECS = 8;

    public const PATH = '~^\w[\w./-]*\.(ya?ml|json)$~i';

    private const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    private const MAX_PATHS = 500;

    private const MAX_ENTRIES = 200;

    private const MAX_ITEMS = 100;

    private const MAX_NAMES = 50;

    private const MAX_REFS = 5;

    private const MAX_REF_LENGTH = 512;

    private const BUDGET = 50000;

    private const TOKEN = "/^[A-Za-z0-9!#$%&'*+.^_`|~-]{1,128}$/";

    /**
     * @param  array<mixed>  $service
     * @return list<string>
     */
    public static function specs(array $service): array
    {
        return array_values(array_filter(self::named($service), fn(string $path): bool => preg_match(self::PATH, $path) === 1 && !str_contains($path, '..')));
    }

    /**
     * @return array{headers: list<array{path: string, request: list<string>, response: list<string>}>, unreadable: list<string>, refused: list<string>}
     */
    public static function service(RepositoryFacts $facts): array
    {
        $headers = [];
        $unreadable = [];
        $refused = [];
        $service = $facts->json('encore.service.json');
        $readable = self::specs($service);

        foreach (self::named($service) as $path) {
            if (!in_array($path, $readable, true)) {
                $refused[] = mb_strimwidth($path, 0, 120, '…');

                continue;
            }

            $content = $facts->file($path);
            $read = $content === null ? null : self::read($content, $path);

            if ($read === null) {
                $unreadable[] = $path;

                continue;
            }

            $headers = [...$headers, ...$read];
        }

        return ['headers' => array_slice($headers, 0, self::MAX_ENTRIES), 'unreadable' => $unreadable, 'refused' => $refused];
    }

    /**
     * @return list<array{path: string, request: list<string>, response: list<string>}>|null
     */
    public static function read(string $content, string $path): ?array
    {
        if (strlen($content) >= RepositoryProbe::MAX_BYTES) {
            return null;
        }

        try {
            $document = str_ends_with(strtolower($path), '.json') ? json_decode($content, true, 64, JSON_THROW_ON_ERROR) : Yaml::parse($content);
        } catch (JsonException | ParseException) {
            return null;
        }

        $version = is_array($document) ? ($document['openapi'] ?? null) : null;

        if (!is_array($document) || array_is_list($document) || !is_scalar($version) || preg_match('/^3(\.|$)/', (string) $version) !== 1) {
            return null;
        }

        $budget = self::BUDGET;
        $entries = [];

        foreach (is_array($document['paths'] ?? null) ? array_slice($document['paths'], 0, self::MAX_PATHS, true) : [] as $template => $item) {
            $item = self::resolve($document, $item, $budget);

            if (!is_string($template) || !str_starts_with($template, '/') || !is_array($item)) {
                continue;
            }

            $request = [];
            $response = [];
            $shared = self::parameters($document, $item['parameters'] ?? [], $budget);

            foreach (self::METHODS as $method) {
                $operation = $item[$method] ?? null;

                if (!is_array($operation)) {
                    continue;
                }

                self::collect($request, [...$shared, ...self::parameters($document, $operation['parameters'] ?? [], $budget)]);

                foreach (is_array($operation['responses'] ?? null) ? array_slice($operation['responses'], 0, self::MAX_ITEMS, true) : [] as $reply) {
                    if ($budget <= 0) {
                        return null;
                    }

                    $reply = self::resolve($document, $reply, $budget);
                    $names = is_array($reply) && is_array($reply['headers'] ?? null) ? array_slice(array_keys($reply['headers']), 0, self::MAX_ITEMS) : [];
                    $budget -= count($names);
                    self::collect($response, $names);
                }
            }

            if ($budget <= 0) {
                return null;
            }

            if ($request !== [] || $response !== []) {
                $entries[] = ['path' => $template, 'request' => array_map(strval(...), array_keys($request)), 'response' => array_map(strval(...), array_keys($response))];
            }
        }

        return array_slice($entries, 0, self::MAX_ENTRIES);
    }

    public static function covers(string $route, string $endpoint): bool
    {
        $routes = explode('/', $route);
        $endpoints = explode('/', $endpoint);

        foreach ($routes as $index => $segment) {
            if (str_starts_with($segment, '{*')) {
                return count($endpoints) > $index;
            }

            $other = $endpoints[$index] ?? null;

            if ($other === null || (!str_starts_with($segment, '{') && !str_starts_with($other, '{') && $segment !== $other)) {
                return false;
            }
        }

        return count($routes) === count($endpoints);
    }

    /**
     * @return list<string>
     */
    public static function names(mixed $names, int $limit = self::MAX_NAMES): array
    {
        $kept = [];
        self::collect($kept, is_array($names) ? $names : [], $limit);

        return array_map(strval(...), array_keys($kept));
    }

    /**
     * @param  array<string, true>  $set
     * @param  array<mixed>  $names
     */
    public static function collect(array &$set, array $names, int $limit = self::MAX_NAMES): void
    {
        foreach ($names as $name) {
            if (count($set) >= $limit) {
                return;
            }

            if (is_string($name) && preg_match(self::TOKEN, $name) === 1) {
                $set[strtolower($name)] = true;
            }
        }
    }

    /**
     * @param  array<mixed>  $service
     * @return list<string>
     */
    private static function named(array $service): array
    {
        $specs = is_array($service['api'] ?? null) ? ($service['api']['specs'] ?? null) : null;
        $names = [];

        foreach (is_array($specs) && array_is_list($specs) ? array_slice($specs, 0, self::MAX_SPECS) : [] as $spec) {
            if (is_array($spec) && ($spec['type'] ?? null) === 'openapi' && is_string($spec['spec'] ?? null) && $spec['spec'] !== '') {
                $names[] = str_starts_with($spec['spec'], './') ? substr($spec['spec'], 2) : $spec['spec'];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  array<mixed>  $document
     * @return list<string>
     */
    private static function parameters(array $document, mixed $parameters, int &$budget): array
    {
        $names = [];

        foreach (is_array($parameters) ? array_slice($parameters, 0, self::MAX_ITEMS) : [] as $parameter) {
            $budget--;
            $parameter = self::resolve($document, $parameter, $budget);

            if (is_array($parameter) && ($parameter['in'] ?? null) === 'header' && is_string($parameter['name'] ?? null)) {
                $names[] = $parameter['name'];
            }
        }

        return $names;
    }

    /**
     * @param  array<mixed>  $document
     */
    private static function resolve(array $document, mixed $value, int &$budget): mixed
    {
        for ($hops = 0; is_array($value) && is_string($value['$ref'] ?? null); $hops++) {
            $ref = $value['$ref'];
            $budget--;

            if ($hops === self::MAX_REFS || $budget <= 0 || strlen($ref) > self::MAX_REF_LENGTH || !str_starts_with($ref, '#/')) {
                return null;
            }

            $value = $document;

            foreach (explode('/', substr($ref, 2)) as $key) {
                $key = str_replace(['~1', '~0'], ['/', '~'], $key);

                if (!is_array($value) || !array_key_exists($key, $value)) {
                    return null;
                }

                $value = $value[$key];
            }
        }

        return $value;
    }
}
