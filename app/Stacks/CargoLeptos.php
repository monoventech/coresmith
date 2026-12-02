<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Stacks;

use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\Toml;

final class CargoLeptos
{
    public const VERSION = '0.3.11';

    public const SITE = '.coresmith/site';

    private const DIRECTORY = '"$HOME/.cache/coresmith/tools/cargo-leptos-' . self::VERSION . '"';

    private const ENSURE = <<<'BASH'
    tool={directory}; if [ ! -x "$tool/cargo-leptos" ]; then
      case "$(uname -m)" in
        x86_64|amd64) target=x86_64-unknown-linux-musl ;;
        aarch64|arm64) target=aarch64-unknown-linux-musl ;;
        *) echo "cargo-leptos publishes no build for $(uname -m) servers, so Coresmith can't build this Leptos app here."; exit 1 ;;
      esac
      stage="$(mktemp -d)"; trap 'rm -rf "$stage"' EXIT
      archive="https://github.com/leptos-rs/cargo-leptos/releases/download/v{version}/cargo-leptos-$target.tar.gz"
      curl -fsSL -o "$stage/cargo-leptos.tar.gz" "$archive"
      curl -fsSL -o "$stage/cargo-leptos.sha256" "$archive.sha256"
      echo "$(cut -d' ' -f1 < "$stage/cargo-leptos.sha256")  $stage/cargo-leptos.tar.gz" | sha256sum -c - >/dev/null 2>&1 || { echo "The cargo-leptos {version} download did not match its published checksum, so it was not used."; exit 1; }
      tar -xzf "$stage/cargo-leptos.tar.gz" -C "$stage" --strip-components=1
      mkdir -p "$tool" && mv "$stage/cargo-leptos" "$tool/cargo-leptos"
    fi
    BASH;

    public static function ensure(): string
    {
        return 'set -e; ' . strtr(self::ENSURE, ['{directory}' => self::DIRECTORY, '{version}' => self::VERSION]);
    }

    public static function binary(): string
    {
        return self::DIRECTORY . '/cargo-leptos';
    }

    /**
     * @return array<string, string|list<string>>|null
     */
    public static function metadata(RepositoryFacts $facts, string $manifest, string $package): ?array
    {
        $own = Toml::table((string) $facts->file($manifest), 'package.metadata.leptos');

        if ($own !== []) {
            return $own;
        }

        foreach (Toml::tables((string) $facts->file('Cargo.toml'), 'workspace.metadata.leptos') as $project) {
            if (($project['bin-package'] ?? null) === $package) {
                return $project;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string|list<string>>  $metadata
     */
    public static function hashFile(array $metadata): ?string
    {
        if (($metadata['hash-files'] ?? null) !== 'true') {
            return null;
        }

        $name = $metadata['hash-file-name'] ?? 'hash.txt';

        return is_string($name) && preg_match(RustTooling::FILE, $name) === 1 ? $name : 'hash.txt';
    }
}
