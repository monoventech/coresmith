<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\DeployApplication;
use App\Jobs\MoveApplication;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Deployment\AppSettings;
use App\Services\Deployment\DeployGuard;
use App\Services\Moves\Servers\AppMoves;
use App\Services\Moves\Servers\CaddyCertificates;
use App\Services\Server\PortAllocator;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function startMoveSetup(array $attributes = []): array
{
    $team = Team::factory()->create();
    $from = Server::factory()->active()->for($team)->create(['name' => 'forge-01']);
    $to = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    $application = Application::factory()->for($team)->for($from)->create([
        'name' => 'atlas',
        'slug' => 'atlas',
        'system_user' => 'coresmith-app-atlas',
        'base_port' => 8100,
        'current_release' => '20261130-090000',
        'power_state' => PowerState::Active,
        'domain' => 'atlas.example.com',
        'env_variables' => "APP_ENV=production\nDB_HOST=db.example.invalid",
        ...$attributes,
    ]);
    $owner = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    return [$from, $to, $application, $owner->fresh()];
}

function startMoveTransport(string $find = "files 0 0\n"): FakeSSHTransport
{
    $transport = (new FakeSSHTransport)->respondTo('find .', $find);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    return $transport;
}

function startMovePost(User $user, Server $from, Application $application, Server $to): TestResponse
{
    return test()->actingAs($user)->post(route('servers.applications.move.store', [$from, $application]), ['server' => $to->id]);
}

test('an app that was never deployed moves at once', function () {
    Queue::fake();
    [$from, $to, $application, $owner] = startMoveSetup(['current_release' => null]);
    startMoveTransport();

    startMovePost($owner, $from, $application, $to)
        ->assertRedirect(route('servers.applications.show', [$to, $application]))
        ->assertSessionHas('success', 'Moved. atlas is on forge-02 now.');

    $move = ApplicationMove::query()->sole();

    expect($application->fresh()->server_id)->toBe($to->id)
        ->and($move->state)->toBe(ApplicationMove::FINISHED)
        ->and($move->finished_at)->not->toBeNull()
        ->and(Activity::query()->where('description', 'application_moved')->exists())->toBeTrue();

    Queue::assertNotPushed(MoveApplication::class);
});

test('a move to a server where another app is getting its ports says to try again, and nothing changes', function () {
    Queue::fake();
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    [$from, $to, $application, $owner] = startMoveSetup(['current_release' => null]);
    startMoveTransport();
    $held = app(PortAllocator::class)->lock($to);
    $held->get();

    startMovePost($owner, $from, $application, $to)
        ->assertSessionHasErrors(['server' => 'Coresmith is still picking ports for another app on forge-02. Try again in a minute.']);

    expect($application->fresh()->server_id)->toBe($from->id)
        ->and($application->fresh()->base_port)->toBe(8100)
        ->and(ApplicationMove::query()->exists())->toBeFalse();

    $held->release();
});

test("a deployed app's move switches it to the new server, keeps the old values, and queues the move", function () {
    Queue::fake();
    [$from, $to, $application, $owner] = startMoveSetup();
    startMoveTransport();

    startMovePost($owner, $from, $application, $to)
        ->assertRedirect(route('servers.applications.show', [$to, $application]))
        ->assertSessionHas('success', 'Moving atlas to forge-02. It keeps answering on forge-01 until the new copy is live.');

    $application->refresh();
    $move = ApplicationMove::query()->sole();

    expect($application->server_id)->toBe($to->id)
        ->and($application->current_release)->toBeNull()
        ->and($application->slug)->toBe('atlas')
        ->and($move->state)->toBe(ApplicationMove::DEPLOYING)
        ->and($move->snapshot)->toMatchArray(['server_id' => $from->id, 'slug' => 'atlas', 'system_user' => 'coresmith-app-atlas', 'base_port' => 8100, 'current_release' => '20261130-090000', 'domains' => ['atlas.example.com']])
        ->and(Activity::query()->where('description', 'application_moving')->value('properties')->all())->toEqual(['from' => 'forge-01', 'to' => 'forge-02']);

    Queue::assertPushed(MoveApplication::class, fn(MoveApplication $job): bool => $job->move->is($move));
});

test('a move keeps the settings the app ran with out of sight, and a cancelled one gives them back', function () {
    Queue::fake();
    [$from, $to, $application, $owner] = startMoveSetup(['env_variables' => "API_URL=https://old.test\nSTRIPE_SECRET=sk_live_4242424242\n"]);
    $settings = app(AppSettings::class);
    $settings->change($application, "API_URL=https://new.test\nSTRIPE_SECRET=sk_live_4242424242\n");
    startMoveTransport();
    startMovePost($owner, $from, $application, $to)->assertSessionHas('success');
    $move = ApplicationMove::query()->sole();

    expect(json_encode($move->snapshot))->not->toContain('sk_live')->not->toContain('old.test')
        ->and($application->refresh()->running_env)->toBeNull()
        ->and($settings->outdated($application))->toBeFalse();

    app(AppMoves::class)->revert($move, ApplicationMove::CANCELLED);
    expect($application->refresh()->running_env)->toContain('https://old.test')->toContain('sk_live')
        ->and($settings->state($application))->toBe(['state' => 'older', 'error' => null]);
});

test("the app keeps its slug on the new server unless another app there has it, and its address doesn't change", function () {
    Queue::fake();
    [$from, $to, $application, $owner] = startMoveSetup();
    Application::factory()->for($application->team)->for($to)->create(['slug' => 'atlas', 'system_user' => 'coresmith-app-atlas']);
    $handle = $application->handle;
    startMoveTransport();

    startMovePost($owner, $from, $application, $to)->assertSessionHasNoErrors();

    $application->refresh();

    expect($application->slug)->toStartWith('atlas-')
        ->and($application->system_user)->toBe('coresmith-app-' . $application->slug)
        ->and($application->handle)->toBe($handle);
});

test("variables that point at a database Coresmith doesn't manage are refused, and nothing changes", function () {
    Queue::fake();
    [$from, $to, $application, $owner] = startMoveSetup(['env_variables' => "DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=atlas"]);
    startMoveTransport();

    startMovePost($owner, $from, $application, $to)
        ->assertSessionHasErrors(['server' => "atlas's variables point at PostgreSQL on forge-01 that Coresmith doesn't manage, so Coresmith can't copy it. Connect a database Coresmith made, or point the variables somewhere else."]);

    expect($application->fresh()->server_id)->toBe($from->id)
        ->and(ApplicationMove::query()->exists())->toBeFalse();
});

test('an app that keeps data starts by copying it, one step for its files and one per database', function () {
    Queue::fake();
    [$from, $to, $application, $owner] = startMoveSetup(['env_variables' => "DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=atlas_production"]);
    $database = ManagedDatabase::factory()->postgres()->for($application->team)->for($from)->create(['name' => 'atlas_production']);
    $application->databases()->attach($database);
    startMoveTransport("sqlite database/database.sqlite\nfiles 3 4096\n");

    startMovePost($owner, $from, $application, $to)
        ->assertSessionHas('success', 'Moving atlas to forge-02. Visitors see the maintenance page on forge-01 while Coresmith copies its data.');

    $move = ApplicationMove::query()->sole();

    expect($move->state)->toBe(ApplicationMove::COPYING)
        ->and($move->notes['steps'])->toBe(['shared', 'database:' . $database->id]);

    Queue::assertPushed(MoveApplication::class);
});

test("a server that can't take the app is refused with its reason, and a member can't move apps at all", function () {
    Queue::fake();
    [$from, $to, $application, $owner] = startMoveSetup();
    $to->forceFill(['unreachable_since' => now()])->save();
    startMoveTransport();

    startMovePost($owner, $from, $application, $to)->assertSessionHasErrors(['server' => "forge-02 isn't answering over SSH."]);

    $member = User::factory()->create();
    $application->team->members()->attach($member, ['role' => TeamRole::Member->value]);

    startMovePost($member->fresh(), $from, $application, $to)->assertForbidden();
});

test('the move copies certificates, then deploys the live commit on the new server', function () {
    Queue::fake();
    [$from, $to, $application] = startMoveSetup();
    Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'release' => '20261130-090000', 'commit_hash' => str_repeat('c', 40)]);
    $application->forceFill(['server_id' => $to->id, 'current_release' => null])->save();
    $move = ApplicationMove::factory()->for($application)->create(['team_id' => $application->team_id, 'from_server_id' => $from->id, 'to_server_id' => $to->id, 'snapshot' => ['server_id' => $from->id, 'current_release' => '20261130-090000']]);
    $transport = (new FakeSSHTransport)->respondTo('base64 -w0', "certificates/acme-v02.api.letsencrypt.org-directory/atlas.example.com\nH4sIAAAA\n");
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    (new MoveApplication($move))->handle(app(SSHConnectionManager::class), app(CaddyCertificates::class));

    $deployment = $move->fresh()->deployment;

    expect($transport->inputFor('base64 -d'))->toBe('H4sIAAAA')
        ->and($deployment->pinned_commit)->toBe(str_repeat('c', 40))
        ->and($deployment->server_id)->toBe($to->id)
        ->and($deployment->trigger)->toBe('move')
        ->and($move->fresh()->notes)->toBeNull();

    Queue::assertPushed(DeployApplication::class);
});

test("an old server that doesn't answer doesn't stop the move, and says the new server asks for its own certificates", function () {
    Queue::fake();
    [$from, $to, $application] = startMoveSetup();
    $application->forceFill(['server_id' => $to->id, 'current_release' => null])->save();
    $move = ApplicationMove::factory()->for($application)->create(['team_id' => $application->team_id, 'from_server_id' => $from->id, 'to_server_id' => $to->id]);
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => (new FakeSSHTransport)->refuseConnections());

    (new MoveApplication($move))->handle(app(SSHConnectionManager::class), app(CaddyCertificates::class));

    expect($move->fresh()->deployment)->not->toBeNull()
        ->and($move->fresh()->notes)->toBe(['certificates' => "Coresmith couldn't copy the certificates from forge-01, so forge-02 asks for its own once DNS points at it."]);

    Queue::assertPushed(DeployApplication::class);
});

test('deploys and rollbacks are refused while the move deploys', function () {
    Queue::fake();
    [$from, $to, $application, $owner] = startMoveSetup();
    $application->forceFill(['server_id' => $to->id])->save();
    ApplicationMove::factory()->for($application)->create(['team_id' => $application->team_id, 'from_server_id' => $from->id, 'to_server_id' => $to->id]);

    expect(app(DeployGuard::class)->refusal($application->fresh()))->toBe('atlas is moving to forge-02, so nothing was deployed. Deploy once the move finishes.');

    $this->actingAs($owner)->post(route('servers.applications.rollback', [$to, $application]))
        ->assertSessionHas('error', 'atlas is moving to forge-02. Roll back once the move finishes.');

    Queue::assertNothingPushed();
});
