<?php

declare(strict_types=1);

use App\Jobs\RefreshRuntimeReleases;
use App\Models\InstanceSetting;
use App\Models\RuntimeRelease;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * @param  array<string, mixed>  $overrides
 */
function refreshReleasesFake(array $overrides = []): void
{
    $both = fn(string $name): array => ['tag_name' => $name, 'draft' => false, 'prerelease' => false, 'assets' => []];

    Http::preventStrayRequests();
    Http::fake([
        'www.php.net/*' => Http::response(['8.6.0' => [], '8.5.13' => [], '8.0.30' => []]),
        'nodejs.org/*' => Http::response([['version' => 'v24.24.0', 'files' => ['linux-x64', 'linux-arm64']], ['version' => 'v18.20.8', 'files' => ['linux-x64', 'linux-arm64']]]),
        'api.github.com/repos/oven-sh/bun/*' => Http::response([[...$both('bun-v1.4.6'), 'assets' => [['name' => 'bun-linux-x64.zip'], ['name' => 'bun-linux-aarch64.zip']]]]),
        'api.github.com/repos/denoland/deno/*' => Http::response([[...$both('v2.9.9'), 'assets' => [['name' => 'deno-x86_64-unknown-linux-gnu.zip'], ['name' => 'deno-aarch64-unknown-linux-gnu.zip']]]]),
        'github.com/spinel-coop/*' => Http::response("1a  ruby-4.0.10.x86_64_linux.tar.gz\n2b  ruby-4.0.10.arm64_linux.tar.gz\n"),
        'raw.githubusercontent.com/*' => Http::response([
            'a' => ['name' => 'cpython', 'arch' => ['family' => 'x86_64', 'variant' => null], 'os' => 'linux', 'libc' => 'gnu', 'major' => 3, 'minor' => 14, 'patch' => 11, 'prerelease' => '', 'variant' => null],
            'b' => ['name' => 'cpython', 'arch' => ['family' => 'aarch64', 'variant' => null], 'os' => 'linux', 'libc' => 'gnu', 'major' => 3, 'minor' => 14, 'patch' => 11, 'prerelease' => '', 'variant' => null],
        ]),
        'go.dev/*' => Http::response([['version' => 'go1.27.5', 'stable' => true, 'files' => [['os' => 'linux', 'arch' => 'amd64', 'kind' => 'archive'], ['os' => 'linux', 'arch' => 'arm64', 'kind' => 'archive']]]]),
        'api.adoptium.net/*' => fn(Request $request) => Http::response(['releases' => str_contains(urldecode($request->url()), 'version=[25,26)') ? ['jdk-25.0.5.1+2'] : []]),
        'static.rust-lang.org/*' => Http::response("static.rust-lang.org/dist/2026-11-27/channel-rust-1.100.1.toml\n"),
        ...$overrides,
    ]);
}

/**
 * @return array<string, string|null>
 */
function refreshReleasesStored(string $runtime): array
{
    return RuntimeRelease::query()->where('runtime', $runtime)->orderBy('version')->pluck('line', 'version')->all();
}

it('stores the releases of every line Coresmith lists or has yet to list, and remembers when it looked', function () {
    refreshReleasesFake();
    $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'UTC'));

    dispatch_sync(new RefreshRuntimeReleases);

    expect(refreshReleasesStored('php'))->toBe(['8.5.13' => '8.5', '8.6.0' => '8.6'])
        ->and(refreshReleasesStored('nodejs'))->toBe(['24.24.0' => '24'])
        ->and(refreshReleasesStored('ruby'))->toBe(['4.0.10' => '4.0'])
        ->and(refreshReleasesStored('python'))->toBe(['3.14.11' => '3.14'])
        ->and(RuntimeRelease::query()->where('runtime', 'java')->sole()->only(['version', 'line', 'build']))->toBe(['version' => '25.0.5.1', 'line' => '25', 'build' => '2'])
        ->and(RuntimeRelease::query()->count())->toBe(10)
        ->and(InstanceSetting::get(RefreshRuntimeReleases::CHECKED))->toBe('2026-12-09T10:00:00+00:00')
        ->and(RefreshRuntimeReleases::due())->toBeFalse();
});

it('keeps what it had for a runtime whose list fails, and stores the rest', function () {
    RuntimeRelease::query()->create(['runtime' => 'ruby', 'version' => '4.0.9', 'line' => '4.0']);
    refreshReleasesFake(['github.com/spinel-coop/*' => Http::response('', 503)]);
    Log::spy();

    dispatch_sync(new RefreshRuntimeReleases);

    expect(refreshReleasesStored('ruby'))->toBe(['4.0.9' => '4.0'])
        ->and(refreshReleasesStored('go'))->toBe(['1.27.5' => '1.27']);

    Log::shouldHaveReceived('warning')->withArgs(fn(string $message, array $context): bool => $context === ['runtime' => 'ruby', 'reason' => 'github.com answered 503.'])->once();
});

it('reads Python again only once Coresmith installs another uv', function () {
    InstanceSetting::put(RefreshRuntimeReleases::PYTHON_UV, (string) config('coresmith.uv.version'));
    refreshReleasesFake();

    dispatch_sync(new RefreshRuntimeReleases);

    Http::assertNotSent(fn(Request $request): bool => str_contains($request->url(), 'raw.githubusercontent.com'));

    expect(refreshReleasesStored('python'))->toBe([]);
});

it('keeps trying every hour while every list fails', function () {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response('', 500)]);

    dispatch_sync(new RefreshRuntimeReleases);

    expect(InstanceSetting::get(RefreshRuntimeReleases::CHECKED))->toBeNull()
        ->and(RefreshRuntimeReleases::due())->toBeTrue();
});

it('looks once a day', function (?string $checked, bool $due) {
    $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'UTC'));
    InstanceSetting::put(RefreshRuntimeReleases::CHECKED, $checked);

    expect(RefreshRuntimeReleases::due())->toBe($due);
})->with([
    'never' => [null, true],
    'two hours ago' => ['2026-12-09T08:00:00+00:00', false],
    'yesterday morning' => ['2026-12-08T09:00:00+00:00', true],
]);

it('is scheduled hourly, on the default queue, and runs when a day has passed', function () {
    $event = collect(app(Schedule::class)->events())->firstWhere('description', 'coresmith:refresh-runtime-releases');
    $job = new RefreshRuntimeReleases;

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('50 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($job->queue)->toBe('default')
        ->and($job->tries)->toBe(1);
});
