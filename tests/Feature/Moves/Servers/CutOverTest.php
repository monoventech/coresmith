<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Events\DeploymentFailed;
use App\Events\DeploymentSucceeded;
use App\Jobs\ClearMovedApplication;
use App\Jobs\PointDefaultAddress;
use App\Jobs\QuietMovedApplication;
use App\Jobs\RefreshEncoreCallers;
use App\Jobs\SweepApplicationMoves;
use App\Jobs\SyncServerTunnel;
use App\Listeners\AdvanceApplicationMove;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\ServerTunnel;
use App\Models\Team;
use App\Models\User;
use App\Services\Address\CloudflareConnection;
use App\Services\Moves\Servers\AppMoves;
use App\Services\Moves\Servers\MoveSnapshot;
use App\Services\Network\AddressResolver;
use App\Services\Tunnel\TunnelHosts;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;

const CUT_OVER_API = 'https://api.cloudflare.test/client/v4';

beforeEach(function () {
    config(['coresmith.address.cloudflare_api' => CUT_OVER_API]);
    Bus::fake();
});

function cutOverMove(array $application = [], array $team = []): ApplicationMove
{
    $owner = Team::factory()->create($team);
    $from = Server::factory()->active()->for($owner)->create(['name' => 'forge-01', 'public_addresses' => ['ipv4' => '203.0.113.10', 'ipv4_open' => true, 'ipv6' => [], 'private' => []]]);
    $to = Server::factory()->active()->for($owner)->create(['name' => 'forge-02', 'public_addresses' => ['ipv4' => '203.0.113.20', 'ipv4_open' => true, 'ipv6' => [], 'private' => []]]);
    $app = Application::factory()->for($owner)->for($from)->create(['name' => 'atlas', 'slug' => 'atlas', 'base_port' => 8100, 'current_release' => '20261130-090000', 'domain' => 'atlas.example.com', ...$application]);
    $snapshot = MoveSnapshot::take($app);
    $app->forceFill(['server_id' => $to->id, 'base_port' => 8000, 'current_release' => '20261130-120000'])->save();
    $deployment = Deployment::factory()->for($app)->create(['status' => DeploymentStatus::Running, 'server_id' => $to->id]);

    return ApplicationMove::factory()->for($app)->create(['team_id' => $owner->id, 'from_server_id' => $from->id, 'to_server_id' => $to->id, 'deployment_id' => $deployment->id, 'snapshot' => $snapshot]);
}

function cutOverAnswer(array $result): array
{
    return ['success' => true, 'errors' => [], 'messages' => [], 'result' => $result];
}

test('while a move deploys the old server carries its addresses, and after the cut-over the new one does', function () {
    $move = cutOverMove(['domain' => 'atlas.coresmith.io']);
    $hosts = fn(Server $server): array => array_keys(app(TunnelHosts::class)->for($server));

    expect($move->application->carrier()?->is($move->fromServer))->toBeTrue()
        ->and($hosts($move->fromServer))->toContain('atlas.coresmith.io')
        ->and($hosts($move->toServer))->not->toContain('atlas.coresmith.io');

    app(AppMoves::class)->cutOver($move);

    expect($move->application->fresh()->carrier()?->is($move->toServer))->toBeTrue()
        ->and($hosts($move->fromServer))->not->toContain('atlas.coresmith.io')
        ->and($hosts($move->toServer))->toContain('atlas.coresmith.io');
});

test('a succeeded move deploy cuts over, and a failed one puts the app back on the old server', function () {
    $succeeded = cutOverMove();
    $failed = cutOverMove(['name' => 'ledger', 'slug' => 'ledger', 'domain' => 'ledger.example.com']);
    $failed->deployment->forceFill(['status' => DeploymentStatus::Failed, 'failure_reason' => 'npm run build exited with 1.'])->save();

    (new AdvanceApplicationMove)->handle(new DeploymentSucceeded($succeeded->deployment));
    (new AdvanceApplicationMove)->handle(new DeploymentFailed($failed->deployment->fresh()));

    Bus::assertDispatched(QuietMovedApplication::class, fn(QuietMovedApplication $job): bool => $job->move->is($succeeded));

    expect($succeeded->fresh()->state)->toBe(ApplicationMove::CUT_OVER)
        ->and($succeeded->fresh()->cut_over_at)->not->toBeNull()
        ->and(Activity::query()->where('description', 'application_moved')->exists())->toBeTrue();

    $back = $failed->application->fresh();

    expect($failed->fresh()->state)->toBe(ApplicationMove::FAILED)
        ->and($failed->fresh()->failure)->toBe('npm run build exited with 1.')
        ->and($back->server_id)->toBe($failed->from_server_id)
        ->and($back->base_port)->toBe(8100)
        ->and($back->current_release)->toBe('20261130-090000')
        ->and($failed->fresh()->notes[MoveSnapshot::TO])->toMatchArray(['server_id' => $failed->to_server_id, 'base_port' => 8000])
        ->and(Activity::query()->where('description', 'application_move_failed')->exists())->toBeTrue();

    Bus::assertDispatched(ClearMovedApplication::class, fn(ClearMovedApplication $job): bool => $job->move->is($failed) && $job->side === MoveSnapshot::TO);
});

test('the sweep catches a move deploy that ended without an event', function () {
    $cancelled = cutOverMove();
    $cancelled->deployment->forceFill(['status' => DeploymentStatus::Cancelled])->save();
    $succeeded = cutOverMove(['name' => 'ledger', 'slug' => 'ledger', 'domain' => 'ledger.example.com']);
    $succeeded->deployment->forceFill(['status' => DeploymentStatus::Succeeded])->save();

    app()->call([new SweepApplicationMoves, 'handle']);

    expect($cancelled->fresh()->state)->toBe(ApplicationMove::CANCELLED)
        ->and($succeeded->fresh()->state)->toBe(ApplicationMove::CUT_OVER);
});

test('cancelling stops the deploy before it starts and puts the app back, and after the cut-over it is refused', function () {
    $move = cutOverMove();
    $move->deployment->forceFill(['status' => DeploymentStatus::Pending])->save();
    $owner = User::factory()->create();
    $move->application->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $this->actingAs($owner->fresh())->delete(route('servers.applications.move.destroy', [$move->toServer, $move->application]))
        ->assertRedirect(route('servers.applications.show', [$move->fromServer, $move->application]))
        ->assertSessionHas('success', 'Cancelled. atlas stays on forge-01.');

    expect($move->fresh()->state)->toBe(ApplicationMove::CANCELLED)
        ->and($move->application->fresh()->server_id)->toBe($move->from_server_id);

    $later = cutOverMove(['name' => 'ledger', 'slug' => 'ledger', 'domain' => 'ledger.example.com']);
    $later->forceFill(['state' => ApplicationMove::CUT_OVER, 'cut_over_at' => now()])->save();

    expect(app(AppMoves::class)->cancel($later->fresh(), $owner))->toBe('Visitors already go to forge-02. Move ledger back instead.');
});

test("the default address's records follow the app to the new server", function () {
    CloudflareConnection::connect('cloudflare-token');
    Http::fake([CUT_OVER_API . '/zones?*' => Http::response(cutOverAnswer([['id' => 'z1', 'name' => 'example.com', 'account' => ['id' => 'a1']]]))]);
    $move = cutOverMove(['domain' => 'atlas.apps.example.com', 'default_domain' => 'atlas.apps.example.com'], ['app_domain' => 'apps.example.com']);

    app(AppMoves::class)->cutOver($move);

    expect($move->fresh()->notes['dns'])->toEqual([['host' => 'atlas.apps.example.com', 'how' => 'records']]);

    Bus::assertDispatched(PointDefaultAddress::class);
});

test("a default address the wildcard doesn't bring to the new server is dropped and said so", function () {
    app()->instance(AddressResolver::class, new class implements AddressResolver
    {
        public function addresses(string $host): array
        {
            return ['203.0.113.10'];
        }
    });
    $move = cutOverMove(['domain' => 'atlas.example.com', 'additional_domains' => ['atlas.apps.example.invalid'], 'default_domain' => 'atlas.apps.example.invalid'], ['app_domain' => 'apps.example.invalid']);

    app(AppMoves::class)->cutOver($move);

    expect($move->application->fresh()->allDomains())->toBe(['atlas.example.com'])
        ->and($move->fresh()->notes['dns'])->toContainEqual(['host' => 'atlas.apps.example.invalid', 'how' => 'dropped'])
        ->and(Activity::query()->where('description', 'default_domain_dropped')->value('properties')->all())->toEqual(['domain' => 'atlas.apps.example.invalid', 'server' => 'forge-02']);
});

test("a host the old server's tunnel carried gets records for the new server in Cloudflare", function () {
    CloudflareConnection::connect('cloudflare-token');
    Http::fake([
        CUT_OVER_API . '/zones?*' => Http::response(cutOverAnswer([['id' => 'z1', 'name' => 'example.com', 'account' => ['id' => 'a1']]])),
        CUT_OVER_API . '/zones/z1/dns_records?*' => Http::response(cutOverAnswer([['id' => 'r1', 'type' => 'CNAME', 'name' => 'atlas.example.com', 'content' => 'tunnel-1.cfargotunnel.com']])),
        CUT_OVER_API . '/zones/z1/dns_records*' => Http::response(cutOverAnswer(['id' => 'new'])),
    ]);
    $move = cutOverMove();
    ServerTunnel::create(['server_id' => $move->from_server_id, 'state' => ServerTunnel::OPEN, 'tunnel_id' => 'tunnel-1', 'hosts' => ['atlas.example.com']]);

    app(AppMoves::class)->cutOver($move);

    expect($move->fresh()->notes['dns'])->toEqual([['host' => 'atlas.example.com', 'how' => 'tunnel']]);

    Http::assertSent(fn(Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/zones/z1/dns_records/r1'));
    Http::assertSent(fn(Request $request): bool => $request->method() === 'POST' && $request['type'] === 'A' && $request['content'] === '203.0.113.20');
    Bus::assertDispatched(SyncServerTunnel::class);
});

test('a move still copying its data never cuts over, whatever reports a finished deploy', function () {
    $move = cutOverMove();
    $move->forceFill(['state' => ApplicationMove::COPYING])->save();

    app(AppMoves::class)->cutOver($move);

    expect($move->fresh()->state)->toBe(ApplicationMove::COPYING);
});

test("an Encore service's cut-over sends the services that call it its new address", function () {
    $move = cutOverMove(['framework' => 'encore']);
    Bus::fake();

    app(AppMoves::class)->cutOver($move);

    Bus::assertDispatched(RefreshEncoreCallers::class, fn(RefreshEncoreCallers $job): bool => $job->target->is($move->application));
});
