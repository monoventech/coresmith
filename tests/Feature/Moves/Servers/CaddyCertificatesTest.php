<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Models\Server;
use App\Services\Moves\Servers\CaddyCertificates;
use App\Services\SSH\SSHConnectionManager;
use Tests\Support\FakeSSHTransport;

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function caddyCertificatesCopy(FakeSSHTransport $transport, array $hosts): array
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $connections = app(SSHConnectionManager::class);

    return app(CaddyCertificates::class)->copy($connections->for(Server::factory()->create()), $connections->for(Server::factory()->create()), $hosts);
}

function caddyCertificatesForget(FakeSSHTransport $transport, array $hosts): array
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return app(CaddyCertificates::class)->forget(app(SSHConnectionManager::class)->for(Server::factory()->create()), $hosts);
}

function caddyCertificatesServing(array $hosts): FakeSSHTransport
{
    return (new FakeSSHTransport)->respondTo("/config/'", (string) json_encode(['apps' => ['http' => ['servers' => ['coresmith' => ['routes' => [['match' => [['host' => $hosts]]]]]]]]]));
}

test("the certificates travel on standard input and end up Caddy's, never on a command line", function () {
    $transport = (new FakeSSHTransport)->respondTo('base64 -w0', "certificates/acme-v02.api.letsencrypt.org-directory/atlas.example.com certificates/acme.zerossl.com-v2-dv90/www.atlas.example.com\nSECRET-PAYLOAD\n");

    expect(caddyCertificatesCopy($transport, ['Atlas.Example.com', 'www.atlas.example.com']))->toBe(['atlas.example.com', 'www.atlas.example.com']);

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("for host in 'atlas.example.com' 'www.atlas.example.com'")
        ->and($commands)->toContain('chown -R caddy:caddy /var/lib/caddy/.local/share/caddy/certificates')
        ->and($commands)->not->toContain('SECRET-PAYLOAD')
        ->and($transport->inputFor('base64 -d'))->toBe('SECRET-PAYLOAD');
});

test('a server with no certificates for the app copies nothing', function () {
    $transport = new FakeSSHTransport;

    expect(caddyCertificatesCopy($transport, ['atlas.example.com']))->toBe([])
        ->and($transport->inputFor('base64 -d'))->toBeNull();
});

test("a wildcard domain's certificate travels from the folder Caddy keeps it in", function () {
    $transport = new FakeSSHTransport;

    caddyCertificatesCopy($transport, ['*.atlas.example.com']);

    expect(implode("\n", $transport->commands()))->toContain("for host in 'wildcard_.atlas.example.com'");
});

test('forgetting removes the stored certificates of names Caddy no longer serves and keeps the ones it does', function () {
    $transport = caddyCertificatesServing(['shop.example.com']);

    expect(caddyCertificatesForget($transport, ['Atlas.Example.com', 'www.atlas.example.com', 'shop.example.com']))->toBe(['atlas.example.com', 'www.atlas.example.com']);

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("cd /var/lib/caddy/.local/share/caddy 2>/dev/null || exit 0; rm -rf certificates/*/'atlas.example.com' certificates/*/'www.atlas.example.com'")
        ->and($commands)->not->toContain("certificates/*/'shop.example.com'");
});

test('a name Caddy still serves under a wildcard keeps its certificate', function () {
    $transport = caddyCertificatesServing(['*.example.com']);

    expect(caddyCertificatesForget($transport, ['shop.example.com']))->toBe([])
        ->and(implode("\n", $transport->commands()))->not->toContain('rm -rf');
});

test("a wildcard name's certificate is removed from Caddy's wildcard folder", function () {
    $transport = caddyCertificatesServing(['atlas.example.com']);

    expect(caddyCertificatesForget($transport, ['*.atlas.example.com']))->toBe(['*.atlas.example.com'])
        ->and(implode("\n", $transport->commands()))->toContain("rm -rf certificates/*/'wildcard_.atlas.example.com'");
});

test("when Caddy's config can't be read, every certificate stays", function () {
    $transport = new FakeSSHTransport;

    expect(caddyCertificatesForget($transport, ['atlas.example.com']))->toBe([])
        ->and(implode("\n", $transport->commands()))->not->toContain('rm -rf');
});

test('a name that is not a domain never reaches a command', function () {
    $transport = caddyCertificatesServing([]);

    expect(caddyCertificatesForget($transport, ['../etc', 'atlas.example.com']))->toBe(['atlas.example.com'])
        ->and(implode("\n", $transport->commands()))->not->toContain('../etc');
});

test("forgetting a bare domain takes its www twin's certificate too, and the twin of a www name is its bare domain", function () {
    $transport = caddyCertificatesServing([]);

    expect(caddyCertificatesForget($transport, ['example.com', 'www.example.org', 'shop.example.com']))->toBe(['example.com', 'www.example.org', 'shop.example.com', 'www.example.com', 'example.org'])
        ->and(implode("\n", $transport->commands()))->toContain("rm -rf certificates/*/'example.com' certificates/*/'www.example.org' certificates/*/'shop.example.com' certificates/*/'www.example.com' certificates/*/'example.org'");
});

test('a www twin Caddy still serves keeps its certificate', function () {
    $transport = caddyCertificatesServing(['www.example.com']);

    expect(caddyCertificatesForget($transport, ['example.com']))->toBe(['example.com'])
        ->and(implode("\n", $transport->commands()))->not->toContain("certificates/*/'www.example.com'");
});

test("a move copies the www twin's certificate along with the domain's", function () {
    $transport = new FakeSSHTransport;

    caddyCertificatesCopy($transport, ['example.com', 'shop.example.com']);

    expect(implode("\n", $transport->commands()))->toContain("for host in 'example.com' 'shop.example.com' 'www.example.com'");
});

test('nothing to forget asks the server nothing', function () {
    $transport = caddyCertificatesServing([]);

    expect(caddyCertificatesForget($transport, []))->toBe([])
        ->and($transport->commands())->toBe([]);
});
