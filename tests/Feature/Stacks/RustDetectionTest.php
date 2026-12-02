<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Services\Runtime\RepositoryProbe;
use App\Stacks\RustDetection;
use Tests\Support\ProbeOutput;

function rustDetectionOf(array $files, array $sources): ?array
{
    return app(RustDetection::class)->detect(app(RepositoryProbe::class)->parse(ProbeOutput::for($files) . ProbeOutput::rust($sources) . "@@done\n"));
}

function rustDetectionAxum(): string
{
    return "use axum::Router;\n\n#[tokio::main]\nasync fn main() {\n    let listener = tokio::net::TcpListener::bind(\"0.0.0.0:3000\").await.unwrap();\n    axum::serve(listener, Router::new()).await.unwrap();\n}\n";
}

test('a crate with one binary runs it, and its framework comes from Cargo.toml', function () {
    $detected = rustDetectionOf(['Cargo.toml' => "[package]\nname = \"shop\"\nedition = \"2024\"\n\n[dependencies]\naxum = \"0.8\"\ntokio = { version = \"1\", features = [\"full\"] }\n"], ['src/main.rs' => rustDetectionAxum()]);

    expect($detected['type'])->toBe('rust')
        ->and($detected['framework'])->toBe('axum')
        ->and($detected['fields'])->toBe(['main_package' => 'shop'])
        ->and($detected['options'])->toBe(['main_package' => ['shop']])
        ->and($detected['sources'])->toBe(['type' => 'From Cargo.toml', 'framework' => 'axum in Cargo.toml', 'main_package' => 'the only binary'])
        ->and($detected['unsettled'])->toBe([]);
});

test("Laravel Rust's skeleton is Laravel Rust, though its main.rs only calls the app's configuration", function () {
    $detected = rustDetectionOf(
        ['Cargo.toml' => "[package]\nname = \"laravel-rust-skeleton\"\nedition = \"2024\"\nrust-version = \"1.99\"\n\n[lib]\nname = \"app\"\n\n[dependencies]\nlaravel-rust = { version = \"0.1\", features = [\"database-postgres\", \"redis\", \"sqs\"] }\ntokio = { version = \"1\", features = [\"fs\", \"io-util\", \"macros\"] }\n"],
        ['src/main.rs' => "use std::process::ExitCode;\n\n#[global_allocator]\nstatic GLOBAL: mimalloc::MiMalloc = mimalloc::MiMalloc;\n\nfn main() -> ExitCode {\n    app::configure().run()\n}\n"],
    );

    expect($detected['framework'])->toBe('laravel-rust')
        ->and($detected['fields'])->toBe(['main_package' => 'laravel-rust-skeleton'])
        ->and($detected['sources']['framework'])->toBe('laravel-rust in Cargo.toml');
});

test('with several binaries, the one that starts a server is the web process, and the others stay available', function () {
    $detected = rustDetectionOf(
        ['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\naxum = \"0.8\"\n\n[[bin]]\nname = \"import\"\npath = \"tools/import.rs\"\n"],
        ['src/main.rs' => rustDetectionAxum(), 'src/bin/worker.rs' => "fn main() {\n    loop {}\n}\n", 'src/bin/mailer/main.rs' => "fn main() {}\n"],
    );

    expect($detected['fields'])->toBe(['main_package' => 'shop'])
        ->and($detected['options'])->toBe(['main_package' => ['import', 'mailer', 'shop', 'worker']])
        ->and($detected['sources']['main_package'])->toBe('the binary that starts a server');
});

test('several servers, or none Coresmith recognises, ask for the binary to run', function (array $sources, string $reason) {
    $detected = rustDetectionOf(['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\naxum = \"0.8\"\n"], $sources);

    expect($detected['fields'] ?? [])->not->toHaveKey('main_package', 'shop')
        ->and($detected['unsettled']['main_package'])->toContain($reason);
})->with([
    'two servers' => [['src/main.rs' => rustDetectionAxum(), 'src/bin/admin.rs' => rustDetectionAxum()], 'Several binaries start a server (admin, shop)'],
    'no server' => [['src/main.rs' => "fn main() {}\n", 'src/bin/admin.rs' => "fn main() {}\n"], 'Cargo builds several binaries (admin, shop) and none starts a server'],
]);

test("a workspace's members bring their binaries, and the framework comes from the web binary's own crate", function () {
    $detected = rustDetectionOf(
        [
            'Cargo.toml' => "[workspace]\nmembers = [\"crates/*\"]\n\n[workspace.dependencies]\nactix-web = \"4\"\n",
            'crates/api/Cargo.toml' => "[package]\nname = \"api\"\n\n[dependencies]\nactix-web = { workspace = true }\n",
            'crates/jobs/Cargo.toml' => "[package]\nname = \"jobs\"\n\n[dependencies]\ntokio = \"1\"\n",
        ],
        [
            'crates/api/src/main.rs' => "use actix_web::{App, HttpServer};\n\n#[actix_web::main]\nasync fn main() -> std::io::Result<()> {\n    HttpServer::new(|| App::new())\n        .bind((\"0.0.0.0\", 8080))?\n        .run()\n        .await\n}\n",
            'crates/jobs/src/main.rs' => "fn main() {}\n",
        ],
    );

    expect($detected['framework'])->toBe('actix-web')
        ->and($detected['fields'])->toBe(['main_package' => 'api'])
        ->and($detected['options'])->toBe(['main_package' => ['api', 'jobs']]);
});

test('a crate with no binary is a library, and a folder without Cargo.toml is not Rust', function () {
    expect(rustDetectionOf(['Cargo.toml' => "[package]\nname = \"helpers\"\n"], [])['unsettled']['type'])->toContain('looks like a library')
        ->and(rustDetectionOf(['go.mod' => "module shop\n"], []))->toBeNull();
});

test('a front end Trunk builds is a static site served from where Trunk writes it, with no binary to pick', function (array $files, array $markers, string $web, string $evidence) {
    $detected = app(RustDetection::class)->detect(app(RepositoryProbe::class)->parse(ProbeOutput::for($files, markers: $markers) . ProbeOutput::rust(['src/main.rs' => "fn main() {\n    yew::Renderer::<App>::new().render();\n}\n"]) . "@@done\n"));

    expect($detected['type'])->toBe('rust')
        ->and($detected['framework'])->toBe('trunk')
        ->and($detected['web'])->toBe($web)
        ->and($detected['fields'])->toBe(['main_package' => null])
        ->and($detected['sources'])->toBe(['type' => 'From Cargo.toml', 'framework' => $evidence, 'web_directory' => "Trunk builds into {$web}"]);
})->with([
    'Trunk.toml' => [['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nyew = { version = \"0.21\", features = [\"csr\"] }\n", 'Trunk.toml' => "[build]\ntarget = \"index.html\"\n"], ['index.html'], '/dist', 'From Trunk.toml'],
    'its own dist folder' => [['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nyew = \"0.21\"\n", 'Trunk.toml' => "[build]\ndist = \"site/out\"\n"], ['index.html'], '/site/out', 'From Trunk.toml'],
    'a dist folder outside the app' => [['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nyew = \"0.21\"\n", 'Trunk.toml' => "[build]\ndist = \"../out\"\n"], ['index.html'], '/dist', 'From Trunk.toml'],
    'Yew and index.html' => [['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nyew = \"0.21\"\n"], ['index.html'], '/dist', 'index.html and a front end in Cargo.toml'],
    'client-side Leptos' => [['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nleptos = { version = \"0.8\", features = [\"csr\"] }\n"], ['index.html'], '/dist', 'index.html and a front end in Cargo.toml'],
]);

test('Yew without index.html, and Leptos rendered on the server, are not Trunk sites', function (array $files, array $markers) {
    $detected = app(RustDetection::class)->detect(app(RepositoryProbe::class)->parse(ProbeOutput::for($files, markers: $markers) . ProbeOutput::rust(['src/main.rs' => rustDetectionAxum()]) . "@@done\n"));

    expect($detected['framework'])->not->toBe('trunk');
})->with([
    'no index.html' => [['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nyew = \"0.21\"\naxum = \"0.8\"\n"], []],
    'Leptos on the server' => [['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nleptos = { version = \"0.8\", features = [\"ssr\"] }\nleptos_axum = \"0.8\"\n"], ['index.html']],
]);

test('Dioxus is the framework only when the app runs on it, and an Axum server that renders with Dioxus stays Axum', function (string $dependencies, string $features, string $framework) {
    $detected = rustDetectionOf(['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\n{$dependencies}\n{$features}"], ['src/main.rs' => rustDetectionAxum()]);

    expect($detected['framework'])->toBe($framework);
})->with([
    'fullstack' => ["dioxus = { version = \"0.7\", features = [\"fullstack\", \"router\"] }\n", '', 'dioxus'],
    'web through a feature' => ["dioxus = { version = \"0.7\", features = [\"router\"] }\n", "[features]\ndefault = [\"web\"]\nweb = [\"dioxus/web\"]\nserver = [\"dioxus/server\"]\n", 'dioxus'],
    'web only' => ["dioxus = { version = \"0.7\", features = [\"router\"] }\n", "[features]\ndefault = [\"web\"]\nweb = [\"dioxus/web\"]\n", 'dioxus-web'],
    'server-side rendering inside Axum' => ["axum = \"0.8\"\ndioxus = { version = \"0.7.9\", default-features = false, features = [\"html\", \"macro\", \"signals\", \"hooks\"] }\ndioxus-ssr = \"0.7.9\"\n", '', 'axum'],
]);

test('a Dioxus web app is served from where dx bundles it, and a fullstack one runs what dx builds, with no binary to pick', function () {
    $web = rustDetectionOf(['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\ndioxus = \"0.7\"\n\n[features]\ndefault = [\"web\"]\nweb = [\"dioxus/web\"]\n"], ['src/main.rs' => "fn main() {\n    dioxus::launch(App);\n}\n"]);
    $fullstack = rustDetectionOf(['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\ndioxus = { version = \"0.7\", features = [\"fullstack\"] }\n\n[features]\nweb = [\"dioxus/web\"]\nserver = [\"dioxus/server\"]\n"], ['src/main.rs' => "fn main() {\n    dioxus::launch(App);\n}\n"]);

    expect([$web['framework'], $web['web'], $web['fields']])->toBe(['dioxus-web', '/.coresmith/dioxus/public', ['main_package' => null]])
        ->and($web['sources']['web_directory'])->toBe('dx bundles the web app into /.coresmith/dioxus/public')
        ->and([$fullstack['framework'], $fullstack['web'], $fullstack['fields']])->toBe(['dioxus', null, ['main_package' => null]]);
});
