<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Stacks\RustTooling;

test('Rust tooling keeps what the build needs and reads it back the same', function () {
    $tooling = new RustTooling(['shop' => 'shop', 'worker' => 'shop-jobs'], 'shop', true, ['SERVER_PORT' => 'port'], '--port ${PORT}', false);

    expect(RustTooling::fromArray($tooling->toArray()))->toEqual($tooling);
});

test('stored tooling never lets a name, a variable or a flag reach a command unless it is one Coresmith wrote', function () {
    $tooling = RustTooling::fromArray([
        'binaries' => ['shop' => 'shop', 'x; rm -rf /' => 'shop', 'worker' => '../jobs', 'ok-bin' => 'ok_pkg'],
        'web' => 'missing',
        'locked' => 'yes',
        'listen' => ['SERVER_PORT' => 'port', 'LD_PRELOAD' => 'port', 'BIND_ADDRESS' => 'port'],
        'flag' => '--port ${PORT}; reboot',
        'grpc' => 1,
    ]);

    expect($tooling->binaries)->toBe(['shop' => 'shop', 'ok-bin' => 'ok_pkg'])
        ->and($tooling->web)->toBeNull()
        ->and($tooling->locked)->toBeFalse()
        ->and($tooling->listen)->toBe(['SERVER_PORT' => 'port'])
        ->and($tooling->flag)->toBeNull()
        ->and($tooling->grpc)->toBeFalse()
        ->and(RustTooling::fromArray(['binaries' => 'shop']))->toBeNull()
        ->and(RustTooling::fromArray(null))->toBeNull()
        ->and(RustTooling::fromArray(['binaries' => [], 'flag' => '--listen 127.0.0.1:${PORT}'])->flag)->toBe('--listen 127.0.0.1:${PORT}');
});

test('a Leptos site and its hash file read back the same, and a stored hash file name never reaches a command unless it is a plain file name', function () {
    $tooling = new RustTooling(['shop' => 'shop'], 'shop', true, [], null, false, true, 'hash.txt');
    $stored = fn(array $changes): RustTooling => RustTooling::fromArray([...$tooling->toArray(), ...$changes]);

    expect(RustTooling::fromArray($tooling->toArray()))->toEqual($tooling)
        ->and($stored(['hash' => '../hash.txt'])->hash)->toBeNull()
        ->and($stored(['hash' => 'hash.txt; reboot'])->hash)->toBeNull()
        ->and($stored(['site' => false])->hash)->toBeNull()
        ->and($stored(['site' => 'yes'])->site)->toBeFalse()
        ->and($stored(['web' => 'missing'])->site)->toBeFalse();
});
