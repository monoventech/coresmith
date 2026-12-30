<?php

declare(strict_types=1);

use App\Services\Process\WakeOnVisit;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/wake-' . Str::lower(Str::random(8));

    foreach (['bin', 'armed'] as $folder) {
        mkdir("{$this->root}/{$folder}", 0o700, true);
    }

    file_put_contents("{$this->root}/bin/systemctl", "#!/bin/bash\necho \"\$*\" >> {$this->root}/systemctl\n");
    chmod("{$this->root}/bin/systemctl", 0o755);
});

afterEach(fn() => Process::run(['rm', '-rf', $this->root]));

function wakeScriptVisit(?string $header, int $wait = 2, int $filler = 0): ProcessResult
{
    $root = test()->root;
    $request = "GET / HTTP/1.1\r\nHost: shop.example.com\r\nUser-Agent: Mozilla/5.0\r\n" . ($header === null ? '' : "{$header}\r\n") . str_repeat("X-Filler: 1\r\n", $filler) . "\r\n";

    return Process::input($request)->env(['PATH' => "{$root}/bin:" . getenv('PATH')])->timeout(30)->run(['bash', '-c', WakeOnVisit::SCRIPT, 'wake-app', "{$root}/armed", (string) $wait, $root]);
}

function wakeScriptArm(string $file): void
{
    file_put_contents(test()->root . '/armed/shop', $file);
}

function wakeScriptStarted(): string
{
    return is_file(test()->root . '/systemctl') ? (string) file_get_contents(test()->root . '/systemctl') : '';
}

function wakeScriptPort(mixed $server): int
{
    return (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
}

test('a visit to an app that is not armed is let through at once', function () {
    $result = wakeScriptVisit('X-Coresmith-Wake: shop');

    expect($result->output())->toStartWith("HTTP/1.1 200 OK\r\n")
        ->toContain("Content-Length: 0\r\nConnection: close\r\n\r\n")
        ->and($result->exitCode())->toBe(0)
        ->and(wakeScriptStarted())->toBe('');
});

test('a request with no wake header or a name that is not a slug is refused', function (?string $header) {
    wakeScriptArm("unit coresmith-app-shop-web\n");

    expect(wakeScriptVisit($header)->output())->toStartWith("HTTP/1.1 400 Bad Request\r\n")
        ->and(wakeScriptStarted())->toBe('')
        ->and(is_file(test()->root . '/armed/shop'))->toBeTrue();
})->with([
    'no header' => [null],
    'capitals' => ['X-Coresmith-Wake: Shop'],
    'a path' => ['X-Coresmith-Wake: ../shop'],
    'a space inside' => ['X-Coresmith-Wake: sh op'],
    'empty' => ['X-Coresmith-Wake:'],
]);

test('an armed app has its units started, its port waited for and its arm file removed', function (string $header) {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    wakeScriptArm("unit coresmith-app-shop-web\nunit coresmith-app-shop-queue\nport " . wakeScriptPort($server) . "\n");

    $result = wakeScriptVisit($header);
    fclose($server);

    expect($result->output())->toStartWith("HTTP/1.1 200 OK\r\n")
        ->and(wakeScriptStarted())->toBe("start --no-block -- coresmith-app-shop-web coresmith-app-shop-queue\n")
        ->and(is_file(test()->root . '/armed/shop'))->toBeFalse();
})->with([
    'as Caddy sends it' => ['X-Coresmith-Wake: shop'],
    'in lower case with space around the name' => ['x-coresmith-wake:   shop  '],
]);

test('an FPM app waits for its socket', function () {
    $path = test()->root . '/coresmith-app-shop-fpm.sock';
    $server = stream_socket_server('unix://' . $path);
    wakeScriptArm("unit coresmith-app-shop-fpm\nsocket {$path}\n");

    $result = wakeScriptVisit('X-Coresmith-Wake: shop');
    fclose($server);

    expect($result->output())->toStartWith("HTTP/1.1 200 OK\r\n")
        ->and(wakeScriptStarted())->toBe("start --no-block -- coresmith-app-shop-fpm\n")
        ->and(is_file(test()->root . '/armed/shop'))->toBeFalse();
});

test('an app that does not come up in time gets a 503 and stays armed', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = wakeScriptPort($server);
    fclose($server);
    wakeScriptArm("unit coresmith-app-shop-web\nport {$port}\n");

    $result = wakeScriptVisit('X-Coresmith-Wake: shop', wait: 1);

    expect($result->output())->toStartWith("HTTP/1.1 503 Service Unavailable\r\n")
        ->and($result->exitCode())->toBe(0)
        ->and(is_file(test()->root . '/armed/shop'))->toBeTrue();
});

test("only the app's own units are started", function () {
    wakeScriptArm("unit coresmith-app-other-web\nunit sshd\nunit coresmith-app-shop-web; reboot\nunit coresmith-app-shop-web\n");

    expect(wakeScriptVisit('X-Coresmith-Wake: shop')->output())->toStartWith("HTTP/1.1 200 OK\r\n")
        ->and(wakeScriptStarted())->toBe("start --no-block -- coresmith-app-shop-web\n");
});

test("a unit with more after the app's process name is ignored, since a process name is one word", function () {
    wakeScriptArm("unit coresmith-app-shop-api-web\nunit coresmith-app-shop-web\n");

    wakeScriptVisit('X-Coresmith-Wake: shop');

    expect(wakeScriptStarted())->toBe("start --no-block -- coresmith-app-shop-web\n");
});

test("a socket that isn't this app's own in the PHP socket folder is ignored", function (string $socket) {
    wakeScriptArm("unit coresmith-app-shop-fpm\nsocket {$socket}\n");

    expect(wakeScriptVisit('X-Coresmith-Wake: shop', wait: 1)->output())->toStartWith("HTTP/1.1 200 OK\r\n");
})->with([
    'elsewhere' => ['/tmp/coresmith-app-shop-fpm.sock'],
    'a way out of the folder' => ['/etc/../tmp/anything.sock'],
    "another app's" => ['/var/run/php/coresmith-app-other-fpm.sock'],
]);

test('a flood of header lines is cut off', function () {
    wakeScriptArm("unit coresmith-app-shop-web\n");

    expect(wakeScriptVisit('X-Coresmith-Wake: shop', filler: 501)->output())->toStartWith("HTTP/1.1 431 Request Header Fields Too Large\r\n")
        ->and(wakeScriptStarted())->toBe('')
        ->and(is_file(test()->root . '/armed/shop'))->toBeTrue();
});
