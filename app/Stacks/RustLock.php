<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\Toml;

final readonly class RustLock
{
    /**
     * @param  array<string, list<string>>  $packages
     */
    public function __construct(public array $packages) {}

    public static function from(RepositoryFacts $facts, string $path = 'Cargo.lock'): ?self
    {
        $lock = $facts->file($path);

        if ($lock === null) {
            return null;
        }

        $packages = [];

        foreach (Toml::tables($lock, 'package') as $entry) {
            $name = $entry['name'] ?? null;
            $version = $entry['version'] ?? null;

            if (is_string($name) && is_string($version)) {
                $packages[$name] = [...($packages[$name] ?? []), $version];
            }
        }

        return new self($packages);
    }

    public function has(string $package): bool
    {
        return isset($this->packages[$package]);
    }

    public function version(string $package): ?string
    {
        $versions = $this->packages[$package] ?? [];

        usort($versions, version_compare(...));

        return $versions === [] ? null : $versions[array_key_last($versions)];
    }
}
