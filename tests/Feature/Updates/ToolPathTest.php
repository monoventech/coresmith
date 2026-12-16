<?php

declare(strict_types=1);

use App\Services\Updates\ToolPath;

afterEach(fn() => putenv("PATH={$_SERVER['PATH']}"));

test('an update looks for its tools in /usr/local/bin even where sudo leaves that folder out', function (string $path, string $searched) {
    putenv("PATH={$path}");

    expect(ToolPath::environment())->toBe(['PATH' => $searched]);
})->with([
    "Red Hat's sudo" => ['/sbin:/bin:/usr/sbin:/usr/bin', '/sbin:/bin:/usr/sbin:/usr/bin:/usr/local/bin'],
    "Ubuntu's sudo" => ['/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin', '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin'],
    'nothing at all' => ['', '/usr/bin:/bin:/usr/local/bin'],
]);
