<?php

declare(strict_types=1);

use App\Enums\AiTask;
use App\Models\AiRequest;
use App\Services\Ai\AiAgent;
use Tests\Support\AiFixtures;

it('gives the cron dialog the address that writes a schedule from words', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);

    $this->actingAs($team->owner)
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn($page) => $page->where('cron.ai_href', route('servers.applications.cron-jobs.ai.store', [$application->server, $application])));
});

it('leaves the address out when AI help is off', function () {
    $team = AiFixtures::team(enabled: false);
    $application = AiFixtures::application($team);

    $this->actingAs($team->owner)
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn($page) => $page->where('cron.ai_href', null));
});

it('says plainly when the words did not make a schedule', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    AiAgent::fake([['expression' => '61 * * * *']]);

    $this->actingAs($team->owner)
        ->postJson(route('servers.applications.cron-jobs.ai.store', [$application->server, $application]), ['words' => 'every 61 minutes'])
        ->assertOk()
        ->assertJson(['status' => 'failed', 'error' => "AI couldn't turn that into a schedule. Try other words, or pick one below."]);

    expect(AiRequest::query()->sole()->task)->toBe(AiTask::WriteCron);
});
