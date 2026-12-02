<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Deployment\ReleasePaths;
use App\Services\Runtime\NativeRustTools;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;
use App\Services\Runtime\ResolvedRuntime;
use App\Services\Runtime\Stack;
use App\Stacks\CargoLeptos;
use App\Stacks\Dioxus;
use App\Stacks\Route;
use App\Stacks\Rust;
use App\Stacks\RustTooling;
use App\Stacks\StorageSeed;
use App\Stacks\Trunk;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Support\ProbeOutput;

const RUST_CARGO = "PATH='/opt/asdf-data/installs/rust/1.100.1/bin':\"\$PATH\" CARGO_TARGET_DIR=\"\$HOME/.cache/coresmith/target\" CARGO_BUILD_BUILD_DIR=\"\$HOME/.cache/coresmith/target\" '/opt/asdf-data/installs/rust/1.100.1/bin/cargo'";

function rustDeployTooling(array $changes = []): RustTooling
{
    return RustTooling::fromArray([...(new RustTooling(['shop' => 'shop', 'worker' => 'shop'], 'shop', true, [], null, false))->toArray(), ...$changes]);
}

function rustDeployStack(?RustTooling $tooling = null): Stack
{
    return new Stack(['rust' => new ResolvedRuntime('rust', '1.100.1', 'Cargo.toml', 'rust-version = "1.85"', true)], languageTooling: ($tooling ?? rustDeployTooling())->toArray());
}

function rustDeployTrim(string $version = '1.100.1'): string
{
    return (new ReflectionMethod(Rust::class, 'trim'))->invoke(null, $version);
}

function rustDeployApp(array $attributes = [], ?RustTooling $tooling = null): Application
{
    return new Application(['type' => ApplicationType::Rust, 'framework' => 'axum', 'slug' => 'shop', 'system_user' => 'coresmith-app-shop', 'rust_version' => '1.100.1', 'base_port' => 4500, 'app_size' => 'small', 'stack' => ['language_tooling' => ($tooling ?? rustDeployTooling())->toArray()], ...$attributes]);
}

test('Rust apps speak through their own provider, on the rust runtime', function () {
    expect(ApplicationType::Rust->language())->toBeInstanceOf(Rust::class)
        ->and(ApplicationType::Rust->runtime())->toBe('rust')
        ->and(ApplicationType::Rust->language()->nativeTools())->toBeInstanceOf(NativeRustTools::class)
        ->and(ApplicationType::Rust->language()->usesFpm())->toBeFalse()
        ->and(ApplicationType::Rust->language()->storageSeed(rustDeployApp()))->toBe(StorageSeed::FromRelease)
        ->and(ApplicationType::Rust->language()->pathDirectories('/var/coresmith/apps/shop/releases/1'))->toBe(['/var/coresmith/apps/shop/releases/1/.coresmith/bin']);
});

test('dependencies download with the Rust Coresmith installed, locked when Cargo.lock is committed', function (bool $locked, string $fetch) {
    expect(ApplicationType::Rust->language()->install(rustDeployApp(), rustDeployStack(rustDeployTooling(['locked' => $locked]))))->toBe([RUST_CARGO . $fetch]);
})->with([
    'locked' => [true, ' fetch --locked'],
    'no Cargo.lock' => [false, ' fetch'],
]);

test('one release build makes every binary the app runs, into a target folder kept between deploys, and copies them into .coresmith/bin', function () {
    expect(ApplicationType::Rust->language()->build(rustDeployApp(), rustDeployStack()))->toBe([
        rustDeployTrim(),
        RUST_CARGO . " build --release --locked -p 'shop' --bin 'shop' --bin 'worker'",
        "mkdir -p .coresmith/bin && cp \"\$HOME/.cache/coresmith/target\"/release/'shop' .coresmith/bin/'shop' && cp \"\$HOME/.cache/coresmith/target\"/release/'worker' .coresmith/bin/'worker'",
    ]);
});

test('a Leptos site builds with cargo-leptos into the release, and only the server binary and its hash file are copied', function (?string $hash, string $copy) {
    $tooling = rustDeployTooling(['site' => true, 'hash' => $hash]);

    expect(ApplicationType::Rust->language()->build(rustDeployApp(['framework' => 'leptos'], $tooling), rustDeployStack($tooling)))->toBe([
        rustDeployTrim(),
        CargoLeptos::ensure(),
        "PATH='/opt/asdf-data/installs/rust/1.100.1/bin':\"\$PATH\" CARGO_TARGET_DIR=\"\$HOME/.cache/coresmith/target\" CARGO_BUILD_BUILD_DIR=\"\$HOME/.cache/coresmith/target\" LEPTOS_SITE_ROOT=.coresmith/site \"\$HOME/.cache/coresmith/tools/cargo-leptos-0.3.11\"/cargo-leptos build --release",
        $copy,
    ]);
})->with([
    'no hashed files' => [null, "mkdir -p .coresmith/bin && cp \"\$HOME/.cache/coresmith/target\"/release/'shop' .coresmith/bin/'shop'"],
    'hashed files' => ['hash.txt', "mkdir -p .coresmith/bin && cp \"\$HOME/.cache/coresmith/target\"/release/'shop' .coresmith/bin/'shop' && cp \"\$HOME/.cache/coresmith/target\"/release/'hash.txt' .coresmith/bin/'hash.txt'"],
]);

test('cargo-leptos comes from its release archive for the server, checked against the published checksum, once per app', function () {
    expect(CargoLeptos::ensure())->toContain('if [ ! -x "$tool/cargo-leptos" ]')
        ->toContain('https://github.com/leptos-rs/cargo-leptos/releases/download/v0.3.11/cargo-leptos-$target.tar.gz')
        ->toContain('x86_64|amd64) target=x86_64-unknown-linux-musl')
        ->toContain('aarch64|arm64) target=aarch64-unknown-linux-musl')
        ->toContain('sha256sum -c -')
        ->toContain('The cargo-leptos 0.3.11 download did not match its published checksum, so it was not used.');
});

test('a Leptos site runs with its site folder from the live release, its hash file when it has one, and the release must hold both', function () {
    $tooling = rustDeployTooling(['site' => true, 'hash' => 'hash.txt']);
    $application = rustDeployApp(['framework' => 'leptos'], $tooling);
    $paths = new ReleasePaths($application);

    expect(ApplicationType::Rust->language()->processEnvironment($application))->toBe(['LEPTOS_ENV' => 'PROD', 'LEPTOS_SITE_ROOT' => '.coresmith/site', 'LEPTOS_HASH_FILES' => 'true'])
        ->and(ApplicationType::Rust->language()->processEnvironment(rustDeployApp(['framework' => 'leptos'])))->toBe(['LEPTOS_ENV' => 'PROD'])
        ->and(array_keys(ApplicationType::Rust->language()->releaseChecks($application, $paths, '20261202120000')))->toBe(['.coresmith/bin/shop', '.coresmith/site']);
});

test('the Leptos settings come from the crate or from the workspace project that names it, only for apps set up as Leptos', function (string $framework, array $files, bool $site, ?string $hash) {
    $facts = app(RepositoryProbe::class)->parse(ProbeOutput::for($files) . ProbeOutput::rust(['src/main.rs' => "#[tokio::main]\nasync fn main() {\n    leptos_axum::serve(app()).await;\n}\n"]) . "@@done\n");
    $tooling = ApplicationType::Rust->language()->tooling(new Application(['type' => ApplicationType::Rust, 'framework' => $framework]), $facts);

    expect($tooling['site'])->toBe($site)
        ->and($tooling['hash'])->toBe($hash);
})->with([
    'the crate' => ['leptos', ['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nleptos_axum = \"0.8\"\n\n[package.metadata.leptos]\noutput-name = \"shop\"\nsite-root = \"target/site\"\n"], true, null],
    'hashed files' => ['leptos', ['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nleptos_axum = \"0.8\"\n\n[package.metadata.leptos]\nhash-files = true\n"], true, 'hash.txt'],
    'no metadata' => ['leptos', ['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nleptos_axum = \"0.8\"\n"], false, null],
    'set up as Axum' => ['axum', ['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\nleptos_axum = \"0.8\"\n\n[package.metadata.leptos]\noutput-name = \"shop\"\n"], false, null],
    'the workspace' => ['leptos', ['Cargo.toml' => "[package]\nname = \"shop\"\n\n[workspace]\nmembers = []\n\n[[workspace.metadata.leptos]]\nname = \"shop\"\nbin-package = \"shop\"\nlib-package = \"front\"\nhash-files = true\nhash-file-name = \"files.txt\"\n"], true, 'files.txt'],
]);

test('the web process runs its binary from the live release, with the arguments its framework needs and the flag its source reads', function (string $framework, ?string $flag, string $command) {
    $application = rustDeployApp(['framework' => $framework], rustDeployTooling(['flag' => $flag]));

    expect(ApplicationType::Rust->language()->webCommand($application))->toEndWith($command);
})->with([
    'Axum' => ['axum', null, '/.coresmith/bin/shop'],
    'a clap flag' => ['axum', '--port ${PORT}', '/.coresmith/bin/shop --port ${PORT}'],
    'Loco' => ['loco', null, '/.coresmith/bin/shop start --environment production'],
]);

test('each framework listens where Coresmith points it, and Loco links to the public address', function (string $framework, array $domains, array $expected) {
    $application = rustDeployApp(['framework' => $framework, ...$domains], rustDeployTooling(['listen' => ['BIND_ADDRESS' => 'address']]));

    expect(ApplicationType::Rust->language()->listenEnvironment($application))->toBe(['PORT' => '4500', 'HOST' => '127.0.0.1', 'BIND_ADDRESS' => '127.0.0.1:4500', ...$expected]);
})->with([
    'Axum' => ['axum', [], []],
    'Laravel Rust' => ['laravel-rust', [], ['SERVER_HOST' => '127.0.0.1', 'SERVER_PORT' => '4500']],
    'Rocket' => ['rocket', [], ['ROCKET_ADDRESS' => '127.0.0.1', 'ROCKET_PORT' => '4500']],
    'Loco with a domain' => ['loco', ['domain' => 'shop.example.com'], ['HOST' => 'https://shop.example.com', 'BINDING' => '127.0.0.1']],
    'Loco without one' => ['loco', [], ['HOST' => 'http://127.0.0.1:4500', 'BINDING' => '127.0.0.1']],
    'Leptos' => ['leptos', [], ['LEPTOS_SITE_ADDR' => '127.0.0.1:4500']],
]);

test('frameworks that need a secret get one at setup, and their production settings at every start', function () {
    $rust = ApplicationType::Rust->language();

    expect($rust->initialEnvironment('laravel-rust'))->toHaveKey('APP_KEY')
        ->and($rust->initialEnvironment('laravel-rust')['APP_KEY'])->toStartWith('base64:')
        ->and(strlen(base64_decode(substr($rust->initialEnvironment('laravel-rust')['APP_KEY'], 7), true)))->toBe(32)
        ->and(strlen($rust->initialEnvironment('loco')['JWT_SECRET']))->toBe(64)
        ->and(strlen(base64_decode($rust->initialEnvironment('rocket')['ROCKET_SECRET_KEY'], true)))->toBe(32)
        ->and($rust->initialEnvironment('axum'))->toBe([])
        ->and($rust->processEnvironment(rustDeployApp(['framework' => 'laravel-rust'])))->toBe(['APP_ENV' => 'production', 'APP_DEBUG' => 'false'])
        ->and($rust->processEnvironment(rustDeployApp(['framework' => 'loco'])))->toBe(['LOCO_ENV' => 'production']);
});

test("Laravel Rust and Loco run their migrations with the app's own binary, and other frameworks run none", function (string $framework, array $commands) {
    expect(ApplicationType::Rust->language()->migrations(rustDeployApp(['framework' => $framework]), rustDeployStack()))->toBe($commands);
})->with([
    'Laravel Rust' => ['laravel-rust', [".coresmith/bin/'shop' migrate --force"]],
    'Loco' => ['loco', [".coresmith/bin/'shop' db migrate --environment production"]],
    'Axum' => ['axum', []],
]);

test('a gRPC-only binary is proxied over HTTP/2, and the rest as usual', function () {
    expect(ApplicationType::Rust->language()->route(rustDeployApp([], rustDeployTooling(['grpc' => true]))))->toBe(Route::ReverseProxyHttp2)
        ->and(ApplicationType::Rust->language()->route(rustDeployApp()))->toBe(Route::ReverseProxy);
});

test('a failed Rust deploy says what stopped it and what to do', function (string $phase, string $output, string $explained) {
    expect(ApplicationType::Rust->language()->explain($phase, $output, rustDeployStack()))->toBe($explained);
})->with([
    'a compiler error' => [DeploymentPhases::BUILD, "   Compiling shop v0.1.0\nerror[E0425]: cannot find value `port` in this scope\n  --> src/main.rs:12:44\n", 'The Rust build stopped at src/main.rs line 12: cannot find value `port` in this scope. Fix it, then deploy again.'],
    'a stale lock' => [DeploymentPhases::DEPENDENCIES, "error: the lock file /var/coresmith/apps/shop/releases/1/Cargo.lock needs to be updated but --locked was passed to prevent this\n", "Cargo.lock doesn't match Cargo.toml. Run cargo update, commit Cargo.lock, then deploy again."],
    'out of memory' => [DeploymentPhases::BUILD, "error: could not compile `tokio` (lib)\n\nCaused by:\n  process didn't exit successfully: `rustc ...` (signal: 9, SIGKILL: kill)\n", 'The server ran out of memory while Rust compiled the app. Add CARGO_BUILD_JOBS=1 to the environment variables so Cargo builds one crate at a time, or move the app to a server with more memory, then deploy again.'],
]);

test('tooling comes from the repository: every binary with its package, the web one, the lock, and how it listens', function () {
    $facts = app(RepositoryProbe::class)->parse(ProbeOutput::for(['Cargo.toml' => "[package]\nname = \"shop\"\n\n[dependencies]\naxum = \"0.8\"\n", 'Cargo.lock' => "version = 4\n"]) . ProbeOutput::rust([
        'src/main.rs' => "#[tokio::main]\nasync fn main() {\n    let addr = std::env::var(\"BIND_ADDRESS\").unwrap();\n    let listener = tokio::net::TcpListener::bind(addr).await.unwrap();\n    axum::serve(listener, app()).await.unwrap();\n}\n",
        'src/bin/worker.rs' => "fn main() {}\n",
    ]) . "@@done\n");

    expect(ApplicationType::Rust->language()->tooling(new Application(['type' => ApplicationType::Rust]), $facts))->toBe([
        'binaries' => ['shop' => 'shop', 'worker' => 'shop'],
        'web' => 'shop',
        'locked' => true,
        'listen' => ['BIND_ADDRESS' => 'address'],
        'flag' => null,
        'grpc' => false,
        'site' => false,
        'hash' => null,
    ]);
});

test('a Trunk front end builds with Trunk and is served as a single-page site, with no process of its own', function () {
    $application = rustDeployApp(['framework' => 'trunk', 'web_directory' => '/dist', 'main_package' => null]);
    $rust = ApplicationType::Rust->language();
    $paths = new ReleasePaths($application);

    expect($rust->build($application, rustDeployStack()))->toBe([
        rustDeployTrim(),
        Trunk::ensure(),
        "PATH='/opt/asdf-data/installs/rust/1.100.1/bin':\"\$PATH\" CARGO_TARGET_DIR=\"\$HOME/.cache/coresmith/target\" CARGO_BUILD_BUILD_DIR=\"\$HOME/.cache/coresmith/target\" \"\$HOME/.cache/coresmith/tools/trunk-0.22.2\"/trunk build --release",
    ])
        ->and($rust->route($application))->toBe(Route::SinglePage)
        ->and($rust->webCommand($application))->toBeNull()
        ->and($rust->listenEnvironment($application))->toBe([])
        ->and($rust->migrations($application, rustDeployStack()))->toBe([])
        ->and($rust->releaseChecks($application, $paths, '20261202120000'))->toBe(['dist/' => 'test -d ' . escapeshellarg($paths->webRoot('20261202120000'))]);
});

test('Trunk comes from its release archive for the server, checked against the published checksum, once per app', function () {
    expect(Trunk::ensure())->toContain('if [ ! -x "$tool/trunk" ]')
        ->toContain('https://github.com/trunk-rs/trunk/releases/download/v0.22.2/trunk-$target.tar.gz')
        ->toContain('x86_64|amd64) target=x86_64-unknown-linux-musl')
        ->toContain('aarch64|arm64) target=aarch64-unknown-linux-musl')
        ->toContain('sha256sum -c -')
        ->toContain('The Trunk 0.22.2 download did not match its published checksum, so it was not used.');
});

test('a build clears the Rust build cache when Rust changed since the last build, and says so, and keeps it otherwise', function () {
    $home = sys_get_temp_dir() . '/coresmith-rust-cache-' . Str::random(8);
    $run = fn(string $version): string => Process::env(['HOME' => $home])->run(['bash', '-c', rustDeployTrim($version)])->throw()->output();
    $target = $home . '/.cache/coresmith/target';

    expect($run('1.100.1'))->toBe('')
        ->and(trim((string) file_get_contents($target . '/.coresmith-rust')))->toBe('1.100.1');

    file_put_contents($target . '/built', 'x');

    expect($run('1.100.1'))->toBe('')
        ->and(file_exists($target . '/built'))->toBeTrue()
        ->and($run('1.101.0'))->toBe("Rust is now 1.101.0, so Coresmith cleared the build cache the last version made. This build compiles every crate again.\n")
        ->and(file_exists($target . '/built'))->toBeFalse()
        ->and(trim((string) file_get_contents($target . '/.coresmith-rust')))->toBe('1.101.0')
        ->and(rustDeployTrim())->toContain('-gt 6144')->toContain('The Rust build cache passed 6 GB, so Coresmith cleared it. This build compiles every crate again.');

    File::deleteDirectory($home);
});

test('a fullstack Dioxus app bundles with dx and runs the server dx builds, and a web-only one is served as a single-page site', function () {
    $fullstack = rustDeployApp(['framework' => 'dioxus', 'main_package' => null]);
    $web = rustDeployApp(['framework' => 'dioxus-web', 'main_package' => null, 'web_directory' => '/.coresmith/dioxus/public']);
    $rust = ApplicationType::Rust->language();
    $paths = new ReleasePaths($fullstack);
    $bundle = "PATH='/opt/asdf-data/installs/rust/1.100.1/bin':\"\$PATH\" CARGO_TARGET_DIR=\"\$HOME/.cache/coresmith/target\" CARGO_BUILD_BUILD_DIR=\"\$HOME/.cache/coresmith/target\" \"\$HOME/.cache/coresmith/tools/dx-0.7.11\"/dx bundle --web --release --out-dir .coresmith/dioxus";

    expect($rust->build($fullstack, rustDeployStack()))->toBe([rustDeployTrim(), Dioxus::ensure(), $bundle])
        ->and($rust->build($web, rustDeployStack()))->toBe([rustDeployTrim(), Dioxus::ensure(), $bundle])
        ->and($rust->webCommand($fullstack))->toBe('/var/coresmith/apps/shop/current/.coresmith/dioxus/server')
        ->and($rust->listenEnvironment($fullstack))->toBe(['PORT' => '4500', 'HOST' => '127.0.0.1', 'IP' => '127.0.0.1'])
        ->and($rust->route($fullstack))->toBe(Route::ReverseProxy)
        ->and(array_keys($rust->releaseChecks($fullstack, $paths, '20261202120000')))->toBe(['.coresmith/dioxus/server'])
        ->and($rust->webCommand($web))->toBeNull()
        ->and($rust->route($web))->toBe(Route::SinglePage)
        ->and($rust->listenEnvironment($web))->toBe([])
        ->and(array_keys($rust->releaseChecks($web, $paths, '20261202120000')))->toBe(['.coresmith/dioxus/public/']);
});

test('dx comes from its release archive for the server, checked against the published checksum, once per app', function () {
    expect(Dioxus::ensure())->toContain('if [ ! -x "$tool/dx" ]')
        ->toContain('https://github.com/DioxusLabs/dioxus/releases/download/v0.7.11/dx-$target')
        ->toContain('x86_64|amd64) target=x86_64-unknown-linux-gnu')
        ->toContain('aarch64|arm64) target=aarch64-unknown-linux-gnu')
        ->toContain("grep 'tar\\.gz$'")
        ->toContain('The dx 0.7.11 download did not match its published checksum, so it was not used.');
});

test('a Laravel Rust deploy notes that src/app.rs should trust Coresmith as its proxy, and says nothing once it does or for other apps', function (string $framework, ?string $configuration, bool $noted) {
    $facts = new RepositoryFacts($configuration === null ? [] : ['src/app.rs' => $configuration], complete: true);
    $notes = ApplicationType::Rust->language()->deployNotes(rustDeployApp(['framework' => $framework]), $facts);

    expect($notes)->toBe($noted ? ['laravel rust: src/app.rs trusts no proxy, so the app sees every visitor as 127.0.0.1 and builds http:// links. Add middleware.trust_proxies(["127.0.0.1"]) to it, then deploy.'] : []);
})->with([
    'no proxy trusted' => ['laravel-rust', "pub fn configure() -> ApplicationBuilder {\n    Application::configure()\n}\n", true],
    'proxy trusted' => ['laravel-rust', "        .with_middleware(|middleware, _| {\n            middleware.trust_proxies([\"127.0.0.1\"]);\n        })\n", false],
    'no src/app.rs to read' => ['laravel-rust', null, false],
    'another framework' => ['axum', "pub fn configure() {}\n", false],
]);
