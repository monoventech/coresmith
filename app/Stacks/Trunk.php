<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Runtime\RepositoryFacts;
use App\Services\SafeName;

final class Trunk
{
    public const VERSION = '0.22.2';

    public const FRONT_ENDS = ['yew', 'sycamore', 'dioxus-web'];

    private const DIRECTORY = '"$HOME/.cache/coresmith/tools/trunk-' . self::VERSION . '"';

    private const ENSURE = <<<'BASH'
    tool={directory}; if [ ! -x "$tool/trunk" ]; then
      case "$(uname -m)" in
        x86_64|amd64) target=x86_64-unknown-linux-musl ;;
        aarch64|arm64) target=aarch64-unknown-linux-musl ;;
        *) echo "Trunk publishes no build for $(uname -m) servers, so Coresmith can't build this app here."; exit 1 ;;
      esac
      stage="$(mktemp -d)"; trap 'rm -rf "$stage"' EXIT
      archive="https://github.com/trunk-rs/trunk/releases/download/v{version}/trunk-$target.tar.gz"
      curl -fsSL -o "$stage/trunk.tar.gz" "$archive"
      curl -fsSL -o "$stage/trunk.sha256" "$archive.sha256"
      echo "$(cut -d' ' -f1 < "$stage/trunk.sha256")  $stage/trunk.tar.gz" | sha256sum -c - >/dev/null 2>&1 || { echo "The Trunk {version} download did not match its published checksum, so it was not used."; exit 1; }
      tar -xzf "$stage/trunk.tar.gz" -C "$stage" trunk
      mkdir -p "$tool" && mv "$stage/trunk" "$tool/trunk"
    fi
    BASH;

    public static function ensure(): string
    {
        return 'set -e; ' . strtr(self::ENSURE, ['{directory}' => self::DIRECTORY, '{version}' => self::VERSION]);
    }

    public static function binary(): string
    {
        return self::DIRECTORY . '/trunk';
    }

    public static function builds(RepositoryFacts $facts, RustManifest $manifest): bool
    {
        if ($facts->file('Trunk.toml') !== null) {
            return true;
        }

        if (!$facts->exists('index.html')) {
            return false;
        }

        foreach (self::FRONT_ENDS as $crate) {
            if ($manifest->depends($crate)) {
                return true;
            }
        }

        return $manifest->depends('leptos') && in_array('csr', $manifest->features('leptos'), true);
    }

    public static function dist(RepositoryFacts $facts): string
    {
        $dist = $facts->toml('Trunk.toml', 'build')['dist'] ?? 'dist';
        $dist = is_string($dist) ? trim($dist, '/') : '';

        return $dist !== '' && !str_starts_with($dist, '.') && preg_match(SafeName::RELATIVE_PATH_PATTERN, '/' . $dist) === 1 ? $dist : 'dist';
    }
}
