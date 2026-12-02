<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryProbe;
use App\Stacks\RustChecks;
use Tests\Support\ProbeOutput;

function rustChecksOf(array $files, array $sources, ?string $binary = null): array
{
    $facts = app(RepositoryProbe::class)->parse(ProbeOutput::for($files) . ProbeOutput::rust($sources) . "@@done\n");

    return array_map(fn(Blocker $blocker): array => [$blocker->field, $blocker->reason], app(RustChecks::class)->checks($binary, $facts));
}

function rustChecksCargo(string $dependencies = "axum = \"0.8\"\n"): string
{
    return "[package]\nname = \"shop\"\n\n[dependencies]\n" . $dependencies;
}

test('an app that reads its port passes', function () {
    expect(rustChecksOf(['Cargo.toml' => rustChecksCargo()], ['src/main.rs' => "async fn main() {\n    let port = std::env::var(\"PORT\").unwrap();\n    axum::serve(listener, app).await.unwrap();\n}\n"]))->toBe([]);
});

test('a port written into the web binary stops setup with its file and line', function () {
    expect(rustChecksOf(['Cargo.toml' => rustChecksCargo()], ['src/main.rs' => "async fn main() {\n    let listener = tokio::net::TcpListener::bind(\"0.0.0.0:3000\").await.unwrap();\n}\n"]))
        ->toBe([['repository', 'src/main.rs listens on port 3000 (line 2), but Coresmith gives each app its own port in PORT, so visitors would get a 502.']]);
});

test('a nightly or beta toolchain is refused, since Coresmith builds with stable Rust', function (string $file, string $content, string $channel) {
    expect(rustChecksOf(['Cargo.toml' => rustChecksCargo(), $file => $content], ['src/main.rs' => "fn main() {}\n"]))
        ->toBe([['runtime_version', "{$file} asks for the {$channel} toolchain, and Coresmith builds with stable Rust."]]);
})->with([
    'a toolchain file' => ['rust-toolchain.toml', "[toolchain]\nchannel = \"nightly-2026-11-01\"\ncomponents = [\"rustfmt\"]\n", 'nightly'],
    'the older file' => ['rust-toolchain', "beta\n", 'beta'],
]);

test("an app on Shuttle's runtime is refused with what to change", function () {
    expect(rustChecksOf(['Cargo.toml' => rustChecksCargo("shuttle-runtime = \"0.57\"\nshuttle-axum = \"0.57\"\n")], ['src/main.rs' => "#[shuttle_runtime::main]\nasync fn main() -> shuttle_axum::ShuttleAxum {}\n"]))
        ->toBe([['framework', "This app starts through Shuttle's runtime, which only Shuttle's own platform runs."]]);
});

test("a binary Cargo doesn't build is refused, and a folder without Cargo.toml is too", function () {
    expect(rustChecksOf(['Cargo.toml' => rustChecksCargo()], ['src/main.rs' => "fn main() {}\n"], 'admin'))
        ->toBe([['main_package', "Cargo doesn't build a binary called admin here."]])
        ->and(rustChecksOf(['go.mod' => "module shop\n"], [])[0][0])->toBe('repository');
});

test('a Trunk front end has no server binary to check, while the toolchain and Shuttle checks still apply', function () {
    $facts = app(RepositoryProbe::class)->parse(ProbeOutput::for(['Cargo.toml' => rustChecksCargo("yew = \"0.21\"\n"), 'rust-toolchain' => "nightly\n"]) . ProbeOutput::rust(['src/main.rs' => "fn main() {\n    let listener = std::net::TcpListener::bind(\"0.0.0.0:3000\");\n}\n"]) . "@@done\n");
    $clean = app(RepositoryProbe::class)->parse(ProbeOutput::for(['Cargo.toml' => rustChecksCargo("yew = \"0.21\"\n")]) . ProbeOutput::rust(['src/main.rs' => "fn main() {\n    let listener = std::net::TcpListener::bind(\"0.0.0.0:3000\");\n}\n"]) . "@@done\n");

    expect(app(RustChecks::class)->checks('missing', $clean, 'trunk'))->toBe([])
        ->and(app(RustChecks::class)->checks(null, $facts, 'trunk')[0]->field)->toBe('runtime_version');
});

test('a Dioxus app on another line than the one dx builds is refused with the move to make', function (array $files, ?string $refusal) {
    $facts = app(RepositoryProbe::class)->parse(ProbeOutput::for($files) . ProbeOutput::rust(['src/main.rs' => "fn main() {\n    dioxus::launch(App);\n}\n"]) . "@@done\n");
    $blockers = app(RustChecks::class)->checks(null, $facts, 'dioxus');

    expect($blockers === [] ? null : [$blockers[0]->field, $blockers[0]->reason, $blockers[0]->fix])->toBe($refusal === null ? null : ['framework', $refusal, 'Move the app to Dioxus 0.7, then deploy.']);
})->with([
    'Dioxus 0.7' => [['Cargo.toml' => rustChecksCargo("dioxus = { version = \"0.7\", features = [\"fullstack\"] }\n")], null],
    'Dioxus 0.6' => [['Cargo.toml' => rustChecksCargo("dioxus = { version = \"0.6.3\", features = [\"web\"] }\n")], 'This app uses Dioxus 0.6. Coresmith builds Dioxus apps with dx 0.7.11, which only builds Dioxus 0.7.'],
    'the lock decides' => [['Cargo.toml' => rustChecksCargo("dioxus = \"*\"\n"), 'Cargo.lock' => "version = 4\n\n[[package]]\nname = \"dioxus\"\nversion = \"0.6.3\"\n"], 'This app uses Dioxus 0.6. Coresmith builds Dioxus apps with dx 0.7.11, which only builds Dioxus 0.7.'],
]);
