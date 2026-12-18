<?php

declare(strict_types=1);

use App\Enums\AiRequestStatus;
use App\Enums\AiTask;
use App\Enums\TeamRole;
use App\Jobs\ReadAppLogs;
use App\Jobs\RunAiTask;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\Deployment;
use App\Models\Server;
use App\Services\Ai\AiAgent;
use App\Services\Detection\DetectionStore;
use App\Services\Detection\RepositoryAccess;
use App\Services\Detection\RepositoryRead;
use App\Services\Logs\LogQuery;
use App\Services\Runtime\RepositoryFacts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\AiFixtures;
use Tests\Support\CloudBilling;

function aiEndpointsDeployUrl(Deployment $deployment): string
{
    return route('servers.applications.deployments.ai.store', [$deployment->application->server, $deployment->application, $deployment]);
}

function aiEndpointsDeployment(): Deployment
{
    return AiFixtures::failedDeployment(team: AiFixtures::team());
}

beforeEach(function () {
    Queue::fake();
    RateLimiter::clear('ai');
});

it('reuses a pending request with the same input', function () {
    $deployment = aiEndpointsDeployment();
    $this->actingAs($deployment->application->team->owner);

    $first = $this->postJson(aiEndpointsDeployUrl($deployment))->assertOk()->json('id');
    $second = $this->postJson(aiEndpointsDeployUrl($deployment))->assertOk()->json('id');

    expect($second)->toBe($first)->and(AiRequest::count())->toBe(1);
    Queue::assertPushedTimes(RunAiTask::class, 1);
    Queue::assertPushed(RunAiTask::class, fn(RunAiTask $job): bool => $job->queue === 'ai' && $job->aiRequestId === $first);
});

it('returns the saved answer without a new call', function () {
    $deployment = aiEndpointsDeployment();
    $this->actingAs($deployment->application->team->owner);
    $id = $this->postJson(aiEndpointsDeployUrl($deployment))->json('id');
    AiRequest::query()->whereKey($id)->update(['status' => 'done', 'answer' => json_encode(['cause' => 'Chart.vue is chart.vue.', 'steps' => ['Rename it.'], 'evidence' => [], 'confidence' => 'medium', 'setting' => 'runtime']), 'model_label' => 'Claude Opus 5.5']);

    $this->postJson(aiEndpointsDeployUrl($deployment))
        ->assertOk()
        ->assertJson(['id' => $id, 'status' => 'done', 'model' => 'Claude Opus 5.5', 'answer' => ['cause' => 'Chart.vue is chart.vue.', 'setting' => ['key' => 'runtime', 'label' => 'Open Runtime']]]);

    Queue::assertPushedTimes(RunAiTask::class, 1);
});

it('asks again when told to, avoiding the last model', function () {
    $deployment = aiEndpointsDeployment();
    $this->actingAs($deployment->application->team->owner);
    $id = $this->postJson(aiEndpointsDeployUrl($deployment))->json('id');
    AiRequest::query()->whereKey($id)->update(['status' => 'done', 'attempts' => json_encode([['ref' => 'ref-first', 'outcome' => 'answered']])]);

    $again = $this->postJson(aiEndpointsDeployUrl($deployment), ['again' => true])->assertOk()->json('id');

    expect($again)->not->toBe($id)
        ->and(AiRequest::query()->find($again)->input['avoid'])->toBe(['ref-first']);
});

it('polls a request and rates it once', function () {
    $deployment = aiEndpointsDeployment();
    $this->actingAs($deployment->application->team->owner);
    $id = $this->postJson(aiEndpointsDeployUrl($deployment))->json('id');

    $this->getJson(route('ai.show', $id))->assertOk()->assertJson(['id' => $id, 'status' => 'pending', 'answer' => null]);
    $this->putJson(route('ai.rating', $id), ['rating' => 'down'])->assertOk()->assertJson(['rating' => 'down']);
    $this->putJson(route('ai.rating', $id), ['rating' => 'up'])->assertOk()->assertJson(['rating' => 'down']);
    $this->putJson(route('ai.rating', $id), ['rating' => 'sideways'])->assertUnprocessable();

    expect(AiRequest::query()->find($id)->rating)->toBe('down');
});

it('another team\'s request is a 404', function () {
    $deployment = aiEndpointsDeployment();
    $request = AiFixtures::request($deployment, AiTask::ExplainDeploy, team: $deployment->application->team);
    $stranger = AiFixtures::team()->owner;

    $this->actingAs($stranger)->getJson(route('ai.show', $request))->assertNotFound();
    $this->actingAs($stranger)->putJson(route('ai.rating', $request), ['rating' => 'up'])->assertNotFound();
    $this->actingAs($stranger)->postJson(aiEndpointsDeployUrl($deployment))->assertNotFound();
});

it('lets a Deployer ask about a failed deploy but not about cron or setup', function () {
    $deployment = aiEndpointsDeployment();
    $application = $deployment->application;
    $deployer = AiFixtures::member($application->team);

    $this->actingAs($deployer)->postJson(aiEndpointsDeployUrl($deployment))->assertOk();
    $this->actingAs($deployer)->postJson(route('servers.applications.cron-jobs.ai.store', [$application->server, $application]), ['words' => 'every day at noon'])->assertForbidden();
    $this->actingAs($deployer)->postJson(route('servers.applications.setup.ai.store', [$application->server, $application]), ['detection' => str_repeat('a', 32), 'fields' => ['framework']])->assertForbidden();
});

it('only explains a deploy that failed', function () {
    $deployment = aiEndpointsDeployment();
    $deployment->update(['status' => 'succeeded']);

    $this->actingAs($deployment->application->team->owner)->postJson(aiEndpointsDeployUrl($deployment))->assertUnprocessable();
});

it('says why when AI help is off', function () {
    $deployment = AiFixtures::failedDeployment();

    $this->actingAs($deployment->application->team->owner)
        ->postJson(aiEndpointsDeployUrl($deployment))
        ->assertOk()
        ->assertJson(['id' => null, 'status' => 'off', 'off' => ['on' => false, 'off' => 'not_set_up']]);

    expect(AiRequest::count())->toBe(0);
});

it('limits a person to 30 an hour', function () {
    $team = AiFixtures::team();
    $owner = $team->owner;
    $this->actingAs($owner);

    foreach (range(1, 30) as $ask) {
        $deployment = AiFixtures::failedDeployment(team: $team);
        $this->postJson(aiEndpointsDeployUrl($deployment))->assertOk();
    }

    $this->postJson(aiEndpointsDeployUrl(AiFixtures::failedDeployment(team: $team)))
        ->assertTooManyRequests()
        ->assertJson(['status' => 'failed', 'error' => "You've reached the limit on AI answers for now. Ask again later."]);
});

it('answers a cron request inline', function () {
    $team = AiFixtures::team(small: 'claude-haiku-5-5');
    $application = AiFixtures::application($team, server: ['meta' => ['timezone' => 'Africa/Lagos']]);
    AiAgent::fake([['expression' => '0 6 * * 1-5']]);

    $this->actingAs($team->owner)
        ->postJson(route('servers.applications.cron-jobs.ai.store', [$application->server, $application]), ['words' => 'every weekday at 6am'])
        ->assertOk()
        ->assertJson(['status' => 'done', 'model' => 'Claude Haiku 5.5', 'answer' => ['expression' => '0 6 * * 1-5', 'timezone' => 'Africa/Lagos']])
        ->assertJsonCount(3, 'answer.next');

    Queue::assertNothingPushed();
});

it('needs words to write a cron schedule', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);

    $this->actingAs($team->owner)
        ->postJson(route('servers.applications.cron-jobs.ai.store', [$application->server, $application]), ['words' => str_repeat('a', 201)])
        ->assertUnprocessable();
});

it('asks about the errors on the Logs page from the cached read', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    $at = now()->subMinutes(5)->timestamp;
    Cache::put(ReadAppLogs::cacheKey($application, new LogQuery('1h')), ['entries' => [
        ['id' => 'a', 'at' => $at, 'source' => 'framework', 'process' => null, 'level' => 'error', 'text' => 'Undefined variable $cart', 'more' => [], 'request' => null],
        ['id' => 'b', 'at' => $at + 60, 'source' => 'framework', 'process' => null, 'level' => 'error', 'text' => 'Undefined variable $cart', 'more' => [], 'request' => null],
    ], 'read_at' => now()->timestamp], 120);

    $response = $this->actingAs($team->owner)->postJson(route('servers.applications.logs.ai.store', [$application->server, $application]), ['window' => '1h'])->assertOk();

    expect(AiRequest::query()->find($response->json('id'))->input)->toMatchArray(['window' => '1h', 'from' => $at * 1000, 'to' => ($at + 60) * 1000]);
});

it('asks about errors whose lines carry no time, at the time the Logs page places them', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    $at = now()->subMinutes(5)->timestamp;
    Cache::put(ReadAppLogs::cacheKey($application, new LogQuery('1h')), ['entries' => [
        ['id' => 'a', 'at' => null, 'sort' => (float) $at, 'source' => 'process:web', 'process' => 'web', 'level' => 'error', 'text' => 'TypeError: cart is undefined', 'more' => [], 'request' => null],
    ], 'read_at' => now()->timestamp], 120);

    $response = $this->actingAs($team->owner)->postJson(route('servers.applications.logs.ai.store', [$application->server, $application]), ['window' => '1h'])->assertOk();

    expect(AiRequest::query()->find($response->json('id'))->input)->toMatchArray(['from' => $at * 1000, 'to' => $at * 1000]);
});

it('says when there are no errors on screen to explain', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);
    Cache::put(ReadAppLogs::cacheKey($application, new LogQuery('1h')), ['entries' => [], 'read_at' => now()->timestamp], 120);

    $this->actingAs($team->owner)
        ->postJson(route('servers.applications.logs.ai.store', [$application->server, $application]), ['window' => '1h'])
        ->assertUnprocessable()
        ->assertJson(['error' => 'There are no errors on screen to explain.']);
});

it('asks for setup suggestions from a detection read on Add an app', function () {
    $team = AiFixtures::team();
    $server = Server::factory()->for($team)->create();
    $files = ['package.json' => '{"name":"shop","dependencies":{"next":"15.0.0"}}'];
    $id = app(DetectionStore::class)->put($team->owner, $server, RepositoryAccess::public('https://github.com/acme/shop'), 'main', '/', new RepositoryRead(new RepositoryFacts($files, [], [], array_keys($files), [], true)));

    $response = $this->actingAs($team->owner)->postJson(route('servers.repository-stack.ai.store', $server), ['detection' => $id, 'fields' => ['framework']])->assertOk();

    expect(AiRequest::query()->find($response->json('id')))
        ->task->toBe(AiTask::SuggestSetup)
        ->subject_id->toBe($server->id)
        ->user_id->toBe($team->owner->id);
});

it('shows a person only their own setup suggestions', function () {
    $team = AiFixtures::team();
    $server = Server::factory()->for($team)->create();
    $request = AiFixtures::request($server, AiTask::SuggestSetup, ['detection' => str_repeat('a', 32), 'fields' => ['framework']], $team);
    $request->update(['user_id' => $team->owner->id]);

    $this->actingAs(AiFixtures::member($team, TeamRole::Admin))->getJson(route('ai.show', $request))->assertNotFound();
    $this->actingAs($team->owner)->getJson(route('ai.show', $request))->assertOk();
});

it('gives the key-refused line to owners and the ask-an-owner line to everyone else', function () {
    $deployment = aiEndpointsDeployment();
    $team = $deployment->application->team;
    $request = AiFixtures::request($deployment, AiTask::ExplainDeploy, team: $team);
    $request->update(['status' => AiRequestStatus::Failed, 'error' => 'key_refused', 'attempts' => [['provider' => 'Anthropic', 'outcome' => 'key_refused']]]);

    $this->actingAs($team->owner)->getJson(route('ai.show', $request))->assertJson(['error' => 'Anthropic refused the key. Replace it in Settings › AI.']);
    $this->actingAs(AiFixtures::member($team, TeamRole::Admin))->getJson(route('ai.show', $request))->assertJson(['error' => 'Anthropic refused the key. Ask an owner to replace it in Settings › AI.']);
});

it('blames the team\'s key on Cloud only when the refused key was the team\'s own', function () {
    CloudBilling::enable();
    $deployment = aiEndpointsDeployment();
    $team = $deployment->application->team;
    $provider = AiProvider::factory()->openai()->for($team)->create();
    $request = AiFixtures::request($deployment, AiTask::ExplainDeploy, team: $team);
    $request->update(['status' => AiRequestStatus::Failed, 'error' => 'key_refused', 'attempts' => [['provider' => 'Anthropic', 'outcome' => 'key_refused', 'ref' => 'coresmith-model']]]);

    $this->actingAs($team->owner)->getJson(route('ai.show', $request))->assertJson(['error' => "AI couldn't answer this time. Ask again in a minute."]);

    $request->update(['attempts' => [['provider' => 'OpenAI', 'outcome' => 'key_refused', 'ref' => $provider->id]]]);

    $this->actingAs($team->owner)->getJson(route('ai.show', $request))->assertJson(['error' => 'OpenAI refused the key. Replace it in Settings › AI.']);
});
