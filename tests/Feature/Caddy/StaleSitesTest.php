<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Models\Application;
use App\Models\Server;
use App\Services\Caddy\StaleSites;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Str;
use Tests\Support\FakeSSHTransport;

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function staleSitesServing(array $routes): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo("/config/'", (string) json_encode(['apps' => ['http' => ['servers' => ['coresmith' => ['routes' => $routes]]]]]));
}

function staleSitesRoute(string $id, array $hosts): array
{
    return ['@id' => $id, 'match' => [['host' => $hosts]]];
}

function staleSitesClear(FakeSSHTransport $transport, Server $server): array
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return app(StaleSites::class)->clear(app(SSHConnectionManager::class)->for($server));
}

function staleSitesDeletes(FakeSSHTransport $transport): string
{
    return implode("\n", array_filter($transport->commands(), fn(string $command): bool => str_contains($command, '-X DELETE')));
}

function staleSitesApp(Server $server, bool $removed): Application
{
    $application = Application::factory()->for($server)->create(['team_id' => $server->team_id]);

    if ($removed) {
        $application->forceFill(['deleted_at' => now()->subDays(2)])->saveQuietly();
    }

    return $application;
}

test('a route Caddy still keeps for a removed app goes, and its names come back for their certificates', function () {
    $server = Server::factory()->create();
    $removed = staleSitesApp($server, true);
    $live = staleSitesApp($server, false);
    $elsewhere = staleSitesApp(Server::factory()->create(), false);
    $transport = staleSitesServing([
        staleSitesRoute("app-{$removed->id}", ['Gone.example.com', 'www.gone.example.com']),
        staleSitesRoute("app-{$live->id}", ['live.example.com']),
        staleSitesRoute("app-{$elsewhere->id}", ['moving.example.com']),
        staleSitesRoute('door-' . $server->id, ['carried.example.com']),
        ['@id' => 'coresmith-unknown'],
    ]);

    expect(staleSitesClear($transport, $server))->toBe(['gone.example.com', 'www.gone.example.com'])
        ->and(staleSitesDeletes($transport))->toContain("/id/app-{$removed->id}'")
        ->not->toContain("/id/app-{$live->id}")
        ->not->toContain("/id/app-{$elsewhere->id}")
        ->not->toContain('/id/door-');
});

test('a route for an app Coresmith no longer knows goes too', function () {
    $server = Server::factory()->create();
    $id = strtolower((string) Str::ulid());
    $transport = staleSitesServing([staleSitesRoute("app-{$id}", ['orphan.example.com'])]);

    expect(staleSitesClear($transport, $server))->toBe(['orphan.example.com'])
        ->and(staleSitesDeletes($transport))->toContain("/id/app-{$id}'");
});

test("when Caddy's config can't be read, or names no app routes, nothing is removed", function (?array $routes) {
    $server = Server::factory()->create();
    $transport = $routes === null ? new FakeSSHTransport : staleSitesServing($routes);

    expect(staleSitesClear($transport, $server))->toBe([])
        ->and(staleSitesDeletes($transport))->toBe('');
})->with([
    'unreadable' => [null],
    'no app routes' => [[['@id' => 'coresmith-unknown'], ['@id' => ['app-not-a-string']], staleSitesRoute('app-01notaulid', ['odd.example.com'])]],
]);
