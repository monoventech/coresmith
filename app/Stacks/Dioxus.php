<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

final class Dioxus
{
    public const VERSION = '0.7.11';

    public const LINE = '0.7';

    public const OUT = '.coresmith/dioxus';

    private const PLATFORMS = ['fullstack', 'web', 'server'];

    private const DIRECTORY = '"$HOME/.cache/coresmith/tools/dx-' . self::VERSION . '"';

    private const ENSURE = <<<'BASH'
    tool={directory}; if [ ! -x "$tool/dx" ]; then
      case "$(uname -m)" in
        x86_64|amd64) target=x86_64-unknown-linux-gnu ;;
        aarch64|arm64) target=aarch64-unknown-linux-gnu ;;
        *) echo "Dioxus publishes no dx build for $(uname -m) servers, so Coresmith can't build this app here."; exit 1 ;;
      esac
      stage="$(mktemp -d)"; trap 'rm -rf "$stage"' EXIT
      archive="https://github.com/DioxusLabs/dioxus/releases/download/v{version}/dx-$target"
      curl -fsSL -o "$stage/dx.tar.gz" "$archive.tar.gz"
      curl -fsSL -o "$stage/dx.sha256" "$archive.sha256"
      echo "$(grep 'tar\.gz$' "$stage/dx.sha256" | cut -d' ' -f1)  $stage/dx.tar.gz" | sha256sum -c - >/dev/null 2>&1 || { echo "The dx {version} download did not match its published checksum, so it was not used."; exit 1; }
      tar -xzf "$stage/dx.tar.gz" -C "$stage" dx
      mkdir -p "$tool" && mv "$stage/dx" "$tool/dx"
    fi
    BASH;

    public static function ensure(): string
    {
        return 'set -e; ' . strtr(self::ENSURE, ['{directory}' => self::DIRECTORY, '{version}' => self::VERSION]);
    }

    public static function binary(): string
    {
        return self::DIRECTORY . '/dx';
    }

    public static function line(RustManifest $crate, ?RustLock $lock): ?string
    {
        $version = $lock?->version('dioxus') ?? $crate->version('dioxus');

        return $version !== null && preg_match('/^[=^~ ]*(\d+\.\d+)/', $version, $matches) === 1 ? $matches[1] : null;
    }

    public static function fullstack(RustManifest $crate): bool
    {
        return in_array('fullstack', $crate->features('dioxus'), true) || array_intersect(['dioxus/fullstack', 'dioxus/server'], self::enabled($crate)) !== [];
    }

    public static function app(RustManifest $crate): bool
    {
        return array_intersect($crate->features('dioxus'), self::PLATFORMS) !== []
            || array_intersect(self::enabled($crate), array_map(fn(string $platform): string => 'dioxus/' . $platform, self::PLATFORMS)) !== [];
    }

    /**
     * @return list<string>
     */
    private static function enabled(RustManifest $crate): array
    {
        $enabled = [];

        foreach ($crate->features as $values) {
            foreach ((array) $values as $value) {
                $enabled[] = $value;
            }
        }

        return $enabled;
    }
}
