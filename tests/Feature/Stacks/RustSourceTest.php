<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Stacks\RustSource;

function rustSourceOf(array $files): RustSource
{
    return new RustSource(array_map(fn(array $lines): array => array_map(fn(int $number, string $text): array => [$number, $text], array_keys($lines), $lines), $files));
}

test('an address written into the code is found with its file, line and port, in the shape each framework writes it', function (string $line, string $port) {
    $source = rustSourceOf(['src/main.rs' => [12 => $line]]);

    expect($source->hardcoded())->toBe([['src/main.rs', 12, $line, $port]]);
})->with([
    'Axum' => ['    let listener = tokio::net::TcpListener::bind("0.0.0.0:3000").await.unwrap();', '3000'],
    'Actix Web and ntex' => ['        .bind(("127.0.0.1", 8080))?', '8080'],
    'Warp' => ['    warp::serve(routes).run(([127, 0, 0, 1], 3030)).await;', '3030'],
    'hyper' => ['    let addr = SocketAddr::from(([127, 0, 0, 1], 3000));', '3000'],
    'Tide' => ['    app.listen("127.0.0.1:8080").await?;', '8080'],
    'Salvo' => ['    let acceptor = TcpListener::new("0.0.0.0:5800").bind().await;', '5800'],
    'tonic' => ['    let addr = "[::1]:50051".parse()?;', '50051'],
    'Poem' => ['    Server::new(TcpListener::bind("localhost:3000"))', '3000'],
]);

test('an address built from the environment or a variable is not written into the code', function (string $line) {
    expect(rustSourceOf(['src/main.rs' => [3 => $line]])->hardcoded())->toBe([]);
})->with([
    'a PORT read with a fallback' => ['    let listener = TcpListener::bind(env::var("BIND").unwrap_or("0.0.0.0:3000".into())).await?;'],
    'a formatted address' => ['    let listener = TcpListener::bind(format!("0.0.0.0:{port}")).await?;'],
    'a port variable' => ['        .bind(("0.0.0.0", port))?'],
    'an address variable' => ['    axum::serve(listener, app).await.unwrap();'],
]);

test('the variables an app reads for its address are found, PORT counts as read, and others become what Coresmith sets', function () {
    $source = rustSourceOf([
        'src/main.rs' => [4 => '    let port: u16 = std::env::var("PORT").ok().and_then(|p| p.parse().ok()).unwrap_or(3000);', 9 => '    let bind = dotenvy::var("BIND_ADDRESS")?;'],
        'src/config.rs' => [7 => '    #[arg(long, env = "SERVER_PORT", default_value_t = 8080)]', 8 => '    port: u16,'],
    ]);

    expect($source->readsPort())->toBeTrue()
        ->and($source->variables())->toBe(['BIND_ADDRESS' => 'address', 'SERVER_PORT' => 'port'])
        ->and(rustSourceOf(['src/main.rs' => [1 => 'let key = env::var("APP_KEY")?;']])->readsPort())->toBeFalse();
});

test('a clap flag for the port or address is passed with the port Coresmith gives, and one that already reads the environment is left alone', function (array $lines, ?string $flag) {
    expect(rustSourceOf(['src/main.rs' => $lines])->flag())->toBe($flag);
})->with([
    'a port field on the next line' => [[20 => '    #[arg(long, default_value_t = 3000)]', 21 => '    port: u16,'], '--port ${PORT}'],
    'a named address' => [[20 => '    #[arg(long = "listen", default_value = "127.0.0.1:3000")]', 21 => '    listen_on: String,'], '--listen 127.0.0.1:${PORT}'],
    'an address field' => [[5 => '    #[clap(long, default_value = "0.0.0.0:8080")] pub addr: String,'], '--addr 127.0.0.1:${PORT}'],
    'one reading the environment' => [[20 => '    #[arg(long, env = "PORT", default_value_t = 3000)]', 21 => '    port: u16,'], null],
    'an unrelated flag' => [[20 => '    #[arg(long)]', 21 => '    verbose: bool,'], null],
]);

test('a binary serves when it starts a server or a framework that does, and a gRPC-only service is told apart', function () {
    $source = rustSourceOf([
        'src/main.rs' => [10 => '    axum::serve(listener, app).await?;'],
        'src/bin/worker.rs' => [3 => '    loop { process_jobs().await; }'],
        'src/bin/rocket.rs' => [1 => '#[launch]'],
        'src/bin/grpc.rs' => [8 => '    Server::builder()', 9 => '        .add_service(GreeterServer::new(greeter))'],
    ]);

    expect($source->serves('src/main.rs'))->toBeTrue()
        ->and($source->serves('src/bin/worker.rs'))->toBeFalse()
        ->and($source->serves('src/bin/rocket.rs'))->toBeTrue()
        ->and($source->grpcOnly('src/bin/grpc.rs'))->toBeTrue()
        ->and($source->grpcOnly('src/main.rs'))->toBeFalse();
});
