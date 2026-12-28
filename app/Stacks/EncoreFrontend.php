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

    /**
     * @return array{name: string, gateways: list<string>}|null
     */
    public function tooling(): ?array
    {
        $name = $this->name();

        return $name !== null && preg_match(self::NAME, $name) === 1 ? ['name' => $name, 'gateways' => $this->gateways()] : null;
    }

    public function problem(string $web): ?Blocker
    {
        $name = $this->name();
        $build = is_array($this->file['build'] ?? null) ? $this->file['build'] : [];
        $notFound = $this->file['not_found']['file'] ?? null;

        foreach (self::SERVING as $key) {
            if (array_key_exists($key, $this->file)) {
                return new Blocker('repository', "encore.frontend.json sets {$key}, and Coresmith doesn't serve a frontend's {$key} yet.", "Remove {$key}, or deploy this frontend with Encore.");
            }
        }

        return match (true) {
            $name === null || preg_match(self::NAME, $name) !== 1 => new Blocker('repository', 'encore.frontend.json ' . ($name === null ? "doesn't name the frontend" : "names the frontend {$name}, which Encore doesn't accept") . '.', 'Use lowercase letters, digits and dashes, starting with a letter, like ' . (preg_match(self::NAME, $suggestion = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $name)), '-')) === 1 ? $suggestion : 'web') . '.'),
            array_key_exists('cmd', $build) => new Blocker('repository', 'encore.frontend.json builds the frontend with a command, and Coresmith builds a frontend with a package.json script.', 'Put the command in the build script in package.json, then remove "cmd" from the build section of encore.frontend.json.'),
            array_key_exists('script', $build) && $build['script'] !== 'build' => new Blocker('repository', 'encore.frontend.json builds the frontend with ' . (is_string($build['script']) ? "the {$build['script']} script" : "a script Coresmith can't read") . ', and Coresmith runs the build script.', 'Name the script build in package.json, then remove "script" from the build section of encore.frontend.json.'),
            array_key_exists('not_found', $this->file) && $notFound !== 'index.html' => new Blocker('repository', 'encore.frontend.json sets not_found' . (is_string($notFound) ? " to {$notFound}" : '') . ", and Coresmith serves index.html for a frontend's unknown paths.", 'Remove not_found, or set its file to index.html.'),
            $this->output() !== $web => new Blocker('web_directory', "encore.frontend.json builds the frontend into {$this->output()}, so the web root /{$web} would be empty.", "Set the web root to /{$this->output()}."),
            default => null,
        };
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
                return [new Blocker('repository', "encore.frontend.json lists the gateway {$name}, which has no domain, so the frontend's pages can't reach it from a browser.", "Give {$gateway->name} a domain, then deploy the frontend again.")];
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
