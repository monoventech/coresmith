<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Models\Team;
use App\Services\Ai\AiStatus;
use App\Services\Ai\ModelSource;
use Carbon\CarbonImmutable;
use Tests\Support\AiFixtures;
use Tests\Support\FakeModelSource;

function aiBlockedStatus(AiOffReason $reason): void
{
    $status = AiStatus::off($reason);

    app()->instance(ModelSource::class, new FakeModelSource([], $reason === AiOffReason::AllowanceUsed ? $status->withAllowance(500, 500, CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC')) : $status));
}

dataset('blocked reasons', [
    'allowance used' => [AiOffReason::AllowanceUsed, 'Your team has used its 500 Coresmith AI answers for December. More arrive on 1 January.'],
    'paused' => [AiOffReason::Paused, 'AI help is paused for this team. Contact support to turn it back on.'],
    'read-only' => [AiOffReason::ReadOnly, 'Pick a plan to use AI help again.'],
]);

it('shows the failure banner button disabled with the reason to everyone on the team', function (AiOffReason $reason, string $message) {
    $deployment = AiFixtures::failedDeployment(team: AiFixtures::team());
    $team = $deployment->application->team;
    aiBlockedStatus($reason);

    foreach ([$team->owner, AiFixtures::member($team)] as $viewer) {
        $href = $reason === AiOffReason::AllowanceUsed && $viewer->is($team->owner) ? route('settings.ai') : null;

        $this->actingAs($viewer)
            ->get(route('servers.applications.deployments.show', [$deployment->application->server, $deployment->application, $deployment]))
            ->assertInertia(fn($page) => $page->where('ai.ask', null)->where('ai.off.message', $message)->where('ai.off.disabled', true)->where('ai.off.href', $href));
    }
})->with('blocked reasons');

it('keeps the not set up line a line, not a disabled button', function () {
    $deployment = AiFixtures::failedDeployment();

    $this->actingAs($deployment->application->team->owner)
        ->get(route('servers.applications.deployments.show', [$deployment->application->server, $deployment->application, $deployment]))
        ->assertInertia(fn($page) => $page->where('ai.off.disabled', false));
});

it('shows the Logs page button disabled with the reason', function (AiOffReason $reason, string $message) {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    aiBlockedStatus($reason);

    $this->actingAs($team->owner)
        ->get(route('servers.applications.logs', [$application->server, $application]))
        ->assertInertia(fn($page) => $page->where('ai.panel.ask', null)->where('ai.panel.off.message', $message)->where('ai.panel.off.disabled', true));
})->with('blocked reasons');

it('gives the setup pages the reason in place of the suggestion address', function (AiOffReason $reason, string $message) {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    $server = $application->server;
    $server->update(['status' => 'active']);
    aiBlockedStatus($reason);

    $this->actingAs($team->owner)
        ->get(route('servers.applications.create', $server))
        ->assertInertia(fn($page) => $page->where('ai_suggest', null)->where('ai_off', $message));

    $this->actingAs($team->owner)
        ->get(route('servers.applications.setup.edit', [$server, $application]))
        ->assertInertia(fn($page) => $page->where('ai_suggest', null)->where('ai_off', $message));
})->with('blocked reasons');

it('gives the cron dialog the reason in place of the address', function (AiOffReason $reason, string $message) {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    aiBlockedStatus($reason);

    $this->actingAs($team->owner)
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn($page) => $page->where('cron.ai_href', null)->where('cron.ai_off', $message));
})->with('blocked reasons');

it('gives no reason while AI help is on, unavailable or not set up', function (?AiOffReason $reason) {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    $server = $application->server;
    $server->update(['status' => 'active']);
    app()->instance(ModelSource::class, new FakeModelSource([], $reason === null ? AiStatus::on() : AiStatus::off($reason)));

    $this->actingAs($team->owner)
        ->get(route('servers.applications.create', $server))
        ->assertInertia(fn($page) => $page->where('ai_off', null));

    $this->actingAs($team->owner)
        ->get(route('servers.applications.show', [$server, $application]))
        ->assertInertia(fn($page) => $page->where('cron.ai_off', null));
})->with([null, AiOffReason::Unavailable, AiOffReason::NotSetUp]);

it('shows nothing on the failure banner while AI help is unavailable', function () {
    $deployment = AiFixtures::failedDeployment(team: AiFixtures::team());
    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::off(AiOffReason::Unavailable)));

    $this->actingAs(Team::query()->findOrFail($deployment->application->team_id)->owner)
        ->get(route('servers.applications.deployments.show', [$deployment->application->server, $deployment->application, $deployment]))
        ->assertInertia(fn($page) => $page->where('ai', null));
});
