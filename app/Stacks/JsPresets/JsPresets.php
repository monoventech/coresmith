<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks\JsPresets;

use App\Services\Runtime\RepositoryFacts;

final readonly class JsPresets
{
    private const ORDER = [SvelteKit::class, NextJs::class, Nuxt::class, Astro::class, AdonisJs::class, Angular::class, React::class, Vue::class, Svelte::class, Vite::class, Elysia::class, Hono::class, Express::class];

    /**
     * @return list<JsPreset>
     */
    public function all(): array
    {
        return array_map(fn(string $class): JsPreset => app($class), self::ORDER);
    }

    public function find(string $framework): ?JsPreset
    {
        $framework = strtolower($framework);

        foreach ($this->all() as $preset) {
            if ($preset->serves() && in_array($framework, $preset->aliases(), true)) {
                return $preset;
            }
        }

        return null;
    }

    /**
     * @return list<array{value: string, label: string, files: bool, runtimes: list<string>}>
     */
    public function choices(): array
    {
        return array_values(array_map(fn(JsPreset $preset): array => ['value' => $preset->key(), 'label' => $preset->label(), 'files' => $preset->servesFiles(), 'runtimes' => $preset->runtimes()], array_filter($this->all(), fn(JsPreset $preset): bool => $preset->serves())));
    }

    public function staticOutput(RepositoryFacts $facts): ?string
    {
        foreach ($this->all() as $preset) {
            if ($preset->rulesOutput() && $facts->dependency($preset->package()) !== null) {
                return $preset->staticOutput($facts);
            }
        }

        return null;
    }
}
