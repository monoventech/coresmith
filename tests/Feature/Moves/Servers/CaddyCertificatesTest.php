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
