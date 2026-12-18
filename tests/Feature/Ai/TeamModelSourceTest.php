<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\AiTask;
use App\Enums\Plan;
use App\Models\AiSetting;
use App\Models\Subscription;
use App\Models\Team;
use App\Services\Ai\ModelSource;
use Tests\Support\AiFixtures;
use Tests\Support\CloudBilling;

it('answers from a provider a Cloud team saved only within its plan', function () {
    CloudBilling::enable();
    $lapsed = AiFixtures::team('anthropic', 'claude-opus-5-5');
    $pro = AiFixtures::team('anthropic', 'claude-opus-5-5');
    Subscription::factory()->for($pro, 'owner')->plan(Plan::Pro)->create();

    expect(app(ModelSource::class)->status($lapsed)->off)->toBe(AiOffReason::ReadOnly)
        ->and(app(ModelSource::class)->choose($lapsed, AiTask::ExplainDeploy, 1000))->toBe([])
        ->and(app(ModelSource::class)->status($pro)->isOn())->toBeTrue()
        ->and(app(ModelSource::class)->choose($pro, AiTask::ExplainDeploy, 1000)[0]->model)->toBe('claude-opus-5-5');
});

it('is on for a self-hosted team with a model', function () {
    $status = app(ModelSource::class)->status(AiFixtures::team());

    expect($status->isOn())->toBeTrue()
        ->and($status->toArray())->toBe(['on' => true, 'off' => null, 'provider' => null, 'used' => null, 'limit' => null, 'resets_at' => null]);
});

it('gives standard tasks the main model and small tasks the small-jobs model', function () {
    $team = AiFixtures::team('anthropic', 'claude-opus-5-5', small: 'claude-haiku-5-5');

    expect(app(ModelSource::class)->choose($team, AiTask::ExplainDeploy, 1000)[0]->model)->toBe('claude-opus-5-5')
        ->and(app(ModelSource::class)->choose($team, AiTask::WriteCron, 50)[0]->model)->toBe('claude-haiku-5-5');
});

it('falls back to the main model when no small-jobs model is set', function () {
    $choices = app(ModelSource::class)->choose(AiFixtures::team('anthropic', 'claude-opus-5-5'), AiTask::WriteCron, 50);

    expect($choices)->toHaveCount(1)
        ->and($choices[0]->model)->toBe('claude-opus-5-5')
        ->and($choices[0]->label)->toBe('Claude Opus 5.5')
        ->and($choices[0]->driver)->toBe('anthropic');
});

it('names the model the way its provider lists it when it has no display name', function () {
    expect(app(ModelSource::class)->choose(AiFixtures::team('openai', 'gpt-6.2-sol'), AiTask::ExplainDeploy, 1000)[0]->label)->toBe('gpt-6.2-sol');
});

it('is off when nothing is set up, when an owner turned it off, and when the key was refused', function () {
    $source = app(ModelSource::class);
    $refused = AiFixtures::team(provider: ['refused_at' => now()]);

    expect($source->status(Team::factory()->create())->off)->toBe(AiOffReason::NotSetUp)
        ->and($source->status(tap(Team::factory()->create(), fn(Team $team) => AiSetting::factory()->for($team)->create()))->off)->toBe(AiOffReason::NotSetUp)
        ->and($source->status(AiFixtures::team(enabled: false))->off)->toBe(AiOffReason::TurnedOff)
        ->and($source->status($refused)->off)->toBe(AiOffReason::KeyRefused)
        ->and($source->status($refused)->provider)->toBe('Anthropic')
        ->and($source->choose($refused, AiTask::ExplainDeploy, 1000))->toBe([]);
});

it('is not set up once the main model\'s provider is removed', function () {
    $team = AiFixtures::team();
    $team->aiProviders()->first()->delete();

    expect(app(ModelSource::class)->status($team->fresh())->off)->toBe(AiOffReason::NotSetUp);
});

it('sends store false to OpenAI and the address to a server you run', function () {
    $team = AiFixtures::team('openai', 'gpt-6.2-sol');
    $openai = app(ModelSource::class)->choose($team, AiTask::ExplainDeploy, 1000)[0];
    $ollama = app(ModelSource::class)->choose(AiFixtures::team('ollama', 'qwen3.5:4b'), AiTask::ExplainDeploy, 1000)[0];

    expect($openai->providerConfig())->toMatchArray(['driver' => 'openai', 'store' => false])
        ->and($openai->providerConfig()['key'])->toBe($team->aiProviders()->first()->api_key)
        ->and($ollama->providerConfig())->toMatchArray(['driver' => 'ollama', 'url' => 'http://10.0.0.12:11434'])
        ->and($ollama->providerConfig())->not->toHaveKey('store')
        ->and($ollama->providerConfig())->not->toHaveKey('key');
});
