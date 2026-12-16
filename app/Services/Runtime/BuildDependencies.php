<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Runtime;

final class BuildDependencies
{
    private const DEPENDENCIES = [
        'php' => [
            'apt' => [
                'autoconf',
                'bison',
                'build-essential',
                'bzip2',
                'gettext',
                'libbz2-dev',
                'libcurl4-openssl-dev',
                'libedit-dev',
                'libfreetype6-dev',
                'libgd-dev',
                'libgmp-dev',
                'libicu-dev',
                'libjpeg-dev',
                'libonig-dev',
                'libpng-dev',
                'libpq-dev',
                'libreadline-dev',
                'libsodium-dev',
                'libsqlite3-dev',
                'libssl-dev',
                'libtidy-dev',
                'libxml2-dev',
                'libxslt1-dev',
                'libzip-dev',
                'pkg-config',
                're2c',
                'zlib1g-dev',
            ],
            'dnf' => [
                'autoconf',
                'bison',
                'gcc',
                'gcc-c++',
                'make',
                'gettext',
                'bzip2',
                'bzip2-devel',
                'libcurl-devel',
                'libedit-devel',
                'freetype-devel',
                'gd-devel',
                'gmp-devel',
                'libicu-devel',
                'libjpeg-turbo-devel',
                'oniguruma-devel',
                'libpng-devel',
                'libpq-devel',
                'readline-devel',
                'libsodium-devel',
                'sqlite-devel',
                'openssl-devel',
                'libtidy-devel',
                'libxml2-devel',
                'libxslt-devel',
                'libzip-devel',
                'pkgconf-pkg-config',
                're2c',
                'zlib-devel',
            ],
        ],
        'nodejs' => [
            'apt' => ['python3', 'g++', 'make'],
            'dnf' => ['python3', 'gcc-c++', 'libatomic', 'make'],
        ],
        'ruby' => [
            'apt' => ['libssl-dev', 'libreadline-dev', 'zlib1g-dev', 'libyaml-dev', 'libffi-dev', 'libgmp-dev', 'patch', 'rustc'],
            'dnf' => ['openssl-devel', 'readline-devel', 'zlib-devel', 'libyaml-devel', 'libffi-devel', 'gmp-devel', 'patch', 'rust'],
        ],
    ];

    private const COMPILING_ONLY = [
        'ruby' => [
            'apt' => ['patch', 'rustc'],
            'dnf' => ['patch', 'rust'],
        ],
    ];

    private const FAMILIES = [
        'ubuntu' => 'apt',
        'debian' => 'apt',
        'rocky' => 'dnf',
        'almalinux' => 'dnf',
        'fedora' => 'dnf',
        'amzn' => 'dnf',
    ];

    public static function family(?string $osName): ?string
    {
        return self::FAMILIES[$osName] ?? null;
    }

    /**
     * @return list<string>
     */
    public static function for(string $runtime, ?string $osName): array
    {
        $family = self::FAMILIES[$osName] ?? null;

        if ($family === null) {
            return [];
        }

        return self::DEPENDENCIES[$runtime][$family] ?? [];
    }

    /**
     * @return list<string>
     */
    public static function forPrebuilt(string $runtime, ?string $osName): array
    {
        return array_values(array_diff(self::for($runtime, $osName), self::compilingOnly($runtime, $osName)));
    }

    /**
     * @return list<string>
     */
    public static function compilingOnly(string $runtime, ?string $osName): array
    {
        $family = self::FAMILIES[$osName] ?? null;

        return $family === null ? [] : self::COMPILING_ONLY[$runtime][$family] ?? [];
    }
}
