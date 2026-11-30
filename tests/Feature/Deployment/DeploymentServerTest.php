<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Jobs\RollbackApplication;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Panel\RollbackHistory;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

function builtOnMoved(): array
{
    $team = Team::factory()->create();
    $old = Server::factory()->for($team)->create(['name' => 'forge-01']);
    $new = Server::factory()->for($team)->create(['name' => 'forge-02']);
    $application = Application::factory()->for($team)->for($old)->create(['name' => 'atlas', 'current_release' => '20261130-090000']);
    $before = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'release' => '20261129-090000', 'finished_at' => now()->subDay()]);
    $live = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'release' => '20261130-090000', 'finished_at' => now()->subHour()]);
    $application->forceFill(['server_id' => $new->id, 'current_release' => '20261130-120000'])->save();
    $moved = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'release' => '20261130-120000', 'finished_at' => now()]);

    return [$team, $application->fresh(), $before, $live, $moved];
}

function builtOnMember(Team $team): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    return $user->fresh();
}

test('a deployment records the server its app is on when it is made', function () {
    $server = Server::factory()->create();
    $application = Application::factory()->for($server->team)->for($server)->create();

    expect(Deployment::factory()->for($application)->create()->server_id)->toBe($server->id);
});

test('the release a rollback goes back to was built on the server the app is on now', function () {
    [, $application, , , $moved] = builtOnMoved();

    expect(app(RollbackHistory::class)->previous($application))->toBeNull();

    $again = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Succeeded, 'release' => '20261130-130000', 'finished_at' => now()->addMinute()]);
    $application->forceFill(['current_release' => '20261130-130000'])->save();

    expect(app(RollbackHistory::class)->previous($application->fresh())?->is($moved))->toBeTrue()
        ->and($again->server_id)->toBe($moved->server_id);
});

test('the releases page marks releases built on another server and offers no rollback to them', function () {
    [$team, $application, , $live] = builtOnMoved();

    $this->actingAs(builtOnMember($team))
        ->get(route('servers.applications.releases.index', [$application->server, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('releases.0.release', '20261130-120000')
            ->where('releases.0.built_on', null)
            ->where('releases.0.on_disk', true)
            ->where('releases.1.built_on', 'forge-01')
            ->where('releases.1.on_disk', false)
            ->where('releases.1.pin', $live->commit_hash)
            ->where('releases.2.built_on', 'forge-01')
            ->where('releases.2.on_disk', false));
});

test('a rollback to a release built on another server is refused with what to do instead', function () {
    Queue::fake();
    [$team, $application] = builtOnMoved();

    $this->actingAs(builtOnMember($team))
        ->post(route('servers.applications.rollback', [$application->server, $application]), ['release' => '20261130-090000'])
        ->assertSessionHasErrors(['release' => "That release isn't on forge-02, so there's nothing to roll back to. Deploy its commit instead."]);

    Queue::assertNotPushed(RollbackApplication::class);
});
