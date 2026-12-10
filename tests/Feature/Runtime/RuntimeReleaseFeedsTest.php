<?php

declare(strict_types=1);

use App\Exceptions\ReleaseFeedUnavailable;
use App\Services\Runtime\ReleaseFeeds;
use Illuminate\Support\Facades\Http;

function releaseFeedsJava(array $x64, array $aarch64): Closure
{
    return fn($request) => Http::response(['releases' => str_contains((string) $request->url(), 'architecture=aarch64') ? $aarch64 : $x64]);
}

it('reads each runtime from where its installer downloads, keeping stable versions built for both Linux architectures', function (string $runtime, array $fake, array $versions) {
    Http::preventStrayRequests();
    Http::fake($fake);

    expect(app(ReleaseFeeds::class)->fetch($runtime))->toBe($versions);
})->with([
    'php from php.net' => ['php', fn() => ['www.php.net/*' => Http::response(['8.5.13' => ['date' => '20 Nov 2026'], '8.6.0' => ['date' => '19 Nov 2026'], '8.0.30' => ['date' => '03 Aug 2023']])], ['8.6.0' => null, '8.5.13' => null, '8.0.30' => null]],
    'node from its dist index' => ['nodejs', fn() => ['nodejs.org/*' => Http::response([
        ['version' => 'v27.0.0-alpha.0.2.0', 'files' => ['linux-x64', 'linux-arm64']],
        ['version' => 'v24.24.0', 'files' => ['linux-arm64', 'linux-ppc64le', 'linux-x64']],
        ['version' => 'v24.23.0', 'files' => ['linux-x64']],
    ])], ['24.24.0' => null]],
    'bun from its GitHub releases' => ['bun', fn() => ['api.github.com/repos/oven-sh/bun/*' => Http::response([
        ['tag_name' => 'canary', 'draft' => false, 'prerelease' => true, 'assets' => [['name' => 'bun-linux-x64.zip'], ['name' => 'bun-linux-aarch64.zip']]],
        ['tag_name' => 'bun-v1.4.5', 'draft' => false, 'prerelease' => false, 'assets' => [['name' => 'bun-linux-x64.zip'], ['name' => 'bun-linux-aarch64.zip']]],
        ['tag_name' => 'bun-v1.4.4', 'draft' => true, 'prerelease' => false, 'assets' => [['name' => 'bun-linux-x64.zip'], ['name' => 'bun-linux-aarch64.zip']]],
    ])], ['1.4.5' => null]],
    'deno from its GitHub releases' => ['deno', fn() => ['api.github.com/repos/denoland/deno/*' => Http::response([
        ['tag_name' => 'v2.9.9', 'draft' => false, 'prerelease' => false, 'assets' => [['name' => 'deno-x86_64-unknown-linux-gnu.zip'], ['name' => 'deno-aarch64-unknown-linux-gnu.zip']]],
        ['tag_name' => 'v2.9.8', 'draft' => false, 'prerelease' => false, 'assets' => [['name' => 'deno-x86_64-unknown-linux-gnu.zip']]],
    ])], ['2.9.9' => null]],
    'ruby from rv-ruby\'s prebuilt builds' => ['ruby', fn() => ['github.com/spinel-coop/*' => Http::response(implode("\n", [
        '9697  ruby-4.0.10.arm64_linux.tar.gz',
        '9398  ruby-4.0.10.arm64_linux_musl.tar.gz',
        '1a2b  ruby-4.0.10.x86_64_linux.tar.gz',
        '3c4d  ruby-4.0.9.x86_64_linux.tar.gz',
        '5e6f  ruby-3.5.0-preview1.x86_64_linux.tar.gz',
        '7a8b  ruby-3.5.0-preview1.arm64_linux.tar.gz',
    ]) . "\n")], ['4.0.10' => null]],
    'python from the pinned uv\'s download list' => ['python', fn() => ['raw.githubusercontent.com/astral-sh/uv/*' => Http::response([
        'cpython-3.14.10-linux-x86_64-gnu' => ['name' => 'cpython', 'arch' => ['family' => 'x86_64', 'variant' => null], 'os' => 'linux', 'libc' => 'gnu', 'major' => 3, 'minor' => 14, 'patch' => 10, 'prerelease' => '', 'variant' => null],
        'cpython-3.14.10-linux-aarch64-gnu' => ['name' => 'cpython', 'arch' => ['family' => 'aarch64', 'variant' => null], 'os' => 'linux', 'libc' => 'gnu', 'major' => 3, 'minor' => 14, 'patch' => 10, 'prerelease' => '', 'variant' => null],
        'cpython-3.14.9-linux-x86_64-gnu' => ['name' => 'cpython', 'arch' => ['family' => 'x86_64', 'variant' => null], 'os' => 'linux', 'libc' => 'gnu', 'major' => 3, 'minor' => 14, 'patch' => 9, 'prerelease' => '', 'variant' => null],
        'cpython-3.16.0a1-linux-x86_64-gnu' => ['name' => 'cpython', 'arch' => ['family' => 'x86_64', 'variant' => null], 'os' => 'linux', 'libc' => 'gnu', 'major' => 3, 'minor' => 16, 'patch' => 0, 'prerelease' => 'a1', 'variant' => null],
        'cpython-3.16.0a1-linux-aarch64-gnu' => ['name' => 'cpython', 'arch' => ['family' => 'aarch64', 'variant' => null], 'os' => 'linux', 'libc' => 'gnu', 'major' => 3, 'minor' => 16, 'patch' => 0, 'prerelease' => 'a1', 'variant' => null],
        'cpython-3.14.10+freethreaded-linux-x86_64-gnu' => ['name' => 'cpython', 'arch' => ['family' => 'x86_64', 'variant' => null], 'os' => 'linux', 'libc' => 'gnu', 'major' => 3, 'minor' => 14, 'patch' => 10, 'prerelease' => '', 'variant' => 'freethreaded'],
        'pypy-3.11.13-linux-x86_64-gnu' => ['name' => 'pypy', 'arch' => ['family' => 'x86_64', 'variant' => null], 'os' => 'linux', 'libc' => 'gnu', 'major' => 3, 'minor' => 11, 'patch' => 13, 'prerelease' => '', 'variant' => null],
    ])], ['3.14.10' => null]],
    'go from go.dev' => ['go', fn() => ['go.dev/*' => Http::response([
        ['version' => 'go1.28rc1', 'stable' => false, 'files' => [['os' => 'linux', 'arch' => 'amd64', 'kind' => 'archive'], ['os' => 'linux', 'arch' => 'arm64', 'kind' => 'archive']]],
        ['version' => 'go1.27.5', 'stable' => true, 'files' => [['os' => 'linux', 'arch' => 'amd64', 'kind' => 'archive'], ['os' => 'linux', 'arch' => 'arm64', 'kind' => 'archive'], ['os' => 'darwin', 'arch' => 'arm64', 'kind' => 'archive']]],
        ['version' => 'go1.27.4', 'stable' => true, 'files' => [['os' => 'linux', 'arch' => 'amd64', 'kind' => 'archive']]],
    ])], ['1.27.5' => null]],
    'java from Temurin, with each build number' => ['java', fn() => ['api.adoptium.net/*' => releaseFeedsJava(['jdk-25.0.5.1+2', 'jdk-25.0.5+8', 'jdk-25+36'], ['jdk-25.0.5+8', 'jdk-25+36'])], ['25.0.5' => '8', '25' => '36']],
    'rust from its release manifests' => ['rust', fn() => ['static.rust-lang.org/*' => Http::response(implode("\n", [
        'static.rust-lang.org/dist/2026-10-15/channel-rust-1.99.1.toml',
        'static.rust-lang.org/dist/2026-11-12/channel-rust-1.100.0.toml',
        'static.rust-lang.org/dist/2026-11-12/channel-rust-beta.toml',
        'static.rust-lang.org/dist/2026-11-27/channel-rust-1.100.1.toml',
        'static.rust-lang.org/dist/2026-11-27/channel-rust-stable.toml',
        'static.rust-lang.org/dist/2026-12-08/channel-rust-nightly.toml',
    ]) . "\n")], ['1.100.1' => null, '1.100.0' => null, '1.99.1' => null]],
]);

it('asks Temurin once per architecture for each Java line Coresmith lists', function () {
    Http::preventStrayRequests();
    Http::fake(['api.adoptium.net/*' => releaseFeedsJava(['jdk-21.0.13+9'], ['jdk-21.0.13+9'])]);

    app(ReleaseFeeds::class)->fetch('java');

    $asked = collect(Http::recorded())->map(fn(array $pair): string => urldecode((string) $pair[0]->url()));

    expect($asked)->toHaveCount(6)
        ->and($asked->filter(fn(string $url): bool => str_contains($url, 'version=[25,26)') && str_contains($url, 'architecture=x64')))->toHaveCount(1)
        ->and($asked->filter(fn(string $url): bool => str_contains($url, 'version=[17,18)') && str_contains($url, 'architecture=aarch64')))->toHaveCount(1);
});

it('reads Python from the uv version Coresmith installs', function () {
    Http::preventStrayRequests();
    Http::fake(['raw.githubusercontent.com/*' => Http::response([])]);

    try {
        app(ReleaseFeeds::class)->fetch('python');
    } catch (ReleaseFeedUnavailable) {
    }

    expect((string) Http::recorded()[0][0]->url())->toBe('https://raw.githubusercontent.com/astral-sh/uv/' . config('coresmith.uv.version') . '/crates/uv-python-managed/download-metadata.json');
});

it('says a feed is unavailable when it fails or lists nothing usable', function (array $fake) {
    Http::preventStrayRequests();
    Http::fake($fake);

    app(ReleaseFeeds::class)->fetch('nodejs');
})->with([
    'a server error' => [fn() => ['nodejs.org/*' => Http::response('', 503)]],
    'no stable versions' => [fn() => ['nodejs.org/*' => Http::response([['version' => 'v27.0.0-rc.1', 'files' => ['linux-x64', 'linux-arm64']]])]],
    'something else' => [fn() => ['nodejs.org/*' => Http::response('<html>maintenance</html>')]],
])->throws(ReleaseFeedUnavailable::class);
