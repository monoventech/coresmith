<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Http\Controllers\DatabaseController;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Inertia\Testing\AssertableInertia;

function serverDatabasesPage(int $count): array
{
    $team = Team::factory()->create();
    $server = Server::factory()->active()->for($team)->create();
    ManagedDatabase::factory()->for($team)->for($server)->count($count)->state(new Sequence(fn(Sequence $sequence): array => ['name' => sprintf('db_%03d', $sequence->index)]))->create();
    $owner = User::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    return [$server, $owner->fresh()];
}

test('a server with many databases pages them fifty at a time, in name order', function () {
    [$server, $owner] = serverDatabasesPage(DatabaseController::PER_PAGE + 1);

    $this->actingAs($owner)->get(route('servers.databases.index', $server))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->has('databases', DatabaseController::PER_PAGE)
            ->where('databases.0.name', 'db_000')
            ->where('pages.total', DatabaseController::PER_PAGE + 1)
            ->where('pages.last', 2)
            ->where('pages.older', route('servers.databases.index', [$server, 'page' => 2]) . '#databases'));

    $this->actingAs($owner)->get(route('servers.databases.index', [$server, 'page' => 2]))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->has('databases', 1)
            ->where('databases.0.name', 'db_050')
            ->where('pages.newer', route('servers.databases.index', [$server, 'page' => 1]) . '#databases'));

    $this->actingAs($owner)->get(route('servers.databases.index', [$server, 'page' => 9]))
        ->assertRedirect(route('servers.databases.index', [$server, 'page' => 2]) . '#databases');
});

test('the notes on where databases listen describe every database on the server, not only the page shown', function () {
    [$server, $owner] = serverDatabasesPage(DatabaseController::PER_PAGE);
    ManagedDatabase::factory()->redis()->for($server->team)->for($server)->create(['name' => 'zz_cache', 'port' => ManagedDatabase::SHARED_REDIS_PORT]);
    ManagedDatabase::factory()->for($server->team)->for($server)->create(['name' => 'zz_external', 'is_external' => true]);

    $this->actingAs($owner)->get(route('servers.databases.index', $server))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('databases.49.name', 'db_049')
            ->where('notes', ['external' => true, 'shared_redis' => true, 'sqlite' => false, 'only_sqlite' => false]));
});
