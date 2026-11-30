<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Services\Network\AddressResolver;
use App\Services\Network\NativeAddressResolver;
use App\Services\Network\SeededAddressResolver;
use Illuminate\Support\Facades\Cache;

test('the seeded resolver answers seeded names and wildcards, and asks DNS for the rest', function () {
    Cache::put(SeededAddressResolver::CACHE_KEY, ['*.apps.harbor.invalid' => ['203.0.113.40'], 'exact.example.invalid' => ['198.51.100.9']]);
    $resolver = app(SeededAddressResolver::class);

    expect($resolver->addresses('pier.apps.harbor.invalid'))->toBe(['203.0.113.40'])
        ->and($resolver->addresses('Pier.Apps.Harbor.Invalid.'))->toBe(['203.0.113.40'])
        ->and($resolver->addresses('exact.example.invalid'))->toBe(['198.51.100.9'])
        ->and($resolver->addresses('apps.harbor.invalid'))->toBe([])
        ->and($resolver->addresses('other.example.invalid'))->toBe([]);
});

test('only the browser test environment takes addresses from the seed', function () {
    app()['env'] = 'e2e';

    expect(app(AddressResolver::class))->toBeInstanceOf(SeededAddressResolver::class);
});

test('every other environment asks DNS', function () {
    expect(app(AddressResolver::class))->toBeInstanceOf(NativeAddressResolver::class);
});
