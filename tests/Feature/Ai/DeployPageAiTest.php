<?php

declare(strict_types=1);

use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Models\Deployment;
use Tests\Support\AiFixtures;

function deployPageAiUrl(Deployment $deployment): string
{
    return route('servers.applications.deployments.show', [$deployment->application->server, $deployment->application, $deployment]);
}

it('offers AI help on a failed deploy', function () {
    $deployment = AiFixtures::failedDeployment(team: AiFixtures::team());

    $this->actingAs($deployment->application->team->owner)
        ->get(deployPageAiUrl($deployment))
        ->assertInertia(fn($page) => $page
            ->where('ai.ask', route('servers.applications.deployments.ai.store', [$deployment->application->server, $deployment->application, $deployment]))
            ->where('ai.off', null)
            ->where('ai.latest', null));
});

it('shows the latest saved answer to a teammate', function () {
    $deployment = AiFixtures::failedDeployment(team: AiFixtures::team());
    $team = $deployment->application->team;
    $request = AiFixtures::request($deployment, AiTask::ExplainDeploy, team: $team);
    $request->update(['status' => AiRequestStatus::Done, 'model_label' => 'Claude Opus 5.5', 'answer' => ['cause' => 'Chart.vue is chart.vue.', 'steps' => ['Rename it.'], 'evidence' => [], 'confidence' => 'medium', 'setting' => 'none']]);

    $this->actingAs(AiFixtures::member($team))
        ->get(deployPageAiUrl($deployment))
        ->assertInertia(fn($page) => $page->where('ai.latest.id', $request->id)->where('ai.latest.status', 'done')->where('ai.latest.answer.cause', 'Chart.vue is chart.vue.'));
});

it('tells an owner where to connect a provider, and shows others nothing', function () {
    $deployment = AiFixtures::failedDeployment();
    $team = $deployment->application->team;

    $this->actingAs($team->owner)
        ->get(deployPageAiUrl($deployment))
        ->assertInertia(fn($page) => $page->where('ai.ask', null)->where('ai.off.message', 'AI can explain failures like this.')->where('ai.off.action', 'Connect a provider in Settings › AI')->where('ai.off.href', route('settings.ai')));

    $this->actingAs(AiFixtures::member($team))
        ->get(deployPageAiUrl($deployment))
        ->assertInertia(fn($page) => $page->where('ai', null));
});

it('offers nothing on a deploy that did not fail, or once an owner turned AI help off', function () {
    $off = AiFixtures::failedDeployment(team: AiFixtures::team(enabled: false));
    $succeeded = AiFixtures::failedDeployment(team: AiFixtures::team());
    $succeeded->update(['status' => 'succeeded']);

    $this->actingAs($off->application->team->owner)->get(deployPageAiUrl($off))->assertInertia(fn($page) => $page->where('ai', null));
    $this->actingAs($succeeded->application->team->owner)->get(deployPageAiUrl($succeeded))->assertInertia(fn($page) => $page->where('ai', null));
});

it('shows a request left waiting too long as failed', function () {
    $deployment = AiFixtures::failedDeployment(team: AiFixtures::team());
    $request = AiFixtures::request($deployment, AiTask::ExplainDeploy, team: $deployment->application->team);
    $request->forceFill(['created_at' => now()->subMinutes(6)])->save();

    $this->actingAs($deployment->application->team->owner)
        ->getJson(route('ai.show', $request))
        ->assertJson(['status' => 'failed', 'error' => "AI couldn't answer this time. Ask again in a minute."]);
});
