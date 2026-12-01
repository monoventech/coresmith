<?php

declare(strict_types=1);

use App\Services\Updates\CompiledCodeCache;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->markers = sys_get_temp_dir() . '/coresmith-opcache-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->markers);
});

afterEach(function () {
    File::deleteDirectory($this->markers);
});

test("PHP's compiled code is cleared once for each new release, by whichever request comes first", function () {
    $cleared = 0;
    $clear = function () use (&$cleared): bool {
        $cleared++;

        return true;
    };

    expect(CompiledCodeCache::clearForNewRelease('/opt/coresmith/releases/0.8.47-aaaa', $this->markers, $clear))->toBeTrue()
        ->and(CompiledCodeCache::clearForNewRelease('/opt/coresmith/releases/0.8.47-aaaa', $this->markers, $clear))->toBeFalse()
        ->and(CompiledCodeCache::clearForNewRelease('/opt/coresmith/releases/0.8.48-bbbb', $this->markers, $clear))->toBeTrue()
        ->and($cleared)->toBe(2)
        ->and(glob($this->markers . '/' . CompiledCodeCache::PREFIX . '*'))->toHaveCount(1);
});

test('nothing is cleared when there is nowhere to remember the release', function () {
    $cleared = false;

    expect(CompiledCodeCache::clearForNewRelease('/opt/coresmith/releases/0.8.47-aaaa', $this->markers . '/missing', function () use (&$cleared): bool {
        $cleared = true;

        return true;
    }))->toBeFalse()
        ->and($cleared)->toBeFalse();
});
