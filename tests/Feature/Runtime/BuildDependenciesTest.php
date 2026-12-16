<?php

declare(strict_types=1);

use App\Services\Runtime\BuildDependencies;

test('php gets the build packages asdf-php builds with', function () {
    expect(BuildDependencies::for('php', 'ubuntu'))->toContain('autoconf', 'bison', 're2c', 'pkg-config', 'libicu-dev', 'libgd-dev', 'libedit-dev', 'gettext', 'zlib1g-dev')
        ->and(BuildDependencies::for('php', 'rocky'))->toContain('autoconf', 'bison', 're2c', 'pkgconf-pkg-config', 'libicu-devel', 'gd-devel', 'libedit-devel', 'gettext', 'zlib-devel');
});

test('php gets the headers for every library php-build configures, and sodium and gmp so neither is left out', function () {
    expect(BuildDependencies::for('php', 'ubuntu'))->toContain('libbz2-dev', 'libtidy-dev', 'libxslt1-dev', 'libsodium-dev', 'libgmp-dev')
        ->and(BuildDependencies::for('php', 'debian'))->toContain('libbz2-dev', 'libtidy-dev', 'libxslt1-dev', 'libsodium-dev', 'libgmp-dev')
        ->and(BuildDependencies::for('php', 'rocky'))->toContain('bzip2-devel', 'libtidy-devel', 'libxslt-devel', 'libsodium-devel', 'gmp-devel')
        ->and(BuildDependencies::for('php', 'almalinux'))->toContain('bzip2-devel', 'libtidy-devel', 'libxslt-devel', 'libsodium-devel', 'gmp-devel');
});

test('php gets bzip2 itself, since php-build unpacks a .tar.bz2 and a minimal image has no bzip2', function (string $os) {
    expect(BuildDependencies::for('php', $os))->toContain('bzip2');
})->with(['ubuntu', 'debian', 'rocky', 'almalinux', 'fedora', 'amzn']);

test('node gets libatomic where a fresh system leaves it out, since Node 25 and newer do not start without it', function (string $os) {
    expect(BuildDependencies::for('nodejs', $os))->toContain('libatomic');
})->with(['rocky', 'almalinux', 'fedora', 'amzn']);

test('ruby gets a rust compiler, so it is built with yjit', function () {
    expect(BuildDependencies::for('ruby', 'ubuntu'))->toContain('rustc')
        ->and(BuildDependencies::for('ruby', 'debian'))->toContain('rustc')
        ->and(BuildDependencies::for('ruby', 'rocky'))->toContain('rust')
        ->and(BuildDependencies::for('ruby', 'fedora'))->toContain('rust')
        ->and(BuildDependencies::for('php', 'ubuntu'))->not->toContain('rustc')
        ->and(BuildDependencies::for('nodejs', 'rocky'))->not->toContain('rust');
});

test('a prebuilt ruby still gets the headers native gems build against, but not rust or patch, which only compiling ruby needs', function () {
    expect(BuildDependencies::forPrebuilt('ruby', 'ubuntu'))->toContain('libssl-dev', 'libyaml-dev', 'libffi-dev', 'zlib1g-dev', 'libgmp-dev', 'libreadline-dev')
        ->and(BuildDependencies::forPrebuilt('ruby', 'ubuntu'))->not->toContain('rustc')
        ->and(BuildDependencies::forPrebuilt('ruby', 'ubuntu'))->not->toContain('patch')
        ->and(BuildDependencies::forPrebuilt('ruby', 'rocky'))->toContain('openssl-devel', 'libyaml-devel')
        ->and(BuildDependencies::forPrebuilt('ruby', 'rocky'))->not->toContain('rust')
        ->and(BuildDependencies::compilingOnly('ruby', 'debian'))->toBe(['patch', 'rustc'])
        ->and(BuildDependencies::compilingOnly('ruby', 'fedora'))->toBe(['patch', 'rust'])
        ->and(BuildDependencies::compilingOnly('php', 'ubuntu'))->toBe([])
        ->and(BuildDependencies::compilingOnly('ruby', 'arch'))->toBe([]);
});

test('ruby gets gmp and patch as well', function () {
    expect(BuildDependencies::for('ruby', 'ubuntu'))->toContain('libgmp-dev', 'patch')
        ->and(BuildDependencies::for('ruby', 'rocky'))->toContain('gmp-devel', 'patch');
});
