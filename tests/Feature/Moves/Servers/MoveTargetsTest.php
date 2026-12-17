<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Jobs\CheckDefaultDomain;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\DatabaseReplica;
use App\Models\DatabaseUser;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Moves\Servers\MoveTargets;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\Cache;

function moveTargetsTeam(): array
{
    $team = Team::factory()->create(['app_domain' => 'apps.example.invalid']);
    $home = Server::factory()->active()->for($team)->create(['name' => 'forge-01']);
    $application = Application::factory()->for($team)->for($home)->create(['name' => 'atlas', 'current_release' => '20261130-090000', 'default_domain' => 'atlas.apps.example.invalid', 'domain' => 'atlas.apps.example.invalid']);

    return [$team, $home, $application];
}

function moveTargetsMember(Team $team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function moveTargetsNames(User $user, Application $application): array
{
    return array_column(app(MoveTargets::class)->for($user, $application), 'name');
}

test("the targets are the team's other active servers, in name order", function () {
    [$team, , $application] = moveTargetsTeam();
    Server::factory()->active()->for($team)->create(['name' => 'forge-03']);
    Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    Server::factory()->for($team)->create(['name' => 'pending-01', 'status' => ServerStatus::Pending]);
    Server::factory()->active()->for($team)->create(['name' => 'removed-01'])->delete();
    Server::factory()->active()->create(['name' => 'elsewhere-01']);

    expect(moveTargetsNames(moveTargetsMember($team, TeamRole::Owner), $application))->toBe(['forge-02', 'forge-03']);
});

test('a developer sees only the servers they were given or added', function () {
    [$team, , $application] = moveTargetsTeam();
    $developer = moveTargetsMember($team, TeamRole::Developer);
    $given = Server::factory()->active()->for($team)->create(['name' => 'given-01']);
    Server::factory()->active()->for($team)->create(['name' => 'added-01', 'created_by' => $developer->id]);
    Server::factory()->active()->for($team)->create(['name' => 'hidden-01']);
    app(TeamAccess::class)->grant($team, $developer, $given);

    expect(moveTargetsNames($developer, $application))->toBe(['added-01', 'given-01']);
});

test("a server that isn't answering or shows a new host key can't be picked, and says why", function () {
    [$team, , $application] = moveTargetsTeam();
    Server::factory()->active()->for($team)->create(['name' => 'forge-02', 'unreachable_since' => now()]);
    Server::factory()->active()->for($team)->create(['name' => 'forge-03', 'pending_host_key_fingerprint' => 'SHA256:new']);

    $targets = app(MoveTargets::class)->for(moveTargetsMember($team, TeamRole::Owner), $application);

    expect($targets[0])->toMatchArray(['name' => 'forge-02', 'usable' => false, 'reason' => "forge-02 isn't answering over SSH."])
        ->and($targets[1])->toMatchArray(['name' => 'forge-03', 'usable' => false, 'reason' => 'forge-03 presented a new host key. Check it on its page first.']);
});

test("a server the team's default domain doesn't reach warns that the app's address stops working there", function () {
    [$team, , $application] = moveTargetsTeam();
    $reached = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    $missed = Server::factory()->active()->for($team)->create(['name' => 'forge-03']);
    Cache::put(CheckDefaultDomain::cacheKey($team), ['domain' => 'apps.example.invalid', 'servers' => [
        ['id' => (string) $reached->id, 'name' => 'forge-02', 'usable' => true],
        ['id' => (string) $missed->id, 'name' => 'forge-03', 'usable' => false],
    ]]);

    $targets = app(MoveTargets::class)->for(moveTargetsMember($team, TeamRole::Owner), $application);

    expect($targets[0])->toMatchArray(['name' => 'forge-02', 'usable' => true, 'note' => null])
        ->and($targets[1])->toMatchArray(['name' => 'forge-03', 'usable' => true, 'note' => "*.apps.example.invalid doesn't point at forge-03, so atlas.apps.example.invalid stops working there. Give atlas a domain of its own after the move."]);
});

test("a server where another app already serves Inertia SSR on the default port warns that the app's SSR server has to follow INERTIA_SSR_PORT", function () {
    [$team, , $application] = moveTargetsTeam();
    $application->forceFill(['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13714])->save();
    $taken = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    Server::factory()->active()->for($team)->create(['name' => 'forge-03']);
    Application::factory()->for($team)->for($taken)->create(['name' => 'beacon', 'ssr_port' => 13714]);

    $targets = app(MoveTargets::class)->for(moveTargetsMember($team, TeamRole::Owner), $application);

    expect($targets[0])->toMatchArray(['name' => 'forge-02', 'usable' => true, 'note' => "beacon already serves Inertia SSR on port 13714 on forge-02, so atlas's SSR server gets another port there. It only starts if it listens on the port in INERTIA_SSR_PORT."])
        ->and($targets[1])->toMatchArray(['name' => 'forge-03', 'note' => null]);
});

test('an app whose SSR is off, or already on a port of its own, gets no SSR note', function (array $attributes) {
    [$team, , $application] = moveTargetsTeam();
    $application->forceFill($attributes)->save();
    $taken = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    Application::factory()->for($team)->for($taken)->create(['name' => 'beacon', 'ssr_port' => 13714]);

    expect(app(MoveTargets::class)->for(moveTargetsMember($team, TeamRole::Owner), $application)[0]['note'])->toBeNull();
})->with([
    'off' => [['toggles' => ['inertia_ssr' => false], 'ssr_port' => 13714]],
    'on a port of its own' => [['toggles' => ['inertia_ssr' => true], 'ssr_port' => 13702]],
]);

test('a laravel rust or laravel go app moving next to another app on the default ssr port gets no note, since coresmith points it at its own port', function (ApplicationType $type, string $framework) {
    [$team, , $application] = moveTargetsTeam();
    $application->forceFill(['type' => $type, 'framework' => $framework, 'toggles' => ['inertia_ssr' => true], 'ssr_port' => 13714])->save();
    $taken = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    Application::factory()->for($team)->for($taken)->create(['name' => 'beacon', 'ssr_port' => 13714]);

    expect(app(MoveTargets::class)->for(moveTargetsMember($team, TeamRole::Owner), $application)[0]['note'])->toBeNull();
})->with([
    'laravel rust' => [ApplicationType::Rust, 'laravel-rust'],
    'laravel go' => [ApplicationType::Go, 'laravel-go'],
]);

test('an app with a deploy running or a move under way is refused, and an idle one is not', function () {
    [$team, , $application] = moveTargetsTeam();
    $targets = app(MoveTargets::class);

    expect($targets->refusal($application))->toBeNull();

    $running = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Running]);

    expect($targets->refusal($application))->toBe('A deploy is running. Move atlas once it finishes.');

    $running->forceFill(['status' => DeploymentStatus::Succeeded])->save();
    $to = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    ApplicationMove::factory()->for($application)->create(['team_id' => $team->id, 'to_server_id' => $to->id]);

    expect($targets->refusal($application->fresh()))->toBe('atlas is still moving to forge-02. Finish or cancel that move first.');
});

test('owners and admins may move any app, a developer only the apps they added, and a member none', function () {
    [$team, , $application] = moveTargetsTeam();
    $developer = moveTargetsMember($team, TeamRole::Developer);
    $theirs = Application::factory()->for($team)->for($application->server)->create(['created_by' => $developer->id]);

    expect(moveTargetsMember($team, TeamRole::Owner)->can('move', $application))->toBeTrue()
        ->and(moveTargetsMember($team, TeamRole::Admin)->can('move', $application))->toBeTrue()
        ->and($developer->can('move', $application))->toBeFalse()
        ->and($developer->can('move', $theirs))->toBeTrue()
        ->and(moveTargetsMember($team, TeamRole::Member)->can('move', $application))->toBeFalse();
});

test('a server that already has a database user by the same name as one the app moves with says so', function () {
    [$team, $home, $application] = moveTargetsTeam();
    $database = ManagedDatabase::factory()->postgres()->for($team)->for($home)->create(['name' => 'atlas_production', 'db_user' => 'atlas_app']);
    DatabaseUser::factory()->for($database, 'database')->create(['name' => 'analytics']);
    $application->databases()->attach($database);
    $busy = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    ManagedDatabase::factory()->postgres()->for($team)->for($busy)->create(['name' => 'analytics_db', 'db_user' => 'analytics']);

    $targets = app(MoveTargets::class)->for(moveTargetsMember($team, TeamRole::Owner), $application);

    expect($targets[0])->toMatchArray(['name' => 'forge-02', 'usable' => false, 'reason' => 'forge-02 already has a database user called analytics.']);
});

test('a server that holds a replica takes no database of that kind', function () {
    [$team, $home, $application] = moveTargetsTeam();
    $database = ManagedDatabase::factory()->postgres()->for($team)->for($home)->create(['name' => 'atlas_production', 'is_external' => false]);
    $application->databases()->attach($database);
    $holds = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    DatabaseReplica::factory()->create(['server_id' => Server::factory()->active()->for($team)->create(['name' => 'forge-03'])->id, 'replica_server_id' => $holds->id]);
    $reasons = fn(): array => array_column(app(MoveTargets::class)->for(moveTargetsMember($team, TeamRole::Owner), $application->fresh()), 'reason', 'name');

    expect($reasons())->toBe(['forge-02' => "forge-02 holds the replica of PostgreSQL on forge-03, so it can't take atlas's database.", 'forge-03' => null]);

    $application->databases()->detach();
    expect($reasons())->toBe(['forge-02' => null, 'forge-03' => null]);
});

test('a server that already has a database by the same name as one the app moves with says so', function () {
    [$team, $home, $application] = moveTargetsTeam();
    $database = ManagedDatabase::factory()->postgres()->for($team)->for($home)->create(['name' => 'atlas_production']);
    $application->databases()->attach($database);
    $busy = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    ManagedDatabase::factory()->postgres()->for($team)->for($busy)->create(['name' => 'atlas_production']);
    Server::factory()->active()->for($team)->create(['name' => 'forge-03']);

    $targets = app(MoveTargets::class)->for(moveTargetsMember($team, TeamRole::Owner), $application);

    expect($targets[0])->toMatchArray(['name' => 'forge-02', 'usable' => false, 'reason' => 'forge-02 already has a database called atlas_production.'])
        ->and($targets[1])->toMatchArray(['name' => 'forge-03', 'usable' => true]);
});
