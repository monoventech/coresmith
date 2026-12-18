<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\AiTask;
use App\Enums\Plan;
use App\Models\AiProvider;
use App\Models\AiSetting;
use App\Models\Team;
use App\Services\Ai\AiStatus;
use App\Services\Ai\ModelChoice;
use App\Services\Ai\ModelSource;
use App\Services\Ai\OwnProviderFirst;
use App\Services\Ai\TeamModelSource;
use Carbon\CarbonImmutable;
use Tests\Support\CloudBilling;

function ownProviderFirstCoresmith(): ModelSource
{
    $source = new class implements ModelSource
    {
        public int $asked = 0;

        /** @var list<string> */
        public array $refused = [];

        public function status(Team $team): AiStatus
        {
            $this->asked++;

            return AiStatus::on()->withAllowance(12, 500, CarbonImmutable::parse('2027-01-01'));
        }

        public function choose(Team $team, AiTask $task, int $inputTokens, array $avoid = []): array
        {
            $this->asked++;

            return [new ModelChoice('anthropic', 'sk-coresmith', null, 'claude-haiku-5-5', 'Claude Haiku 5.5', ref: 'coresmith-model')];
        }

        public function refused(ModelChoice $choice): void
        {
            $this->refused[] = (string) $choice->ref;
        }
    };

    app()->bind(ModelSource::class, fn() => $source);

    return $source;
}

/**
 * @return array{0: Team, 1: AiProvider}
 */
function ownProviderFirstTeam(Plan $plan = Plan::Pro, bool $refused = false, bool $on = true): array
{
    $team = Team::factory()->subscribed($plan)->owned()->create();
    $provider = AiProvider::factory()->openai()->for($team)->create($refused ? ['refused_at' => now()] : []);
    AiSetting::factory()->for($team)->create(['enabled' => $on, 'main_provider_id' => $provider->id, 'main_model' => 'gpt-6.2-sol']);

    return [$team, $provider];
}

beforeEach(function () {
    CloudBilling::enable();
});

it('answers from Coresmith AI on Cloud until the team picks its own provider', function () {
    ownProviderFirstCoresmith();
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $source = app(ModelSource::class);

    expect($source)->toBeInstanceOf(OwnProviderFirst::class)
        ->and($source->status($team)->used)->toBe(12)
        ->and($source->choose($team, AiTask::ExplainDeploy, 100)[0]->ref)->toBe('coresmith-model');
});

it('answers only from the team\'s own provider once it is on', function () {
    $coresmith = ownProviderFirstCoresmith();
    [$team, $provider] = ownProviderFirstTeam();
    $source = app(ModelSource::class);
    $status = $source->status($team);
    $choices = $source->choose($team, AiTask::ExplainDeploy, 100);

    expect($status->isOn())->toBeTrue()
        ->and($status->used)->toBeNull()
        ->and($choices)->toHaveCount(1)
        ->and($choices[0]->ref)->toBe($provider->id)
        ->and($choices[0]->model)->toBe('gpt-6.2-sol')
        ->and($coresmith->asked)->toBe(0);
});

it('goes back to Coresmith AI when the team turns its own provider off', function () {
    ownProviderFirstCoresmith();
    [$team] = ownProviderFirstTeam(on: false);

    expect(app(ModelSource::class)->choose($team, AiTask::ExplainDeploy, 100)[0]->ref)->toBe('coresmith-model');
});

it('keeps AI help to the plans that include it, whoever\'s key it uses', function () {
    $coresmith = ownProviderFirstCoresmith();
    [$starter] = ownProviderFirstTeam(Plan::Starter);
    $lapsed = Team::factory()->trialEnded()->owned()->create();
    $provider = AiProvider::factory()->openai()->for($lapsed)->create();
    AiSetting::factory()->for($lapsed)->create(['main_provider_id' => $provider->id, 'main_model' => 'gpt-6.2-sol']);
    $source = app(ModelSource::class);

    expect($source->status($starter)->off)->toBe(AiOffReason::NotInPlan)
        ->and($source->choose($starter, AiTask::ExplainDeploy, 100))->toBe([])
        ->and($source->status($lapsed)->off)->toBe(AiOffReason::ReadOnly)
        ->and($source->choose($lapsed, AiTask::ExplainDeploy, 100))->toBe([])
        ->and($coresmith->asked)->toBe(0);
});

it('never falls back to Coresmith AI when the team\'s own key is refused', function () {
    $coresmith = ownProviderFirstCoresmith();
    [$team] = ownProviderFirstTeam(refused: true);
    $source = app(ModelSource::class);
    $status = $source->status($team);

    expect($status->off)->toBe(AiOffReason::KeyRefused)
        ->and($status->provider)->toBe('OpenAI')
        ->and($source->choose($team, AiTask::ExplainDeploy, 100))->toBe([])
        ->and($coresmith->asked)->toBe(0);
});

it('tells the right source that a key was refused', function () {
    $coresmith = ownProviderFirstCoresmith();
    [$team, $provider] = ownProviderFirstTeam();
    $source = app(ModelSource::class);

    $source->refused($source->choose($team, AiTask::ExplainDeploy, 100)[0]);
    $source->refused(new ModelChoice('anthropic', 'sk-coresmith', null, 'claude-haiku-5-5', 'Claude Haiku 5.5', ref: 'coresmith-model'));

    expect($provider->fresh()->refused_at)->not->toBeNull()
        ->and($coresmith->refused)->toBe(['coresmith-model']);
});

it('says Coresmith AI is unavailable on Cloud without the admin package, and still answers from a team\'s own provider', function () {
    [$own] = ownProviderFirstTeam();
    $plain = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $source = app(ModelSource::class);

    expect($source)->toBeInstanceOf(OwnProviderFirst::class)
        ->and($source->status($plain)->off)->toBe(AiOffReason::Unavailable)
        ->and($source->status($own)->isOn())->toBeTrue();
});

it('leaves self-hosted with the team\'s own providers', function () {
    config(['coresmith.edition' => 'self-hosted']);

    expect(app(ModelSource::class))->toBeInstanceOf(TeamModelSource::class);
});
