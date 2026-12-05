<?php

declare(strict_types=1);

use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Models\Application;
use Tests\Support\AiFixtures;

function logsPageAiUrl(Application $application): string
{
    return route('servers.applications.logs', [$application->server, $application]);
}

it('offers AI help on the Logs page with the server timezone', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team, server: ['meta' => ['timezone' => 'Africa/Lagos']]);

    $this->actingAs($team->owner)
        ->get(logsPageAiUrl($application))
        ->assertInertia(fn($page) => $page
            ->where('ai.panel.ask', route('servers.applications.logs.ai.store', [$application->server, $application]))
            ->where('ai.panel.latest', null)
            ->where('ai.timezone', 'Africa/Lagos'));
});

it('shows the app\'s latest errors answer', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    $request = AiFixtures::request($application, AiTask::ExplainErrors, ['window' => '1h', 'from' => 1000, 'to' => 2000], $team);
    $request->update(['status' => AiRequestStatus::Done, 'model_label' => 'Claude Opus 5.5', 'answer' => ['range' => ['from' => 1000, 'to' => 2000], 'issues' => [['group' => 1, 'title' => 'A missing variable', 'explanation' => 'The cart is never set.', 'steps' => ['Set it.'], 'setting' => 'none', 'count' => 3, 'first' => 1000, 'last' => 2000]]]]);

    $this->actingAs($team->owner)
        ->get(logsPageAiUrl($application))
        ->assertInertia(fn($page) => $page->where('ai.panel.latest.id', $request->id)->where('ai.panel.latest.answer.issues.0.title', 'A missing variable'));
});

it('offers nothing on the Logs page when AI help is off', function () {
    $team = AiFixtures::team(enabled: false);

    $this->actingAs($team->owner)->get(logsPageAiUrl(AiFixtures::application($team)))->assertInertia(fn($page) => $page->where('ai', null));
});
