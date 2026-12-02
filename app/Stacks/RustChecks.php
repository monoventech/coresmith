<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;

final readonly class RustChecks
{
    public function __construct(private RustDetection $detection) {}

    /**
     * @return list<Blocker>
     */
    public function checks(?string $binary, RepositoryFacts $facts, string $framework = ''): array
    {
        $manifest = RustManifest::from($facts);

        if ($manifest === null) {
            return [new Blocker('repository', "There is no Cargo.toml {$facts->at()}, so Coresmith can't build the app with Cargo.", 'Run cargo init in the folder, then commit Cargo.toml and Cargo.lock.')];
        }

        $channel = self::channel($facts);

        if ($channel !== null) {
            return [new Blocker('runtime_version', "{$channel[0]} asks for the {$channel[1]} toolchain, and Coresmith builds with stable Rust.", "Pin a stable version in {$channel[0]}, such as 1.100.1, then deploy.")];
        }

        if ($manifest->depends('shuttle-runtime')) {
            return [new Blocker('framework', "This app starts through Shuttle's runtime, which only Shuttle's own platform runs.", 'Start the app from a #[tokio::main] function that listens on the port in PORT, then deploy.')];
        }

        $dioxus = in_array($framework, [RustFrameworks::DIOXUS, RustFrameworks::DIOXUS_WEB], true) ? Dioxus::line($manifest, RustLock::from($facts)) : null;

        if ($dioxus !== null && $dioxus !== Dioxus::LINE) {
            return [new Blocker('framework', "This app uses Dioxus {$dioxus}. Coresmith builds Dioxus apps with dx " . Dioxus::VERSION . ', which only builds Dioxus ' . Dioxus::LINE . '.', 'Move the app to Dioxus ' . Dioxus::LINE . ', then deploy.')];
        }

        if (!RustFrameworks::binary($framework)) {
            return [];
        }

        $binaries = RustDetection::binaries($facts, $manifest);

        if ($binary !== null && !isset($binaries[$binary])) {
            return [new Blocker('main_package', "Cargo doesn't build a binary called {$binary} here.", $binaries === [] ? 'Pick the folder of the crate that runs the app.' : 'Pick one of ' . implode(', ', array_keys($binaries)) . '.')];
        }

        $web = $binary ?? $this->detection->web(new RustSource($facts->rustLines), $binaries)[0];
        $hardcoded = $web === null ? [] : (new RustSource($facts->rustLines))->hardcoded($binaries[$web]['path']);

        if ($hardcoded === []) {
            return [];
        }

        [$file, $line, , $port] = $hardcoded[0];

        return [new Blocker('repository', "{$file} listens on port {$port} (line {$line}), but Coresmith gives each app its own port in PORT, so visitors would get a 502.", 'Read the port from PORT instead, such as std::env::var("PORT"), then deploy.')];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function channel(RepositoryFacts $facts): ?array
    {
        foreach (['rust-toolchain.toml', 'rust-toolchain'] as $file) {
            $raw = (string) $facts->file($file);
            $channel = str_contains($raw, '[toolchain]') ? ($facts->toml($file, 'toolchain')['channel'] ?? '') : (preg_split('/\r\n|\n|\r/', trim($raw))[0] ?? '');

            if (is_string($channel) && preg_match('/^(nightly|beta)\b/', trim($channel), $matches) === 1) {
                return [$file, $matches[1]];
            }
        }

        return null;
    }
}
