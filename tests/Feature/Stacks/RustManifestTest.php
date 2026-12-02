<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Services\Runtime\RepositoryFacts;
use App\Stacks\RustManifest;

function rustManifestOf(array $files, string $path = 'Cargo.toml'): ?RustManifest
{
    return RustManifest::from(new RepositoryFacts($files, complete: true), $path);
}

test('a package gives its name, Rust floor, edition and dependencies in every way Cargo lets them be written', function () {
    $manifest = rustManifestOf(['Cargo.toml' => <<<'TOML'
    [package]
    name = "shop"
    version = "0.1.0"
    edition = "2024"
    rust-version = "1.85"

    [dependencies]
    axum = "0.8"
    tokio = { version = "1", features = ["macros", "rt-multi-thread"] }
    web = { package = "actix-web", version = "4" }
    serde.version = "1"
    serde.features = ["derive"]

    [dependencies.rocket]
    version = "0.5"
    features = ["secrets"]

    [dev-dependencies]
    reqwest = "0.12"
    TOML]);

    expect($manifest->name)->toBe('shop')
        ->and($manifest->rustVersion)->toBe('1.85')
        ->and($manifest->edition)->toBe('2024')
        ->and($manifest->workspace)->toBeFalse()
        ->and($manifest->dependencies)->toBe([
            'axum' => ['version' => '0.8', 'features' => []],
            'tokio' => ['version' => '1', 'features' => ['macros', 'rt-multi-thread']],
            'actix-web' => ['version' => '4', 'features' => []],
            'serde' => ['version' => '1', 'features' => ['derive']],
            'rocket' => ['version' => '0.5', 'features' => ['secrets']],
        ])
        ->and($manifest->depends('reqwest'))->toBeFalse()
        ->and($manifest->features('rocket'))->toBe(['secrets']);
});

test('binaries come from the bin entries, with their paths when they name one', function () {
    $manifest = rustManifestOf(['Cargo.toml' => "[package]\nname = \"shop\"\n\n[[bin]]\nname = \"shop\"\n\n[[bin]]\nname = \"worker\"\npath = \"src/bin/jobs.rs\"\n\n[[bin]]\npath = \"src/bin/nameless.rs\"\n"]);

    expect($manifest->binaries)->toBe([['name' => 'shop', 'path' => null], ['name' => 'worker', 'path' => 'src/bin/jobs.rs']]);
});

test('a workspace member takes its Rust floor, edition and shared dependencies from the workspace, adding its own features', function () {
    $files = [
        'Cargo.toml' => "[workspace]\nmembers = [\"crates/*\", \"server\"]\nresolver = \"3\"\n\n[workspace.package]\nrust-version = \"1.99\"\nedition = \"2024\"\n\n[workspace.dependencies]\naxum = { version = \"0.8\", features = [\"macros\"] }\nlaravel-rust = { version = \"0.1\", features = [\"database-postgres\"] }\n",
        'server/Cargo.toml' => "[package]\nname = \"server\"\nrust-version.workspace = true\nedition = { workspace = true }\n\n[dependencies]\naxum = { workspace = true, features = [\"ws\"] }\nlaravel-rust.workspace = true\n",
    ];
    $root = rustManifestOf($files);
    $member = rustManifestOf($files, 'server/Cargo.toml');

    expect($root->workspace)->toBeTrue()
        ->and($root->members)->toBe(['crates/*', 'server'])
        ->and($root->name)->toBeNull()
        ->and($member->rustVersion)->toBe('1.99')
        ->and($member->edition)->toBe('2024')
        ->and($member->dependencies)->toBe([
            'axum' => ['version' => '0.8', 'features' => ['macros', 'ws']],
            'laravel-rust' => ['version' => '0.1', 'features' => ['database-postgres']],
        ]);
});

test("Leptos's settings come from the package metadata, and a repository without Cargo.toml has no manifest", function () {
    $manifest = rustManifestOf(['Cargo.toml' => "[package]\nname = \"blog\"\n\n[package.metadata.leptos]\noutput-name = \"blog\"\nsite-root = \"target/site\"\nsite-addr = \"127.0.0.1:3000\"\nbin-features = [\"ssr\"]\n"]);

    expect($manifest->leptos)->toBe(['output-name' => 'blog', 'site-root' => 'target/site', 'site-addr' => '127.0.0.1:3000', 'bin-features' => ['ssr']])
        ->and(rustManifestOf(['package.json' => '{}']))->toBeNull();
});
