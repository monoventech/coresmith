<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Jobs\CheckCertificates;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Moves\Servers\MoveSnapshot;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia;

beforeEach(fn() => Bus::fake([CheckCertificates::class]));

function movePropsSetup(string $state = ApplicationMove::DEPLOYING, array $move = []): array
{
    $team = Team::factory()->create();
    $from = Server::factory()->active()->for($team)->create(['name' => 'forge-01']);
    $to = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    $application = Application::factory()->for($team)->for($from)->create(['name' => 'atlas', 'current_release' => '20261130-090000', 'domain' => 'atlas.example.com']);
    $snapshot = MoveSnapshot::take($application);
    $application->forceFill(['server_id' => $to->id, 'current_release' => null])->save();
    $deployment = Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Running, 'server_id' => $to->id]);
    ApplicationMove::factory()->for($application)->create(['team_id' => $team->id, 'from_server_id' => $from->id, 'to_server_id' => $to->id, 'deployment_id' => $deployment->id, 'snapshot' => $snapshot, 'state' => $state, ...$move]);

    return [$team, $to, $application->fresh()];
}

function movePropsMember(Team $team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

test('the app page carries a move while it deploys, with Cancel for people who may move the app', function () {
    [$team, $to, $application] = movePropsSetup();

    $this->actingAs(movePropsMember($team, TeamRole::Owner))
        ->get(route('servers.applications.show', [$to, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('can.move', true)
            ->where('move_href', route('servers.applications.move.store', [$to, $application]))
            ->where('move.state', ApplicationMove::DEPLOYING)
            ->where('move.from', 'forge-01')
            ->where('move.to', 'forge-02')
            ->where('move.release', '20261130-090000')
            ->where('move.away', false)
            ->where('move.cancel_href', route('servers.applications.move.destroy', [$to, $application]))
            ->where('move.finish_href', null));

    $this->actingAs(movePropsMember($team, TeamRole::Member))
        ->get(route('servers.applications.show', [$to, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('can.move', false)
            ->where('move_href', null)
            ->where('move.state', ApplicationMove::DEPLOYING)
            ->where('move.cancel_href', null));

    Server::query()->where('name', 'forge-01')->sole()->forceFill(['unreachable_since' => now()])->save();
    $this->get(route('servers.applications.show', [$to, $application]))->assertInertia(fn(AssertableInertia $page) => $page->where('move.away', true)->where('server.away', false));
});

test('a failed move shows for a day and then goes, and a cancelled one never shows', function (string $state, int $hoursAgo, bool $shown) {
    [$team, $to, $application] = movePropsSetup($state, ['finished_at' => now()->subHours($hoursAgo), 'failure' => 'npm run build exited with 1.']);

    $this->actingAs(movePropsMember($team, TeamRole::Owner))
        ->get(route('servers.applications.show', [$to, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $shown
            ? $page->where('move.state', ApplicationMove::FAILED)->where('move.failure', 'npm run build exited with 1.')
            : $page->where('move', null));
})->with([
    'failed an hour ago' => [ApplicationMove::FAILED, 1, true],
    'failed two days ago' => [ApplicationMove::FAILED, 48, false],
    'cancelled' => [ApplicationMove::CANCELLED, 1, false],
]);

test('the check lists the servers, who moves each domain, the live commit and a database Coresmith can\'t copy', function () {
    $team = Team::factory()->create();
    $from = Server::factory()->active()->for($team)->create(['name' => 'forge-01']);
    Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    $application = Application::factory()->for($team)->for($from)->create(['name' => 'atlas', 'current_release' => null, 'domain' => 'atlas.example.com', 'env_variables' => "DB_CONNECTION=pgsql\nDB_HOST=127.0.0.1\nDB_DATABASE=atlas"]);

    $this->actingAs(movePropsMember($team, TeamRole::Owner))
        ->getJson(route('servers.applications.move.check', [$from, $application]))
        ->assertOk()
        ->assertJson([
            'refusal' => null,
            'deployed' => false,
            'commit' => null,
            'servers' => [['name' => 'forge-02', 'usable' => true]],
            'domains' => [['host' => 'atlas.example.com', 'coresmith' => false]],
            'check' => ['read' => true, 'services' => ['postgresql'], 'unmanaged' => ['postgresql'], 'holds_data' => false],
            'data' => "atlas's variables point at PostgreSQL on forge-01 that Coresmith doesn't manage, so Coresmith can't copy it. Connect a database Coresmith made, or point the variables somewhere else.",
            'copies' => [],
        ]);
});
