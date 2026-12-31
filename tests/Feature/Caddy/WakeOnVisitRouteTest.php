<?php

declare(strict_types=1);

use App\Enums\PowerState;
use App\Models\Application;
use App\Services\Caddy\CaddyRouteBuilder;
use App\Services\Monitors\AppAnswers;
use App\Services\Tunnel\EdgeRedirects;

function wakeRouteApp(array $attributes = []): Application
{
    return Application::factory()->create(array_merge([
        'slug' => 'shop',
        'name' => 'Shop',
        'domain' => 'shop.example.com',
        'base_port' => 8000,
        'power_state' => PowerState::Sleeping,
    ], $attributes));
}

function wakeRouteInner(array $handle): array
{
    return $handle[0]['routes'][0]['handle'][0];
}

function wakeRouteCall(array $inner): array
{
    return $inner['routes'][1]['handle'][0];
}

function wakeRouteIsStartingPage(array $route): bool
{
    $handlers = collect($route['handle']);
    $page = $handlers->firstWhere('handler', 'static_response');
    $headers = $handlers->first(fn(array $handler): bool => $handler['handler'] === 'headers' && isset($handler['response']['set']['Retry-After']));

    return $page !== null
        && $page['status_code'] === 503
        && str_contains($page['body'], 'Shop is starting')
        && str_contains($page['body'], '<meta http-equiv="refresh" content="5">')
        && $headers['response']['set']['Retry-After'] === ['5']
        && $headers['response']['set']['Cache-Control'] === ['no-store'];
}

test("a sleeping app's visit wakes it through the helper, then reaches the app", function () {
    $inner = wakeRouteInner((new CaddyRouteBuilder)->build(wakeRouteApp())['handle']);
    $call = wakeRouteCall($inner);

    expect($inner['handler'])->toBe('subroute')
        ->and($inner['routes'][1]['match'])->toBe([['file' => ['root' => '/var/lib/coresmith-wake', 'try_files' => ['/shop']]]])
        ->and($call['handler'])->toBe('reverse_proxy')
        ->and($call['upstreams'])->toBe([['dial' => 'unix//run/coresmith-wake.sock']])
        ->and($call['rewrite'])->toBe(['method' => 'GET', 'uri' => '/'])
        ->and($call['headers']['request']['set'])->toBe(['X-Coresmith-Wake' => ['shop']])
        ->and($call['transport'])->toBe(['protocol' => 'http', 'response_header_timeout' => '30s'])
        ->and($call['handle_response'][0]['match'])->toBe(['status_code' => [2]])
        ->and($call['handle_response'][0]['routes'])->toBe([['handle' => [['handler' => 'headers', 'request' => ['delete' => ['X-Coresmith-Wake']]]]]])
        ->and(wakeRouteIsStartingPage($call['handle_response'][1]['routes'][0]))->toBeTrue()
        ->and($call['handle_response'][1])->not->toHaveKey('match')
        ->and($inner['routes'][2]['handle'][0]['status_code'])->toBe(404)
        ->and(json_encode(array_slice($inner['routes'], 3), JSON_THROW_ON_ERROR))->toContain('"protocol":"fastcgi"');
});

test('the wake call never upgrades or carries the visitor\'s credentials', function () {
    $call = wakeRouteCall(wakeRouteInner((new CaddyRouteBuilder)->build(wakeRouteApp())['handle']));

    expect($call['headers']['request']['delete'])->toBe(['Cookie', 'Authorization', 'Upgrade']);
});

test("Coresmith's own checks never wake a sleeping app", function () {
    $first = wakeRouteInner((new CaddyRouteBuilder)->build(wakeRouteApp())['handle'])['routes'][0];

    expect($first['match'])->toBe([[
        'file' => ['root' => '/var/lib/coresmith-wake', 'try_files' => ['/shop']],
        'header' => ['User-Agent' => [AppAnswers::USER_AGENT, EdgeRedirects::AGENT]],
    ]])
        ->and($first['terminal'])->toBeTrue()
        ->and(wakeRouteIsStartingPage($first))->toBeTrue();
});

test('anything that fails while a sleeping app wakes gets the starting page', function () {
    $inner = wakeRouteInner((new CaddyRouteBuilder)->build(wakeRouteApp())['handle']);

    expect($inner['errors']['routes'])->toHaveCount(1)
        ->and(wakeRouteIsStartingPage($inner['errors']['routes'][0]))->toBeTrue();
});

test('a sleeping app on a tailnet address wakes the same way', function () {
    $server = (new CaddyRouteBuilder)->addressServer(wakeRouteApp(['tailnet' => true]), '100.101.102.103:20009', 'tailnet');

    expect(wakeRouteCall(wakeRouteInner($server['routes'][0]['handle']))['upstreams'])->toBe([['dial' => 'unix//run/coresmith-wake.sock']]);
});

test("an awake, stopped or resting-for-maintenance app's route has no wake call", function (array $attributes) {
    $encoded = json_encode((new CaddyRouteBuilder)->build(wakeRouteApp($attributes)), JSON_THROW_ON_ERROR);

    expect($encoded)->not->toContain('coresmith-wake');
})->with([
    'awake' => [['power_state' => PowerState::Active]],
    'stopped' => [['power_state' => PowerState::Stopped]],
    'sleeping in maintenance mode' => [['toggles' => ['maintenance_mode' => true]]],
]);
