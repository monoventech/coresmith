<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

beforeEach(fn() => Http::fake());

test('with server rendering on, a full page load carries the route list and the address the render server builds links from', function () {
    config(['inertia.ssr.enabled' => true]);

    $this->get('/login?next=fleet')
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->component('auth/Login')
            ->has('ziggy.routes.home')
            ->has('ziggy.routes.login')
            ->where('ziggy.url', url('/'))
            ->where('ziggy.location', url('/login?next=fleet')));
});

test('with server rendering on, an inertia visit leaves the route list out, since only full page loads are rendered on the server', function () {
    config(['inertia.ssr.enabled' => true]);

    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->get('/login')
        ->assertOk()
        ->assertJsonPath('component', 'auth/Login')
        ->assertJsonMissingPath('props.ziggy');
});

test('with server rendering on, an error page carries the route list too, so its layout can build its links on the server', function () {
    config(['inertia.ssr.enabled' => true]);

    $this->get('/no-such-page')
        ->assertNotFound()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->component('Error')
            ->has('ziggy.routes.home')
            ->where('ziggy.location', url('/no-such-page')));
});

test('with server rendering off, a full page load leaves the route list out', function () {
    config(['inertia.ssr.enabled' => false]);

    $this->get('/login')
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page->component('auth/Login')->missing('ziggy'));
});
