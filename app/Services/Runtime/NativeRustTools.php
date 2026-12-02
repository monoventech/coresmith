<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Runtime;

use App\Models\Server;

final class NativeRustTools extends NativeTools
{
    public const LINKER = 'the C compiler and linker Rust builds with';

    private const COMPILERS = ['apt' => ['build-essential', 'pkg-config'], 'dnf' => ['gcc', 'gcc-c++', 'make', 'pkgconf-pkg-config']];

    private const PACKAGES = [
        'openssl-sys' => ['apt' => ['libssl-dev'], 'dnf' => ['openssl-devel']],
        'pq-sys' => ['apt' => ['libpq-dev'], 'dnf' => ['libpq-devel']],
        'mysqlclient-sys' => ['apt' => ['default-libmysqlclient-dev'], 'dnf' => ['mariadb-connector-c-devel']],
        'clang-sys' => ['apt' => ['libclang-dev'], 'dnf' => ['clang-devel']],
        'prost-build' => ['apt' => ['protobuf-compiler'], 'dnf' => ['protobuf-compiler']],
        'tonic-build' => ['apt' => ['protobuf-compiler'], 'dnf' => ['protobuf-compiler']],
        'cmake' => ['apt' => ['cmake'], 'dnf' => ['cmake']],
    ];

    public function find(string $appDirectory): string
    {
        $names = implode('|', array_map(fn(string $name): string => preg_quote($name, '/'), array_keys(self::PACKAGES)));
        $locks = implode(' ', array_map(escapeshellarg(...), array_values(array_unique([$appDirectory . '/Cargo.lock', dirname($appDirectory) . '/Cargo.lock', dirname($appDirectory, 2) . '/Cargo.lock']))));

        return 'grep -ohE ' . escapeshellarg('^name = "(' . $names . ')"$') . " {$locks} 2>/dev/null | sed -E " . escapeshellarg('s/^name = "(.*)"$/\1/') . ' | sort -u';
    }

    public function needed(Server $server, string $found): array
    {
        $family = BuildDependencies::family($server->os_name);

        return $family === null ? [] : [self::LINKER => self::COMPILERS[$family], ...parent::needed($server, $found)];
    }

    protected function packages(): array
    {
        return self::PACKAGES;
    }
}
