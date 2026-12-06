<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Services\Ai\AiStatus;
use App\Services\Ai\ModelSource;
use Tests\Support\AiFixtures;
use Tests\Support\FakeModelSource;

function aiUpgradeNotInPlan(): void
{
    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::off(AiOffReason::NotInPlan)));
}

function aiUpgradeLink(): array
{
    return ['label' => 'Switch to Pro', 'href' => route('settings.billing', ['plan' => 'pro'])];
}

it('offers the owner Pro on a failed deploy, and tells anyone else to ask an owner', function () {
    $deployment = AiFixtures::failedDeployment(team: AiFixtures::team());
    $team = $deployment->application->team;
    $show = route('servers.applications.deployments.show', [$deployment->application->server, $deployment->application, $deployment]);
    aiUpgradeNotInPlan();

    $this->actingAs($team->owner)->get($show)->assertInertia(fn($page) => $page
        ->where('ai.off.message', 'AI help is part of Pro and Business.')
        ->where('ai.off.action', 'Switch to Pro')
        ->where('ai.off.href', route('settings.billing', ['plan' => 'pro']))
        ->where('ai.off.disabled', true));

    $this->actingAs(AiFixtures::member($team))->get($show)->assertInertia(fn($page) => $page
        ->where('ai.off.message', 'AI help is part of Pro and Business. Ask an owner to switch to Pro.')
        ->where('ai.off.action', null)
        ->where('ai.off.href', null));
});

it('offers the owner Pro on the Logs page', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    aiUpgradeNotInPlan();

    $this->actingAs($team->owner)
        ->get(route('servers.applications.logs', [$application->server, $application]))
        ->assertInertia(fn($page) => $page
            ->where('ai.panel.off.action', 'Switch to Pro')
            ->where('ai.panel.off.href', route('settings.billing', ['plan' => 'pro'])));
});

it('offers the owner Pro where AI would suggest a setup value or write a cron schedule', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    $server = $application->server;
    $server->update(['status' => 'active']);
    aiUpgradeNotInPlan();

    $this->actingAs($team->owner)
        ->get(route('servers.applications.create', $server))
        ->assertInertia(fn($page) => $page->where('ai_off', 'AI help is part of Pro and Business.')->where('ai_upgrade', aiUpgradeLink()));

    $this->actingAs($team->owner)
        ->get(route('servers.applications.setup.edit', [$server, $application]))
        ->assertInertia(fn($page) => $page->where('ai_upgrade', aiUpgradeLink()));

    $this->actingAs($team->owner)
        ->get(route('servers.applications.show', [$server, $application]))
        ->assertInertia(fn($page) => $page->where('cron.ai_off', 'AI help is part of Pro and Business.')->where('cron.ai_upgrade', aiUpgradeLink()));
});

it('offers no plan when AI help is off for another reason', function (AiOffReason $reason) {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    $application->server->update(['status' => 'active']);
    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::off($reason)));

    $this->actingAs($team->owner)
        ->get(route('servers.applications.create', $application->server))
        ->assertInertia(fn($page) => $page->where('ai_upgrade', null));

    $this->actingAs($team->owner)
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn($page) => $page->where('cron.ai_upgrade', null));
})->with([AiOffReason::ReadOnly, AiOffReason::Paused, AiOffReason::Unavailable]);
