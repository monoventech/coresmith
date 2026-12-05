<?php

declare(strict_types=1);

use App\Models\Server;
use Tests\Support\AiFixtures;

it('offers setup suggestions on Add an app and Edit setup when AI help is on', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    $server = $application->server;
    $server->update(['status' => 'active']);

    $this->actingAs($team->owner)
        ->get(route('servers.applications.create', $server))
        ->assertInertia(fn($page) => $page->where('ai_suggest', route('servers.repository-stack.ai.store', $server)));

    $this->actingAs($team->owner)
        ->get(route('servers.applications.setup.edit', [$server, $application]))
        ->assertInertia(fn($page) => $page->where('ai_suggest', route('servers.applications.setup.ai.store', [$server, $application])));
});

it('offers no setup suggestions when AI help is off', function () {
    $team = AiFixtures::team(enabled: false);
    $server = Server::factory()->for($team)->create(['status' => 'active']);

    $this->actingAs($team->owner)
        ->get(route('servers.applications.create', $server))
        ->assertInertia(fn($page) => $page->where('ai_suggest', null));
});
