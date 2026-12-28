<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Models\Application;
use App\Services\Deployment\EncoreGateways;
use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;

final readonly class EncoreFrontend
{
    public const FILE = 'encore.frontend.json';

    public const NAME = '/^[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    public const PREFIXES = ['', 'VITE_', 'NEXT_PUBLIC_', 'PUBLIC_', 'NUXT_PUBLIC_', 'VUE_APP_'];

    private const SERVING = ['trailing_slash', 'redirects', 'rewrites', 'headers', 'content_security_policy', 'files'];

    private const BUILD = ['exclude', 'before', 'after', 'install'];

    /**
     * @param  array<string, mixed>  $file
     */
    private function __construct(private array $file) {}

    public static function from(RepositoryFacts $facts): ?self
    {
        return $facts->has(self::FILE) ? new self($facts->json(self::FILE)) : null;
    }

    public function name(): ?string
    {
        return is_string($this->file['name'] ?? null) ? $this->file['name'] : null;
    }

    /**
     * @return list<string>
     */
    public function gateways(): array
    {
        return array_values(array_unique(array_filter((array) ($this->file['gateways'] ?? []), fn(mixed $name): bool => is_string($name) && preg_match(GoTooling::ENCORE_NAME, $name) === 1)));
    }

    public function output(): string
    {
        $output = $this->file['build']['output'] ?? null;

        return is_string($output) && trim($output, './') !== '' ? trim((string) preg_replace('~^(?:\./)+~', '', $output), '/') : 'dist';
    }

    public function fallback(): string
    {
        return ($this->file['not_found'] ?? null) === ['file' => 'index.html'] ? 'index' : 'encore';
    }

    /**
     * @return array{name: string, gateways: list<string>, fallback: string}|null
     */
    public function tooling(): ?array
    {
        $name = $this->name();

        return $name !== null && preg_match(self::NAME, $name) === 1 ? ['name' => $name, 'gateways' => $this->gateways(), 'fallback' => $this->fallback()] : null;
    }

    public function problem(string $web): ?Blocker
    {
        $name = $this->name();
        $build = is_array($this->file['build'] ?? null) ? $this->file['build'] : [];
        $output = $build['output'] ?? null;

        foreach (self::SERVING as $key) {
            if (array_key_exists($key, $this->file)) {
                return new Blocker('repository', "encore.frontend.json sets {$key}, and Coresmith doesn't serve a frontend's {$key} yet.", "Remove {$key}, or deploy this frontend with Encore.");
            }
        }

        if ($name === null) {
            return new Blocker('repository', "encore.frontend.json doesn't name the frontend.", 'Add "name" to encore.frontend.json, using lowercase letters, digits and dashes, starting with a letter, like web.');
        }

        if (preg_match(self::NAME, $name) !== 1) {
            $suggestion = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

            return new Blocker('repository', "encore.frontend.json names the frontend {$name}, which Encore doesn't accept.", 'Use lowercase letters, digits and dashes, starting with a letter, like ' . (preg_match(self::NAME, $suggestion) === 1 ? $suggestion : 'web') . '.');
        }

        if (array_key_exists('cmd', $build)) {
            return new Blocker('repository', 'encore.frontend.json builds the frontend with a command, and Coresmith builds a frontend with a package.json script.', 'Put the command in the build script in package.json, then remove "cmd" from the build section of encore.frontend.json.');
        }

        if (array_key_exists('script', $build) && $build['script'] !== 'build') {
            return new Blocker('repository', 'encore.frontend.json builds the frontend with ' . (is_string($build['script']) ? "the {$build['script']} script" : "a script Coresmith can't read") . ', and Coresmith runs the build script.', 'Name the script build in package.json, then remove "script" from the build section of encore.frontend.json.');
        }

        foreach (self::BUILD as $key) {
            if (array_key_exists($key, $build)) {
                return new Blocker('repository', "encore.frontend.json sets build.{$key}, and Coresmith doesn't follow it yet.", "Remove build.{$key}, or deploy this frontend with Encore.");
            }
        }

        if (is_string($output) && (str_contains($output, '..') || str_starts_with($output, '/'))) {
            return new Blocker('repository', 'encore.frontend.json builds the frontend outside its folder.', "Set build.output to a folder inside the frontend's folder, like dist.");
        }

        if (array_key_exists('not_found', $this->file) && $this->fallback() !== 'index') {
            return new Blocker('repository', "encore.frontend.json sets not_found in a way Coresmith doesn't serve yet.", 'Remove not_found to get Encore\'s default, or set it to {"file": "index.html"}.');
        }

        foreach ((array) ($this->file['gateways'] ?? []) as $gateway) {
            if (!is_string($gateway)) {
                return new Blocker('repository', "encore.frontend.json lists a gateway that isn't a name, and Coresmith reads gateways only by name.", 'Name each gateway in gateways by its name, like "api".');
            }

            if (preg_match(GoTooling::ENCORE_NAME, $gateway) !== 1) {
                return new Blocker('repository', "encore.frontend.json lists the gateway {$gateway}, which isn't a name Encore accepts.", 'Name each gateway in gateways by its name, like "api".');
            }
        }

        return $this->output() === $web ? null : new Blocker('web_directory', "encore.frontend.json builds the frontend into {$this->output()}, so the web root /{$web} would be empty.", "Set the web root to /{$this->output()}.");
    }

    /**
     * @return list<Blocker>
     */
    public function blockers(Application $choice, string $web): array
    {
        $problem = $this->problem($web);

        if ($problem !== null || !$choice->exists) {
            return $problem === null ? [] : [$problem];
        }

        $gateways = app(EncoreGateways::class);

        foreach ($this->gateways() as $name) {
            $gateway = $gateways->host($choice, $name);

            if ($gateway === null || $gateway->is($choice)) {
                return [new Blocker('repository', "encore.frontend.json lists the gateway {$name}, and no app on this team from this repository hosts it.", "Add the service that hosts {$name} as an app, with Folder set to its folder, then deploy again.")];
            }

            if (EncoreGateways::urls($gateway) === []) {
                return [new Blocker('repository', "encore.frontend.json lists the gateway {$name}, which has no domain a browser can open, so the frontend's pages can't reach it.", "Give {$gateway->name} a domain that isn't a wildcard, then deploy the frontend again.")];
            }
        }

        return [];
    }

    /**
     * @return array<string, string>
     */
    public static function variables(string $gateway, string $url): array
    {
        $name = 'ENCORE_GATEWAY_URL_' . strtoupper(str_replace('-', '_', $gateway));

        return array_combine(array_map(fn(string $prefix): string => $prefix . $name, self::PREFIXES), array_fill(0, count(self::PREFIXES), $url));
    }
}
