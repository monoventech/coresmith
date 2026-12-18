<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Enums\Plan;
use App\Events\AiRequestFinished;
use App\Jobs\RunAiTask;
use App\Models\AiRequest;
use App\Models\Subscription;
use App\Models\Team;
use App\Services\Ai\AiAgent;
use App\Services\Ai\AiStatus;
use App\Services\Ai\AskAi;
use App\Services\Ai\ModelChoice;
use App\Services\Ai\ModelSource;
use App\Services\Ai\PinnedRequests;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Laravel\Ai\Responses\StructuredTextResponse;
use Tests\Support\AiFixtures;
use Tests\Support\CloudBilling;
use Tests\Support\FakeModelSource;

function askAiAnswer(array $overrides = []): array
{
    return [
        'cause' => 'resources/js/app.js imports ./components/Chart.vue, but the file is chart.vue.',
        'steps' => ['Rename the file to Chart.vue with `git mv`.', 'Push, and Coresmith deploys again.'],
        'evidence' => [['line' => 11, 'text' => 'Could not resolve "./components/Chart.vue"']],
        'confidence' => 'high',
        'setting' => 'none',
        ...$overrides,
    ];
}

function askAiRequest(?Team $team = null): AiRequest
{
    $deployment = AiFixtures::failedDeployment(team: $team);

    return AiFixtures::request($deployment, AiTask::ExplainDeploy, team: $deployment->application->team);
}

it('saves the checked answer, the model label and the usage', function () {
    $request = askAiRequest(AiFixtures::team(small: 'claude-haiku-5-5'));
    AiAgent::fake(fn() => new StructuredTextResponse(askAiAnswer(), json_encode(askAiAnswer()), new TextUsage(4000, 300, cacheReadInputTokens: 120, reasoningTokens: 40), new Meta('anthropic', 'claude-opus-5-5')));

    app(AskAi::class)->run($request);
    $request->refresh();

    expect($request->status)->toBe(AiRequestStatus::Done)
        ->and($request->answer['cause'])->toContain('Chart.vue')
        ->and($request->answer['evidence'][0]['line'])->toBe(11)
        ->and($request->model_label)->toBe('Claude Opus 5.5')
        ->and($request->attempts)->toHaveCount(1)
        ->and($request->attempts[0])->toMatchArray(['driver' => 'anthropic', 'provider' => 'Anthropic', 'model' => 'claude-opus-5-5', 'outcome' => 'answered', 'input' => 4000, 'output' => 300, 'cache_read' => 120, 'reasoning' => 40])
        ->and($request->attempts[0]['ms'])->toBeInt();
});

it('moves to the next choice on a failoverable error and records both attempts', function () {
    app()->instance(ModelSource::class, FakeModelSource::with('first', 'second'));
    AiAgent::fake(fn($prompt, $attachments, $provider, string $model) => $model === 'first' ? throw ProviderOverloadedException::forProvider('anthropic') : askAiAnswer());

    $request = askAiRequest();
    app(AskAi::class)->run($request);
    $request->refresh();

    expect($request->status)->toBe(AiRequestStatus::Done)
        ->and($request->model_label)->toBe('Second')
        ->and(collect($request->attempts)->pluck('outcome')->all())->toBe(['busy', 'answered'])
        ->and(collect($request->attempts)->pluck('ref')->all())->toBe(['ref-first', 'ref-second']);
});

it('moves on when the answer fails the task check', function () {
    app()->instance(ModelSource::class, FakeModelSource::with('first', 'second'));
    AiAgent::fake(fn($prompt, $attachments, $provider, string $model) => $model === 'first' ? askAiAnswer(['setting' => 'billing']) : askAiAnswer());

    $request = askAiRequest();
    app(AskAi::class)->run($request);

    expect(collect($request->fresh()->attempts)->pluck('outcome')->all())->toBe(['unchecked', 'answered']);
});

it('says the provider is busy when every choice is overloaded', function () {
    app()->instance(ModelSource::class, FakeModelSource::with('first'));
    AiAgent::fake(fn() => throw ProviderOverloadedException::forProvider('anthropic'));

    $request = askAiRequest();
    app(AskAi::class)->run($request);

    expect($request->fresh())->status->toBe(AiRequestStatus::Failed)->error->toBe('busy');
});

it('fails when the answer is empty', function () {
    app()->instance(ModelSource::class, FakeModelSource::with('first'));
    AiAgent::fake(fn() => new StructuredTextResponse([], '', new TextUsage(10, 0), new Meta('anthropic', 'first')));

    $request = askAiRequest();
    app(AskAi::class)->run($request);

    expect($request->fresh())->status->toBe(AiRequestStatus::Failed)->error->toBe('failed');
});

it('a refused key marks the provider and stops later requests', function () {
    $team = AiFixtures::team();
    $provider = $team->aiProviders()->first();
    AiAgent::fake(fn() => throw new InvalidApiKeyException('anthropic', new Response(new Psr7Response(401, [], '{"error":{"type":"authentication_error"}}'))));

    $request = askAiRequest($team);
    app(AskAi::class)->run($request);

    expect($request->fresh())->status->toBe(AiRequestStatus::Failed)->error->toBe('key_refused')
        ->and($request->fresh()->attempts[0]['provider'])->toBe('Anthropic')
        ->and($provider->fresh()->refused_at)->not->toBeNull()
        ->and(app(ModelSource::class)->status($team)->off)->toBe(AiOffReason::KeyRefused);
});

it('says why when no model may answer', function () {
    $request = askAiRequest(AiFixtures::team(enabled: false));

    app(AskAi::class)->run($request);

    expect($request->fresh())->status->toBe(AiRequestStatus::Failed)->error->toBe('turned_off');
});

it('fails gracefully when the provider was removed while the request waited', function () {
    $team = AiFixtures::team();
    $request = askAiRequest($team);
    $team->aiProviders()->first()->delete();

    app(AskAi::class)->run($request);

    expect($request->fresh())->status->toBe(AiRequestStatus::Failed)->error->toBe('not_set_up');
});

it('fails gracefully when the deployment is gone', function () {
    $request = askAiRequest(AiFixtures::team());
    $request->subject->delete();

    app(AskAi::class)->run($request->fresh());

    expect($request->fresh())->status->toBe(AiRequestStatus::Failed)->error->toBe('subject_gone');
});

it('fires AiRequestFinished once', function () {
    Event::fake([AiRequestFinished::class]);
    AiAgent::fake([askAiAnswer()]);
    $request = askAiRequest(AiFixtures::team());

    app(AskAi::class)->run($request);
    app(AskAi::class)->run($request->fresh());

    Event::assertDispatchedTimes(AiRequestFinished::class, 1);
});

it('keeps keys out of the job payload', function () {
    $request = askAiRequest(AiFixtures::team(provider: ['api_key' => 'sk-ant-never-in-a-payload-1234']));

    expect(serialize(new RunAiTask($request->id)))->not->toContain('sk-ant-never-in-a-payload-1234')
        ->and((new RunAiTask($request->id))->queue)->toBe('ai');
});

it('runs the request when the job runs', function () {
    AiAgent::fake([askAiAnswer()]);
    $request = askAiRequest(AiFixtures::team());

    (new RunAiTask($request->id))->handle(app(AskAi::class));

    expect($request->fresh()->status)->toBe(AiRequestStatus::Done);
});

it('marks a request that the worker gave up on as failed', function () {
    $request = askAiRequest(AiFixtures::team());

    (new RunAiTask($request->id))->failed(new RuntimeException('timed out'));

    expect($request->fresh())->status->toBe(AiRequestStatus::Failed)->error->toBe('failed');
});

it('counts an answer the provider filtered as a refusal', function () {
    $step = fn(FinishReason $reason): Step => new Step('', [], [], $reason, new TextUsage, new Meta('anthropic', 'm'), '', []);
    $response = fn(FinishReason $reason) => (new StructuredAgentResponse('id', [], '', new TextUsage, new Meta('anthropic', 'm')))->withSteps(collect([$step($reason)]));

    expect(AskAi::refusal($response(FinishReason::ContentFilter)))->toBeTrue()
        ->and(AskAi::refusal($response(FinishReason::Stop)))->toBeFalse();
});

it('pins requests to a server you run only while its call lasts', function () {
    $inside = PinnedRequests::during('http://10.0.0.12:11434', fn(): array => PinnedRequests::options());

    expect($inside)->toBe(['allow_redirects' => false])
        ->and(PinnedRequests::options())->toBe([])
        ->and(fn() => PinnedRequests::during('http://10.0.0.12:11434', fn() => throw new RuntimeException('call failed')))->toThrow(RuntimeException::class)
        ->and(PinnedRequests::options())->toBe([])
        ->and(Http::globalOptions(fn(): array => PinnedRequests::options()))->not->toBeNull();
});

it('stops at a Cloud team\'s refused key and never asks Coresmith AI', function () {
    CloudBilling::enable();
    $coresmith = new class implements ModelSource
    {
        public int $asked = 0;

        public function status(Team $team): AiStatus
        {
            $this->asked++;

            return AiStatus::on();
        }

        public function choose(Team $team, AiTask $task, int $inputTokens, array $avoid = []): array
        {
            $this->asked++;

            return [];
        }

        public function refused(ModelChoice $choice): void
        {
            $this->asked++;
        }
    };
    app()->bind(ModelSource::class, fn() => $coresmith);
    $team = AiFixtures::team();
    Subscription::factory()->for($team, 'owner')->plan(Plan::Pro)->create();
    $provider = $team->aiProviders()->first();
    AiAgent::fake(fn() => throw new InvalidApiKeyException('anthropic', new Response(new Psr7Response(401, [], '{"error":{"type":"authentication_error"}}'))));

    $request = askAiRequest($team);
    app(AskAi::class)->run($request);

    expect($request->fresh())->status->toBe(AiRequestStatus::Failed)->error->toBe('key_refused')
        ->and($provider->fresh()->refused_at)->not->toBeNull()
        ->and(app(ModelSource::class)->status($team)->off)->toBe(AiOffReason::KeyRefused)
        ->and($coresmith->asked)->toBe(0);
});
