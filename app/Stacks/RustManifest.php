<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\Toml;

final readonly class RustManifest
{
    /**
     * @param  array<string, array{version: ?string, features: list<string>}>  $dependencies
     * @param  list<array{name: string, path: ?string}>  $binaries
     * @param  list<string>  $members
     * @param  array<string, string|list<string>>  $leptos
     * @param  array<string, string|list<string>>  $features
     */
    public function __construct(
        public string $path,
        public ?string $name,
        public ?string $rustVersion,
        public ?string $edition,
        public array $dependencies,
        public array $binaries,
        public bool $workspace,
        public array $members,
        public array $leptos,
        public array $features = [],
    ) {}

    public static function from(RepositoryFacts $facts, string $path = 'Cargo.toml', string $root = 'Cargo.toml'): ?self
    {
        $document = $facts->file($path);

        if ($document === null) {
            return null;
        }

        $workspace = $facts->file($root) ?? $document;
        $package = Toml::table($document, 'package');
        $shared = Toml::table($workspace, 'workspace.package');

        return new self(
            $path,
            self::text($package['name'] ?? null),
            self::inherited($package, $shared, 'rust-version'),
            self::inherited($package, $shared, 'edition'),
            self::declared($document, 'dependencies', self::declared($workspace, 'workspace.dependencies', [])),
            self::binaries($document),
            in_array('workspace', Toml::headers($document), true),
            self::strings(Toml::table($document, 'workspace')['members'] ?? []),
            Toml::table($document, 'package.metadata.leptos'),
            Toml::table($document, 'features'),
        );
    }

    public function depends(string $crate): bool
    {
        return isset($this->dependencies[$crate]);
    }

    public function version(string $crate): ?string
    {
        return $this->dependencies[$crate]['version'] ?? null;
    }

    /**
     * @return list<string>
     */
    public function features(string $crate): array
    {
        return $this->dependencies[$crate]['features'] ?? [];
    }

    /**
     * @param  array<string, string|list<string>>  $package
     * @param  array<string, string|list<string>>  $shared
     */
    private static function inherited(array $package, array $shared, string $key): ?string
    {
        $value = $package[$key] ?? null;
        $fromWorkspace = ($package[$key . '.workspace'] ?? null) === 'true' || (is_string($value) && (Toml::inline($value)['workspace'] ?? null) === 'true');

        return $fromWorkspace ? self::text($shared[$key] ?? null) : self::text($value);
    }

    /**
     * @param  array<string, array{version: ?string, features: list<string>}>  $shared
     * @return array<string, array{version: ?string, features: list<string>}>
     */
    private static function declared(string $document, string $section, array $shared): array
    {
        $found = [];
        $dotted = [];

        foreach (Toml::table($document, $section) as $key => $value) {
            if (str_contains($key, '.')) {
                [$crate, $field] = explode('.', $key, 2);
                $dotted[$crate][$field] = $value;

                continue;
            }

            [$name, $spec] = self::spec($key, is_string($value) && !str_starts_with(trim($value), '{') ? ['version' => $value] : (is_string($value) ? Toml::inline($value) : []), $shared);
            $found[$name] = $spec;
        }

        foreach ($dotted as $crate => $fields) {
            [$name, $spec] = self::spec($crate, $fields, $shared);
            $found[$name] = $spec;
        }

        foreach (Toml::headers($document) as $header) {
            if (str_starts_with($header, $section . '.') && !str_contains(substr($header, strlen($section) + 1), '.')) {
                [$name, $spec] = self::spec(substr($header, strlen($section) + 1), Toml::table($document, $header), $shared);
                $found[$name] = $spec;
            }
        }

        return $found;
    }

    /**
     * @param  array<string, string|list<string>>  $fields
     * @param  array<string, array{version: ?string, features: list<string>}>  $shared
     * @return array{0: string, 1: array{version: ?string, features: list<string>}}
     */
    private static function spec(string $key, array $fields, array $shared): array
    {
        $name = self::text($fields['package'] ?? null) ?? $key;
        $base = ($fields['workspace'] ?? null) === 'true' ? ($shared[$key] ?? $shared[$name] ?? null) : null;

        return [$name, [
            'version' => self::text($fields['version'] ?? null) ?? $base['version'] ?? null,
            'features' => array_values(array_unique([...($base['features'] ?? []), ...self::strings($fields['features'] ?? [])])),
        ]];
    }

    /**
     * @return list<array{name: string, path: ?string}>
     */
    private static function binaries(string $document): array
    {
        $binaries = [];

        foreach (Toml::tables($document, 'bin') as $entry) {
            $name = self::text($entry['name'] ?? null);

            if ($name !== null) {
                $binaries[] = ['name' => $name, 'path' => self::text($entry['path'] ?? null)];
            }
        }

        return $binaries;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
