<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Stacks\GoFrameworks;
use App\Stacks\RustFrameworks;
use Closure;

final class StackResolver
{
    private const INERTIA_ADAPTERS = ['@inertiajs/svelte', '@inertiajs/vue3', '@inertiajs/react'];

    public function __construct(
        private readonly RuntimeDetector $detector,
        private readonly RuntimeResolver $resolver,
        private readonly FrameworkVersion $frameworks,
    ) {}

    /**
     * @param  Closure(string): list<string>  $installed
     */
    public function resolve(Application $application, RepositoryFacts $facts, Closure $installed): Stack
    {
        $detection = $this->detector->detect($application, $facts);
        $pins = array_filter((array) $application->runtime_pins, 'is_string');
        $runtimes = [];
        $notes = $detection->notes;

        foreach ($detection->runtimes as $runtime) {
            $resolved = $this->resolver->resolve($runtime, $detection->requirements[$runtime] ?? null, $pins[$runtime] ?? null, $installed($runtime), $detection->limits[$runtime] ?? []);

            if ($resolved->note !== null) {
                $notes[] = $resolved->note;
            }

            $runtimes[$runtime] = $resolved;
        }

        return new Stack(
            $runtimes,
            $this->frameworks->detect($application, $facts),
            $detection->tooling,
            $notes,
            $this->gems($application, $facts),
            $this->packages($application, $facts),
            $facts->complete ? array_values(array_unique([...array_keys($facts->files), ...$facts->markers])) : null,
            $application->type?->language()->tooling($application, $facts) ?? [],
        );
    }

    /**
     * @return array<string, bool>
     */
    private function packages(Application $application, RepositoryFacts $facts): array
    {
        $package = $facts->json('package.json');
        $frontend = array_keys([...(array) ($package['dependencies'] ?? []), ...(array) ($package['devDependencies'] ?? [])]);
        $adapter = array_intersect(self::INERTIA_ADAPTERS, $frontend) !== [];

        if (($application->type === ApplicationType::Rust && $application->framework === RustFrameworks::LARAVEL) || ($application->type === ApplicationType::Go && $application->framework === GoFrameworks::LARAVEL)) {
            return ['inertia' => $adapter];
        }

        if ($application->type !== ApplicationType::Php || strtolower((string) $application->framework) !== 'laravel') {
            return [];
        }

        $require = (array) ($facts->json('composer.json')['require'] ?? []);

        return [
            'horizon' => array_key_exists('laravel/horizon', $require),
            'reverb' => array_key_exists('laravel/reverb', $require),
            'inertia' => array_key_exists('inertiajs/inertia-laravel', $require) && $adapter,
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function gems(Application $application, RepositoryFacts $facts): array
    {
        if ($application->type !== ApplicationType::Ruby) {
            return [];
        }

        $gems = [];

        foreach (Stack::GEMS as $gem) {
            $gems[$gem] = $facts->gem($gem) !== null || $facts->locked($gem) !== null;
        }

        foreach ($facts->has('Gemfile.lock') ? Stack::PIPELINE_GEMS : [] as $gem) {
            $gems[$gem] = $facts->gem($gem) !== null;
        }

        return $gems;
    }
}
