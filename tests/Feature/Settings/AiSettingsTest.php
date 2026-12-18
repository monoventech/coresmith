<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\AiSetting;
use App\Models\Team;
use App\Services\Ai\AiStatus;
use App\Services\Ai\CheckAgent;
use App\Services\Ai\ModelChoice;
use App\Services\Ai\ModelSource;
use App\Services\Ai\OwnProviderFirst;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\AiFixtures;
use Tests\Support\CloudBilling;

function aiSettingsAnthropicModels(): void
{
    Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => [['id' => 'claude-opus-5-5'], ['id' => 'claude-haiku-5-5']]])]);
}

function aiSettingsCoresmith(AiStatus $status): void
{
    app()->bind(ModelSource::class, fn() => new class($status) implements ModelSource
    {
        public function __construct(private readonly AiStatus $status) {}

        public function status(Team $team): AiStatus
        {
            return $this->status;
        }

        public function choose(Team $team, AiTask $task, int $inputTokens, array $avoid = []): array
        {
            return [];
        }

        public function refused(ModelChoice $choice): void {}
    });
}

it('opens on Cloud, where only owners can change it', function () {
    CloudBilling::enable();
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $member = AiFixtures::member($team);

    $this->actingAs($team->owner)->get(route('settings.ai'))
        ->assertOk()
        ->assertInertia(fn($page) => $page->component('settings/Ai')->where('ai.cloud', true)->where('ai.can_manage', true));
    $this->actingAs($member)->get(route('settings.ai'))->assertOk()->assertInertia(fn($page) => $page->where('ai.can_manage', false));
    $this->actingAs($member)->post(route('settings.ai.providers.store'), ['type' => 'anthropic', 'api_key' => 'sk-ant-key-123456'])->assertForbidden();
    aiSettingsAnthropicModels();
    $this->actingAs($team->owner)->post(route('settings.ai.providers.store'), ['type' => 'anthropic', 'api_key' => 'sk-ant-key-123456'])->assertSessionHas('success');

    expect(AiProvider::count())->toBe(1);
});

it('switches a Cloud team to its own provider once its model answers, and back to Coresmith AI with the switch', function () {
    CloudBilling::enable();
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $provider = AiProvider::factory()->for($team)->create();
    CheckAgent::fake([['answer' => 'ok']]);

    $this->actingAs($team->owner)->put(route('settings.ai.update'), ['main_provider_id' => $provider->id, 'main_model' => 'claude-opus-5-5'])->assertSessionHas('success', 'Saved.');

    expect(OwnProviderFirst::chosen($team))->toBeTrue();

    $this->actingAs($team->owner)->put(route('settings.ai.update'), ['enabled' => false])->assertSessionHas('success', 'Saved.');

    expect(OwnProviderFirst::chosen($team))->toBeFalse();
});

it('tells a Cloud team where its answers come from', function (?AiStatus $coresmith, ?string $model, bool $own, string $description) {
    CloudBilling::enable();
    aiSettingsCoresmith($coresmith ?? AiStatus::on());
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();

    if ($model !== null) {
        $provider = AiProvider::factory()->openai()->for($team)->create();
        AiSetting::factory()->for($team)->create(['enabled' => $own, 'main_provider_id' => $provider->id, 'main_model' => $model]);
    }

    $this->actingAs($team->owner)->get(route('settings.ai'))
        ->assertInertia(fn($page) => $page->where('ai.source.description', $description)->where('ai.source.locked', false)->where('ai.source.upgrade', null));
})->with([
    'Coresmith AI, nothing connected' => [AiStatus::on()->withAllowance(12, 500, CarbonImmutable::parse('2027-01-01')), null, false, "Coresmith AI answers your team's questions, with 12 of 500 answers used this month. To use your own key instead, connect a provider and pick a main model below."],
    'Coresmith AI, a model ready' => [AiStatus::on()->withAllowance(12, 500, CarbonImmutable::parse('2027-01-01')), 'gpt-6.2-sol', false, "Coresmith AI answers your team's questions, with 12 of 500 answers used this month. Turn this on to use gpt-6.2-sol from your own provider instead."],
    'its own provider' => [null, 'gpt-6.2-sol', true, "Your own provider answers with gpt-6.2-sol. Coresmith AI isn't used, so these answers don't count toward your plan."],
    'answers used up' => [AiStatus::off(AiOffReason::AllowanceUsed)->withAllowance(500, 500, CarbonImmutable::parse('2027-01-01')), 'gpt-6.2-sol', false, 'Your team has used its 500 Coresmith AI answers for December. More arrive on 1 January. Turn this on to use gpt-6.2-sol from your own provider instead.'],
    'paused' => [AiStatus::off(AiOffReason::Paused), null, false, 'Coresmith AI is paused for this team. Contact support to turn it back on. To use your own key instead, connect a provider and pick a main model below.'],
    'not answering' => [AiStatus::off(AiOffReason::Unavailable), null, false, "Coresmith AI isn't answering right now. To use your own key instead, connect a provider and pick a main model below."],
]);

it('says when a Cloud team\'s own key was refused', function () {
    CloudBilling::enable();
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $provider = AiProvider::factory()->openai()->for($team)->create(['refused_at' => now()]);
    AiSetting::factory()->for($team)->create(['main_provider_id' => $provider->id, 'main_model' => 'gpt-6.2-sol']);

    $this->actingAs($team->owner)->get(route('settings.ai'))
        ->assertInertia(fn($page) => $page->where('ai.source.description', 'OpenAI refused the key. Replace it below, or turn this off to go back to Coresmith AI.'));
});

it('keeps AI help to Pro and Business on Cloud, with a way to switch for the owner', function () {
    CloudBilling::enable();
    $team = Team::factory()->subscribed(Plan::Starter)->owned()->create();
    $member = AiFixtures::member($team);

    $this->actingAs($team->owner)->get(route('settings.ai'))
        ->assertInertia(fn($page) => $page->where('ai.source.description', 'AI help is part of Pro and Business.')
            ->where('ai.source.locked', true)
            ->where('ai.source.upgrade', ['label' => 'Switch to Pro', 'href' => route('settings.billing', ['plan' => Plan::Pro->value])]));
    $this->actingAs($member)->get(route('settings.ai'))->assertInertia(fn($page) => $page->where('ai.source.upgrade', null));
});

it('asks a lapsed Cloud team to pick a plan', function () {
    CloudBilling::enable();
    $team = Team::factory()->trialEnded()->owned()->create();

    $this->actingAs($team->owner)->get(route('settings.ai'))
        ->assertInertia(fn($page) => $page->where('ai.source.description', 'Pick a plan to use AI help again.')->where('ai.source.locked', true));
});

it('leaves Coresmith AI out of a Cloud team\'s usage', function () {
    CloudBilling::enable();
    $team = AiFixtures::team();
    $provider = $team->aiProviders()->first();
    AiRequest::factory()->for($team)->create(['task' => AiTask::ExplainDeploy, 'status' => AiRequestStatus::Done, 'attempts' => [['ref' => 'coresmith-model', 'model' => 'claude-haiku-5-5', 'outcome' => 'answered', 'input' => 100, 'output' => 10]]]);
    AiRequest::factory()->for($team)->create(['task' => AiTask::ExplainDeploy, 'status' => AiRequestStatus::Done, 'attempts' => [['ref' => $provider->id, 'model' => 'claude-opus-5-5', 'outcome' => 'answered', 'input' => 4000, 'output' => 300]]]);

    $this->actingAs($team->owner)->get(route('settings.ai'))
        ->assertInertia(fn($page) => $page->where('ai.usage', [['model' => 'claude-opus-5-5', 'label' => 'Claude Opus 5.5', 'answers' => 1, 'input' => 4000, 'output' => 300]]));
});

it('has no Cloud card on self-hosted', function () {
    $team = AiFixtures::team();

    $this->actingAs($team->owner)->get(route('settings.ai'))->assertInertia(fn($page) => $page->where('ai.cloud', false)->where('ai.source', null));
});

it('lets an owner connect a provider after listing its models', function () {
    $team = Team::factory()->owned()->create();
    aiSettingsAnthropicModels();

    $this->actingAs($team->owner)
        ->post(route('settings.ai.providers.store'), ['type' => 'anthropic', 'api_key' => 'sk-ant-api03-abcdefghijklmnop'])
        ->assertRedirect()
        ->assertSessionHas('success', 'Connected. Found 2 models. Pick a main model below, then save.');

    expect(AiProvider::query()->where('team_id', $team->id)->sole())
        ->key_hint->toBe('mnop')
        ->models->toBe(['claude-haiku-5-5', 'claude-opus-5-5']);
});

it('shows a refused key under the key field', function () {
    $team = Team::factory()->owned()->create();
    Http::fake(['api.anthropic.com/*' => Http::response([], 401)]);

    $this->actingAs($team->owner)
        ->post(route('settings.ai.providers.store'), ['type' => 'anthropic', 'api_key' => 'sk-ant-wrong-123456'])
        ->assertSessionHasErrors(['api_key' => 'Anthropic refused this key. Copy it again from your Anthropic account.']);

    expect(AiProvider::count())->toBe(0);
});

it('refuses a metadata address for a server you run', function () {
    $team = Team::factory()->owned()->create();
    Http::fake();

    $this->actingAs($team->owner)
        ->post(route('settings.ai.providers.store'), ['type' => 'ollama', 'base_url' => 'http://169.254.169.254/latest'])
        ->assertSessionHasErrors(['base_url' => "That address belongs to your cloud provider's internal services. Use your model server's address."]);

    Http::assertNothingSent();
});

it('just says what it found once a main model is chosen', function () {
    $team = AiFixtures::team();
    Http::fake(['127.0.0.1:8000/v1/models' => Http::response(['data' => [['id' => 'qwen3.5-32b']]])]);

    $this->actingAs($team->owner)
        ->post(route('settings.ai.providers.store'), ['type' => 'openai_compatible', 'base_url' => 'http://127.0.0.1:8000/v1'])
        ->assertSessionHas('success', 'Connected. Found 1 model.');
});

it('connects each hosted provider once', function () {
    $team = AiFixtures::team();
    aiSettingsAnthropicModels();

    $this->actingAs($team->owner)
        ->post(route('settings.ai.providers.store'), ['type' => 'anthropic', 'api_key' => 'sk-ant-api03-another-one'])
        ->assertSessionHasErrors(['type' => 'Anthropic is already connected. Replace its key instead.']);
});

it('refuses an Admin, a Developer and a Deployer', function (TeamRole $role) {
    $team = AiFixtures::team();
    $provider = $team->aiProviders()->first();
    $member = AiFixtures::member($team, $role);
    aiSettingsAnthropicModels();

    $this->actingAs($member)->post(route('settings.ai.providers.store'), ['type' => 'openai', 'api_key' => 'sk-proj-123456789'])->assertForbidden();
    $this->actingAs($member)->put(route('settings.ai.providers.update', $provider), ['api_key' => 'sk-ant-new-123456789'])->assertForbidden();
    $this->actingAs($member)->delete(route('settings.ai.providers.destroy', $provider))->assertForbidden();
    $this->actingAs($member)->put(route('settings.ai.update'), ['enabled' => false])->assertForbidden();
})->with([TeamRole::Admin, TeamRole::Developer, TeamRole::Member]);

it('shows everyone else the settings read-only', function () {
    $team = AiFixtures::team();

    $this->actingAs(AiFixtures::member($team))
        ->get(route('settings.ai'))
        ->assertOk()
        ->assertInertia(fn($page) => $page->component('settings/Ai')->where('ai.can_manage', false)->where('ai.enabled', true)->has('ai.providers', 1));
});

it('never sends a key to the page', function () {
    $team = AiFixtures::team(provider: ['api_key' => 'sk-ant-api03-never-shown-4321']);

    $response = $this->actingAs($team->owner)->get(route('settings.ai'))->assertOk();

    expect($response->getContent())->not->toContain('sk-ant-api03-never-shown')
        ->and($response->getContent())->toContain('4321');
});

it('saves models only after each one answers a tiny prompt', function () {
    $team = AiFixtures::team();
    $provider = $team->aiProviders()->first();
    CheckAgent::fake(fn($prompt, $attachments, $provider, string $model) => $model === 'claude-x' ? throw ProviderOverloadedException::forProvider('anthropic') : ['answer' => 'ok']);

    $this->actingAs($team->owner)
        ->put(route('settings.ai.update'), ['main_provider_id' => $provider->id, 'main_model' => 'claude-x'])
        ->assertSessionHasErrors(['main_model' => "Anthropic didn't answer with claude-x: it was busy. Pick another model."]);

    expect($team->aiSetting->fresh()->main_model)->toBe('claude-opus-5-5');

    $this->actingAs($team->owner)
        ->put(route('settings.ai.update'), ['main_provider_id' => $provider->id, 'main_model' => 'claude-haiku-5-5', 'small_provider_id' => $provider->id, 'small_model' => 'claude-haiku-5-5'])
        ->assertSessionHas('success', 'Saved.');

    expect($team->aiSetting->fresh())->main_model->toBe('claude-haiku-5-5')->small_model->toBe('claude-haiku-5-5');
});

it('turns AI help on the first time models are saved, and off with the switch', function () {
    $team = Team::factory()->owned()->create();
    $provider = AiProvider::factory()->for($team)->create();
    CheckAgent::fake([['answer' => 'ok']]);

    $this->actingAs($team->owner)->put(route('settings.ai.update'), ['main_provider_id' => $provider->id, 'main_model' => 'claude-opus-5-5'])->assertSessionHas('success', 'Saved.');
    expect($team->aiSetting()->first()->enabled)->toBeTrue();

    $this->actingAs($team->owner)->put(route('settings.ai.update'), ['enabled' => false])->assertSessionHas('success', 'Saved.');
    expect($team->aiSetting()->first()->enabled)->toBeFalse();
});

it('only turns AI help on once there is a main model', function () {
    $team = Team::factory()->owned()->create();

    $this->actingAs($team->owner)
        ->put(route('settings.ai.update'), ['enabled' => true])
        ->assertSessionHasErrors(['enabled' => 'Connect a provider and pick a main model first.']);
});

it('turns AI help off when the main model\'s provider is removed', function () {
    $team = AiFixtures::team();
    $provider = $team->aiProviders()->first();

    $this->actingAs($team->owner)->delete(route('settings.ai.providers.destroy', $provider))->assertSessionHas('success', 'Removed. Revoke the key at Anthropic too.');

    expect($team->aiSetting->fresh())->enabled->toBeFalse()->main_provider_id->toBeNull()->main_model->toBeNull()
        ->and(AiProvider::withTrashed()->find($provider->id))->api_key->toBeNull()->trashed()->toBeTrue();
});

it('replaces a refused key and clears the refusal', function () {
    $team = AiFixtures::team(provider: ['refused_at' => now()]);
    $provider = $team->aiProviders()->first();
    aiSettingsAnthropicModels();

    $this->actingAs($team->owner)->put(route('settings.ai.providers.update', $provider), ['api_key' => 'sk-ant-api03-fresh-key-9876'])->assertSessionHas('success', 'Saved. Found 2 models.');

    expect($provider->fresh())->refused_at->toBeNull()->key_hint->toBe('9876');
});

it('writes an audit row for each change', function () {
    $team = Team::factory()->owned()->create();
    aiSettingsAnthropicModels();
    CheckAgent::fake([['answer' => 'ok']]);
    $this->actingAs($team->owner);

    $this->post(route('settings.ai.providers.store'), ['type' => 'anthropic', 'api_key' => 'sk-ant-api03-audit-123456']);
    $provider = AiProvider::query()->sole();
    $this->put(route('settings.ai.update'), ['main_provider_id' => $provider->id, 'main_model' => 'claude-opus-5-5']);
    $this->put(route('settings.ai.providers.update', $provider), ['api_key' => 'sk-ant-api03-audit-654321']);
    $this->delete(route('settings.ai.providers.destroy', $provider));

    $rows = Activity::query()->where('subject_type', $team->getMorphClass())->where('subject_id', $team->id)->orderBy('id')->get();

    expect($rows->pluck('description')->all())->toBe(['ai_provider_connected', 'ai_settings_changed', 'ai_provider_key_replaced', 'ai_provider_removed'])
        ->and($rows->toJson())->not->toContain('sk-ant-api03');
});

it('shows this month\'s answers and tokens per model', function () {
    $team = AiFixtures::team();
    $request = fn(array $attributes) => AiRequest::factory()->for($team)->create(['task' => AiTask::ExplainDeploy, ...$attributes]);
    $request(['status' => AiRequestStatus::Done, 'model_label' => 'Claude Opus 5.5', 'attempts' => [['model' => 'claude-opus-5-5', 'outcome' => 'answered', 'input' => 4000, 'output' => 300]]]);
    $request(['status' => AiRequestStatus::Done, 'model_label' => 'Claude Opus 5.5', 'attempts' => [['model' => 'claude-opus-5-5', 'outcome' => 'answered', 'input' => 6000, 'output' => 500]]]);
    $request(['status' => AiRequestStatus::Failed, 'attempts' => [['model' => 'claude-opus-5-5', 'outcome' => 'unchecked', 'input' => 1000, 'output' => 100]]]);
    $request(['status' => AiRequestStatus::Done, 'model_label' => 'Claude Opus 5.5', 'created_at' => now()->subMonths(2), 'attempts' => [['model' => 'claude-opus-5-5', 'outcome' => 'answered', 'input' => 99999, 'output' => 99999]]]);

    $this->actingAs($team->owner)
        ->get(route('settings.ai'))
        ->assertInertia(fn($page) => $page->where('ai.usage', [['model' => 'claude-opus-5-5', 'label' => 'Claude Opus 5.5', 'answers' => 2, 'input' => 11000, 'output' => 900]]));
});

it('names the small-jobs model too when a Cloud team uses its own provider', function () {
    CloudBilling::enable();
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $provider = AiProvider::factory()->openai()->for($team)->create();
    AiSetting::factory()->for($team)->create(['main_provider_id' => $provider->id, 'main_model' => 'gpt-6.2-sol', 'small_provider_id' => $provider->id, 'small_model' => 'gpt-6-luna']);

    $this->actingAs($team->owner)->get(route('settings.ai'))
        ->assertInertia(fn($page) => $page->where('ai.source.description', "Your own provider answers with gpt-6.2-sol, and gpt-6-luna for small jobs. Coresmith AI isn't used, so these answers don't count toward your plan."));
});

it('goes back to Coresmith AI on Cloud when the main model\'s provider is removed', function () {
    CloudBilling::enable();
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $provider = AiProvider::factory()->openai()->for($team)->create();
    AiSetting::factory()->for($team)->create(['main_provider_id' => $provider->id, 'main_model' => 'gpt-6.2-sol']);

    expect(OwnProviderFirst::chosen($team))->toBeTrue();

    $this->actingAs($team->owner)->delete(route('settings.ai.providers.destroy', $provider))->assertSessionHas('success');

    expect(OwnProviderFirst::chosen($team))->toBeFalse();
    $this->actingAs($team->owner)->get(route('settings.ai'))
        ->assertInertia(fn($page) => $page->where('ai.enabled', false)->where('ai.source.description', "Coresmith AI isn't answering right now. To use your own key instead, connect a provider and pick a main model below."));
});
