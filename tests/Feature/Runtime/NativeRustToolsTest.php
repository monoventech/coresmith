<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Models\Server;
use App\Services\Runtime\NativeRustTools;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

test('every Rust build gets a C compiler, linker and pkg-config, and crates that build against system libraries get those too', function () {
    $tools = app(NativeRustTools::class);
    $ubuntu = Server::factory()->make(['os_name' => 'ubuntu']);
    $rocky = Server::factory()->make(['os_name' => 'rocky']);

    expect($tools->needed($ubuntu, ''))->toBe([NativeRustTools::LINKER => ['build-essential', 'pkg-config']])
        ->and($tools->needed($ubuntu, "openssl-sys\nprost-build\n"))->toBe([
            NativeRustTools::LINKER => ['build-essential', 'pkg-config'],
            'openssl-sys' => ['libssl-dev'],
            'prost-build' => ['protobuf-compiler'],
        ])
        ->and($tools->needed($rocky, 'pq-sys'))->toBe([
            NativeRustTools::LINKER => ['gcc', 'gcc-c++', 'make', 'pkgconf-pkg-config'],
            'pq-sys' => ['libpq-devel'],
        ]);
});

test("the crates are read from the app's Cargo.lock or a workspace's, and only exact package names count", function () {
    $root = sys_get_temp_dir() . '/coresmith-native-rust-' . bin2hex(random_bytes(4));
    mkdir($root . '/crates/api', 0777, true);
    file_put_contents($root . '/Cargo.lock', "version = 4\n\n[[package]]\nname = \"openssl-sys\"\nversion = \"0.9.111\"\n\n[[package]]\nname = \"openssl-sys-extras\"\nversion = \"0.1.0\"\n\n[[package]]\nname = \"tonic-build\"\nversion = \"0.14.2\"\n");

    $found = Process::run(['bash', '-c', app(NativeRustTools::class)->find($root . '/crates/api')])->output();
    File::deleteDirectory($root);

    expect(preg_split('/\s+/', trim($found)))->toBe(['openssl-sys', 'tonic-build']);
});
