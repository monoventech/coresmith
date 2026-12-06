<?php

declare(strict_types=1);

use App\Enums\AiTask;
use App\Models\AiRequest;
use App\Services\Ai\Brief;
use App\Services\Ai\Tasks\ReviewDeployScriptTask;
use App\Services\Deployment\DeployScriptChecks;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AiFixtures;

function reviewDeployScriptBrief(string $original, bool $whole = true): Brief
{
    return new Brief('x', context: ['original' => $original, 'whole' => $whole, 'findings' => app(DeployScriptChecks::class)->check($original)]);
}

it('sends the numbered script, how Coresmith runs it and what its checks found', function () {
    $application = AiFixtures::application(env: ['APP_NAME' => 'Shop']);
    $script = "composer install --no-dev\nsudo php artisan migrate --force\n";

    $brief = app(ReviewDeployScriptTask::class)->brief(AiFixtures::request($application, AiTask::ReviewDeployScript, ['script' => $script]));

    expect($brief->text)
        ->toContain("1: composer install --no-dev\n2: sudo php artisan migrate --force")
        ->toContain("as the app's own user with no way to gain root")
        ->toContain("- line 2, problem: Deploy scripts run as the app's own user and can't use sudo.")
        ->toContain('values are never sent): APP_NAME')
        ->and($brief->context['whole'])->toBeTrue()
        ->and($brief->context['original'])->toBe($script);
});

it('marks a brief whose script lost a secret value to the scrubber', function () {
    $application = AiFixtures::application(env: ['NPM_TOKEN' => 'npm_9f8e7d6c5b4a39281706']);

    $brief = app(ReviewDeployScriptTask::class)->brief(AiFixtures::request($application, AiTask::ReviewDeployScript, ['script' => "echo npm_9f8e7d6c5b4a39281706 > .npmrc\nnpm ci\n"]));

    expect($brief->text)->not->toContain('npm_9f8e7d6c5b4a39281706')
        ->and($brief->context['whole'])->toBeFalse();
});

it('offers the improved script with its summary and changes', function () {
    $answer = app(ReviewDeployScriptTask::class)->check([
        'summary' => 'Installs exactly what the lock file lists.',
        'changes' => [['line' => 1, 'why' => 'Use `npm ci` so the lock file decides.'], ['line' => 'two', 'why' => 'dropped'], ['line' => 2, 'why' => '  ']],
        'script' => "npm ci\nnpm run build",
    ], reviewDeployScriptBrief("npm install\nnpm run build\n"));

    expect($answer)->toBe([
        'summary' => 'Installs exactly what the lock file lists.',
        'changes' => [['line' => 1, 'why' => 'Use `npm ci` so the lock file decides.']],
        'script' => "npm ci\nnpm run build\n",
        'same' => false,
        'held' => null,
    ]);
});

it('says when the script needs no change', function () {
    $answer = app(ReviewDeployScriptTask::class)->check(['summary' => 'Nothing to change.', 'changes' => [], 'script' => "npm ci\n"], reviewDeployScriptBrief("npm ci\n"));

    expect($answer)->toMatchArray(['script' => null, 'same' => true, 'held' => null]);
});

it('holds back a script that adds a problem the original did not have', function () {
    $answer = app(ReviewDeployScriptTask::class)->check([
        'summary' => 'Restarts the workers.',
        'changes' => [['line' => 0, 'why' => 'Restart the workers.']],
        'script' => "npm ci\nsudo systemctl restart shop-worker\n",
    ], reviewDeployScriptBrief("npm ci\n"));

    expect($answer['script'])->toBeNull()
        ->and($answer['summary'])->toBe('Restarts the workers.')
        ->and($answer['held'])->toBe("Coresmith held back the script because it added a problem on line 2: Deploy scripts run as the app's own user and can't use sudo. Remove it, and do anything that needs root on the server yourself.");
});

it('keeps a problem the original already had', function () {
    $answer = app(ReviewDeployScriptTask::class)->check([
        'summary' => 'Adds --no-dev.',
        'changes' => [['line' => 1, 'why' => 'Leave out development packages.']],
        'script' => "composer install --no-dev\nsudo chown -R app storage\n",
    ], reviewDeployScriptBrief("composer install\nsudo chown -R app storage\n"));

    expect($answer['script'])->toBe("composer install --no-dev\nsudo chown -R app storage\n")
        ->and($answer['held'])->toBeNull();
});

it('holds back a script written from a copy with secrets hidden', function () {
    $answer = app(ReviewDeployScriptTask::class)->check(['summary' => 'Uses npm ci.', 'changes' => [], 'script' => "echo [hidden] > .npmrc\nnpm ci\n"], reviewDeployScriptBrief("echo secret > .npmrc\nnpm install\n", whole: false));

    expect($answer['script'])->toBeNull()
        ->and($answer['held'])->toBe('Coresmith held back the script because it sent yours with secret values hidden or cut short, so a copy of it would be wrong.');
});

it('turns away an answer without a summary or a script, or one past the limit', function (array $answer) {
    expect(app(ReviewDeployScriptTask::class)->check($answer, reviewDeployScriptBrief("npm ci\n")))->toBeNull();
})->with([
    'no summary' => [['summary' => ' ', 'changes' => [], 'script' => "npm ci\n"]],
    'no script' => [['summary' => 'Fine.', 'changes' => [], 'script' => '']],
    'too long' => [['summary' => 'Long.', 'changes' => [], 'script' => str_repeat('a', 10001)]],
]);

it('queues a review of the draft from the deploy script dialog', function () {
    Queue::fake();
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);

    $response = $this->actingAs($team->owner)
        ->postJson(route('servers.applications.deploy-script.ai.store', [$application->server, $application]), ['script' => "npm install\r\n"])
        ->assertOk()
        ->assertJson(['status' => 'pending']);

    $request = AiRequest::query()->findOrFail($response->json('id'));

    expect($request->task)->toBe(AiTask::ReviewDeployScript)
        ->and($request->input)->toBe(['script' => "npm install\n"]);
});

it('asks for a script before asking AI', function () {
    $team = AiFixtures::team();
    $application = AiFixtures::application($team);

    $this->actingAs($team->owner)
        ->postJson(route('servers.applications.deploy-script.ai.store', [$application->server, $application]), ['script' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['script' => 'Write a script first, then ask AI to improve it.']);
});

it('gives the deploy script dialog its AI address only while AI help is on', function (bool $enabled) {
    $team = AiFixtures::team(enabled: $enabled);
    $application = AiFixtures::application($team);

    $this->actingAs($team->owner)
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn($page) => $page->where('deploy_script.ai.href', $enabled ? route('servers.applications.deploy-script.ai.store', [$application->server, $application]) : null));
})->with(['on' => [true], 'off' => [false]]);
