<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Services\Runtime\RepositoryFacts;
use App\Stacks\RustFrameworks;
use App\Stacks\RustManifest;
use App\Stacks\RustSource;

function rustFrameworksClaiming(array $dependencies, array $lines = [], ?string $web = 'src/main.rs'): string
{
    $manifest = RustManifest::from(new RepositoryFacts(['Cargo.toml' => "[package]\nname = \"app\"\n\n[dependencies]\n" . implode("\n", array_map(fn(string $crate): string => "{$crate} = \"1\"", $dependencies)) . "\n"], complete: true));
    $source = new RustSource(['src/main.rs' => array_map(fn(int $number, string $text): array => [$number, $text], array_keys($lines), $lines)]);

    return RustFrameworks::claiming($manifest, $source, $web);
}

test('the framework is the most specific one Cargo.toml names, so frameworks built on Axum or Actix Web are not taken for them', function (array $dependencies, string $framework) {
    expect(rustFrameworksClaiming($dependencies))->toBe($framework);
})->with([
    'Laravel Rust over Axum' => [['axum', 'laravel-rust', 'tokio'], 'laravel-rust'],
    'Loco over Axum' => [['axum', 'loco-rs'], 'loco'],
    'Leptos with Axum' => [['axum', 'leptos', 'leptos_axum'], 'leptos'],
    'Leptos with Actix Web' => [['actix-web', 'leptos', 'leptos_actix'], 'leptos'],
    'Rocket' => [['rocket'], 'rocket'],
    'Actix Web' => [['actix-web', 'serde'], 'actix-web'],
    'Axum' => [['axum', 'tower-http'], 'axum'],
    'Warp' => [['warp'], 'warp'],
    'hyper on its own' => [['hyper', 'hyper-util'], 'hyper'],
    'nothing known' => [['tokio', 'serde'], 'other'],
]);

test('tonic is the framework only for a binary that serves gRPC alone; beside an HTTP framework, the HTTP one wins', function () {
    $grpc = [8 => '    Server::builder()', 9 => '        .add_service(GreeterServer::new(greeter))'];

    expect(rustFrameworksClaiming(['tonic', 'prost'], $grpc))->toBe('tonic')
        ->and(rustFrameworksClaiming(['tonic', 'axum'], [...$grpc, 12 => '    axum::serve(listener, app).await?;']))->toBe('axum')
        ->and(rustFrameworksClaiming(['tonic'], [3 => 'let client = GreeterClient::connect(url).await?;']))->toBe('other');
});

test('each framework names its label, the environment it starts with and the variables it listens on', function () {
    expect(RustFrameworks::label('laravel-rust'))->toBe('Laravel Rust')
        ->and(RustFrameworks::environment('laravel-rust'))->toBe(['APP_ENV' => 'production', 'APP_DEBUG' => 'false'])
        ->and(RustFrameworks::listen('laravel-rust'))->toBe(['SERVER_HOST' => 'host', 'SERVER_PORT' => 'port'])
        ->and(RustFrameworks::listen('loco'))->toBe(['BINDING' => 'host', 'HOST' => 'url'])
        ->and(RustFrameworks::listen('rocket'))->toBe(['ROCKET_ADDRESS' => 'host', 'ROCKET_PORT' => 'port'])
        ->and(RustFrameworks::listen('axum'))->toBe([])
        ->and(RustFrameworks::label('unknown'))->toBeNull()
        ->and(RustFrameworks::evidence('axum', RustManifest::from(new RepositoryFacts(['Cargo.toml' => "[dependencies]\naxum = \"0.8\"\n"], complete: true))))->toBe('axum in Cargo.toml')
        ->and(array_column(RustFrameworks::options(), 'value'))->toContain('laravel-rust', 'axum', 'other');
});
