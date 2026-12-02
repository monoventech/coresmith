<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Runtime\RepositoryFacts;

final readonly class RustDetection
{
    /**
     * @return array<string, mixed>|null
     */
    public function detect(RepositoryFacts $facts): ?array
    {
        $manifest = RustManifest::from($facts);

        if ($manifest === null) {
            return null;
        }

        if (Trunk::builds($facts, $manifest)) {
            $dist = '/' . Trunk::dist($facts);

            return Proposal::make('rust', RustFrameworks::TRUNK, null, $dist, [
                'type' => 'From Cargo.toml',
                'framework' => $facts->file('Trunk.toml') !== null ? 'From Trunk.toml' : 'index.html and a front end in Cargo.toml',
                'web_directory' => "Trunk builds into {$dist}",
            ], [], ['main_package' => null]);
        }

        $binaries = self::binaries($facts, $manifest);

        if ($binaries === []) {
            return Proposal::unsure('type', "Cargo.toml {$facts->at()} has no binary to run, so it looks like a library. Pick the folder of the crate that runs the app.");
        }

        $source = new RustSource($facts->rustLines);
        [$web, $unsettled] = $this->web($source, $binaries);
        $crate = $web === null ? $manifest : (RustManifest::from($facts, $binaries[$web]['manifest']) ?? $manifest);
        $framework = RustFrameworks::claiming($crate, $source, $web === null ? null : $binaries[$web]['path']);
        $sources = ['type' => 'From Cargo.toml', 'framework' => RustFrameworks::evidence($framework, $crate)];

        if ($framework === RustFrameworks::DIOXUS && !Dioxus::fullstack($crate)) {
            return Proposal::make('rust', RustFrameworks::DIOXUS_WEB, null, '/' . Dioxus::OUT . '/public', [
                ...$sources,
                'web_directory' => 'dx bundles the web app into /' . Dioxus::OUT . '/public',
            ], [], ['main_package' => null]);
        }

        if ($framework === RustFrameworks::DIOXUS) {
            return Proposal::make('rust', RustFrameworks::DIOXUS, null, null, $sources, [], ['main_package' => null]);
        }

        if ($web !== null) {
            $sources['main_package'] = count($binaries) === 1 ? 'the only binary' : 'the binary that starts a server';
        }

        return Proposal::make('rust', $framework, null, null, $sources, $unsettled, ['main_package' => $web], ['main_package' => array_keys($binaries)]);
    }

    /**
     * @param  array<string, array{package: string, path: string, manifest: string}>  $binaries
     * @return array{0: ?string, 1: array<string, string>}
     */
    public function web(RustSource $source, array $binaries): array
    {
        if (count($binaries) === 1) {
            return [array_key_first($binaries), []];
        }

        $serving = array_keys(array_filter($binaries, fn(array $binary): bool => $source->serves($binary['path'])));

        if (count($serving) === 1) {
            return [$serving[0], []];
        }

        $listed = implode(', ', $serving === [] ? array_keys($binaries) : $serving);

        return [null, ['main_package' => $serving === []
            ? "Cargo builds several binaries ({$listed}) and none starts a server Coresmith recognises. Pick the one that answers web requests."
            : "Several binaries start a server ({$listed}). Pick the one that answers web requests."]];
    }

    /**
     * @return array<string, array{package: string, path: string, manifest: string}>
     */
    public static function binaries(RepositoryFacts $facts, RustManifest $root): array
    {
        $found = [];

        foreach (self::crates($facts, $root) as $directory => $manifest) {
            if ($manifest->name === null) {
                continue;
            }

            $prefix = $directory === '' ? '' : $directory . '/';
            $sources = array_keys($facts->rustLines);

            foreach ($sources as $path) {
                $name = match (true) {
                    $path === $prefix . 'src/main.rs' => $manifest->name,
                    preg_match('~^' . preg_quote($prefix, '~') . 'src/bin/([^/]+)\.rs\z~', $path, $matches) === 1 => $matches[1],
                    preg_match('~^' . preg_quote($prefix, '~') . 'src/bin/([^/]+)/main\.rs\z~', $path, $matches) === 1 => $matches[1],
                    default => null,
                };

                if ($name !== null && preg_match(RustTooling::NAME, $name) === 1) {
                    $found[$name] ??= ['package' => $manifest->name, 'path' => $path, 'manifest' => $manifest->path];
                }
            }

            foreach ($manifest->binaries as $binary) {
                $path = $binary['path'] !== null ? $prefix . preg_replace('~^\./~', '', $binary['path']) : ($binary['name'] === $manifest->name ? $prefix . 'src/main.rs' : $prefix . 'src/bin/' . $binary['name'] . '.rs');

                if (!str_contains($path, '..') && preg_match(RustTooling::NAME, $binary['name']) === 1 && preg_match(RustTooling::NAME, $manifest->name) === 1) {
                    $found[$binary['name']] = ['package' => $manifest->name, 'path' => $path, 'manifest' => $manifest->path];
                }
            }
        }

        ksort($found);

        return $found;
    }

    /**
     * @return array<string, RustManifest>
     */
    private static function crates(RepositoryFacts $facts, RustManifest $root): array
    {
        $crates = ['' => $root];

        foreach ($root->members as $member) {
            $pattern = '~^' . str_replace('\*', '[^/]+', preg_quote(trim($member, '/'), '~')) . '\z~';

            foreach (array_keys($facts->files) as $file) {
                if (!str_ends_with($file, '/Cargo.toml')) {
                    continue;
                }

                $directory = substr($file, 0, -strlen('/Cargo.toml'));

                if (preg_match($pattern, $directory) === 1 && !str_contains($directory, '..')) {
                    $crates[$directory] = RustManifest::from($facts, $file) ?? $root;
                }
            }
        }

        return $crates;
    }
}
