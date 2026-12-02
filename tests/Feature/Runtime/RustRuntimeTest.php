<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Exceptions\RuntimeUnavailable;
use App\Models\Server;
use App\Services\Runtime\AsdfManager;
use App\Services\Runtime\Catalog;
use App\Services\Runtime\Requirement;
use App\Services\Runtime\RuntimeBinaries;
use App\Services\Runtime\RuntimeResolver;
use App\Services\SSH\SSHConnection;
use Tests\Support\FakeSSHTransport;

test('Rust is a runtime Coresmith manages, with the newest stable line and the two before it', function () {
    $catalog = app(Catalog::class);

    expect(AsdfManager::RUNTIMES)->toContain('rust')
        ->and(AsdfManager::PLUGINS)->not->toContain('rust')
        ->and(Catalog::RUNTIMES)->toContain('rust')
        ->and($catalog->label('rust'))->toBe('Rust')
        ->and($catalog->recommendedLine('rust'))->toBe('1.100')
        ->and($catalog->versions('rust'))->toBe(['1.100.1', '1.99.1', '1.98.1'])
        ->and($catalog->range('rust'))->toBe('1.98–1.100')
        ->and($catalog->exactPins('rust'))->toBeTrue()
        ->and($catalog->exactPins('go'))->toBeFalse()
        ->and(RuntimeBinaries::REQUIRED['rust'])->toBe(['bin/cargo', 'bin/rustc']);
});

test("Rust installs from the project's own archives, each checked against its published SHA-256, with the wasm target beside the server's own", function () {
    $server = Server::factory()->create();
    $transport = (new FakeSSHTransport)->respondTo('test -d', "no\n");

    app(AsdfManager::class)->install(new SSHConnection($server, $transport), $server, 'rust', '1.100.1');

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain('https://static.rust-lang.org/dist/${name}-${CORESMITH_RUST}-${triple}.tar.xz')
        ->and($commands)->toContain('for component in rustc cargo "rust-std:$target" $CORESMITH_RUST_TARGETS')
        ->and($commands)->toContain('sha256sum -c')
        ->and($commands)->toContain('install.sh" --prefix="$stage/rust" --disable-ldconfig')
        ->and($commands)->toContain("CORESMITH_RUST='1.100.1'")
        ->and($commands)->toContain("CORESMITH_RUST_DIR='/opt/asdf-data/installs/rust'")
        ->and($commands)->toContain("CORESMITH_RUST_TARGETS='rust-std:wasm32-unknown-unknown'")
        ->and($commands)->not->toContain('asdf plugin');
});

test('a partly installed Rust is removed by deleting its folder as root', function () {
    $server = Server::factory()->create();
    $transport = new FakeSSHTransport;

    app(AsdfManager::class)->uninstall(new SSHConnection($server, $transport), 'rust', '1.99.1');

    expect(implode("\n", $transport->commands()))->toContain("rm -rf -- '/opt/asdf-data/installs/rust/1.99.1'");
});

test('an exact Rust pin older than the listed lines installs as pinned, a floor takes the newest line, and Go still refuses an old pin', function () {
    $resolver = app(RuntimeResolver::class);
    $pin = new Requirement('rust', '1.82.0', 'channel = "1.82.0"', 'rust-toolchain.toml', 'the channel in rust-toolchain.toml', 'npm');
    $floor = new Requirement('rust', '>=1.85', 'rust-version = "1.85"', 'Cargo.toml', 'rust-version in Cargo.toml', 'npm');

    expect($resolver->resolve('rust', $pin, null, [])->version)->toBe('1.82.0')
        ->and($resolver->resolve('rust', $floor, null, [])->version)->toBe('1.100.1')
        ->and(fn() => $resolver->resolve('go', new Requirement('go', '1.21.0', 'golang 1.21.0', '.tool-versions', '.tool-versions', 'npm'), null, []))->toThrow(RuntimeUnavailable::class);
});
