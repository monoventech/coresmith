<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

final class RustFrameworks
{
    public const PLAIN = 'other';

    public const TRUNK = 'trunk';

    public const DIOXUS = 'dioxus';

    public const DIOXUS_WEB = 'dioxus-web';

    public const LARAVEL = 'laravel-rust';

    public const ALL = [
        'laravel-rust' => ['Laravel Rust', ['laravel-rust'], ['APP_ENV' => 'production', 'APP_DEBUG' => 'false'], ['SERVER_HOST' => 'host', 'SERVER_PORT' => 'port'], '', 'migrate --force'],
        'loco' => ['Loco', ['loco-rs'], ['LOCO_ENV' => 'production'], ['BINDING' => 'host', 'HOST' => 'url'], 'start --environment production', 'db migrate --environment production'],
        'leptos' => ['Leptos', ['leptos_axum', 'leptos_actix'], ['LEPTOS_ENV' => 'PROD'], ['LEPTOS_SITE_ADDR' => 'address'], '', ''],
        self::DIOXUS => ['Dioxus', ['dioxus'], [], ['IP' => 'host'], '', ''],
        self::DIOXUS_WEB => ['Dioxus web', [], [], [], '', ''],
        'rocket' => ['Rocket', ['rocket'], [], ['ROCKET_ADDRESS' => 'host', 'ROCKET_PORT' => 'port'], '', ''],
        'actix-web' => ['Actix Web', ['actix-web'], [], [], '', ''],
        'axum' => ['Axum', ['axum'], [], [], '', ''],
        'poem' => ['Poem', ['poem'], [], [], '', ''],
        'salvo' => ['Salvo', ['salvo'], [], [], '', ''],
        'warp' => ['Warp', ['warp'], [], [], '', ''],
        'ntex' => ['ntex', ['ntex'], [], [], '', ''],
        'tide' => ['Tide', ['tide'], [], [], '', ''],
        'pavex' => ['Pavex', ['pavex'], [], [], '', ''],
        'tonic' => ['tonic', ['tonic'], [], [], '', ''],
        'hyper' => ['hyper', ['hyper'], [], [], '', ''],
        self::TRUNK => ['Trunk', [], [], [], '', ''],
        self::PLAIN => ['Other server', [], [], [], '', ''],
    ];

    public static function claiming(RustManifest $manifest, RustSource $source, ?string $web): string
    {
        foreach (self::ALL as $key => [, $crates]) {
            if (self::found($manifest, $crates) === null) {
                continue;
            }

            if (($key !== 'tonic' || ($web !== null && $source->grpcOnly($web))) && ($key !== self::DIOXUS || Dioxus::app($manifest))) {
                return $key;
            }
        }

        return self::PLAIN;
    }

    public static function evidence(string $key, RustManifest $manifest): string
    {
        $found = self::found($manifest, self::ALL[$key][1] ?? []);

        return $found === null ? 'no web framework in Cargo.toml' : "{$found} in Cargo.toml";
    }

    public static function label(string $key): ?string
    {
        return self::ALL[$key][0] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public static function environment(string $key): array
    {
        return self::ALL[$key][2] ?? [];
    }

    /**
     * @return array<string, string>
     */
    public static function listen(string $key): array
    {
        return self::ALL[$key][3] ?? [];
    }

    public static function arguments(string $key): string
    {
        return self::ALL[$key][4] ?? '';
    }

    public static function migration(string $key): string
    {
        return self::ALL[$key][5] ?? '';
    }

    public static function files(string $key): bool
    {
        return in_array($key, [self::TRUNK, self::DIOXUS_WEB], true);
    }

    public static function binary(string $key): bool
    {
        return !self::files($key) && $key !== self::DIOXUS;
    }

    /**
     * @return list<array{value: string, label: string, files: bool, binary: bool}>
     */
    public static function options(): array
    {
        return array_map(fn(string $key): array => ['value' => $key, 'label' => self::ALL[$key][0], 'files' => self::files($key), 'binary' => self::binary($key)], array_keys(self::ALL));
    }

    /**
     * @param  list<string>  $crates
     */
    private static function found(RustManifest $manifest, array $crates): ?string
    {
        foreach ($crates as $crate) {
            if ($manifest->depends($crate)) {
                return $crate;
            }
        }

        return null;
    }
}
