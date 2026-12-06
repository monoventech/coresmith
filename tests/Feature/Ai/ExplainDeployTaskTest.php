<?php

declare(strict_types=1);

use App\Enums\AiTask;
use App\Services\Ai\Brief;
use App\Services\Ai\BriefScrubber;
use App\Services\Ai\Tasks\ExplainDeployTask;
use Tests\Support\AiFixtures;

function explainDeployBrief(array $env = [], ?array $log = null): Brief
{
    $deployment = AiFixtures::failedDeployment($env, $log);

    return app(ExplainDeployTask::class)->brief(AiFixtures::request($deployment, AiTask::ExplainDeploy, team: $deployment->application->team));
}

it('sends variable names but never their values', function () {
    $brief = explainDeployBrief(['STRIPE_SECRET' => 'sk_live_abcdefghijklmnop', 'APP_NAME' => 'shop'], [...AiFixtures::DEPLOY_LOG, 'key was sk_live_abcdefghijklmnop']);

    expect($brief->text)->toContain('STRIPE_SECRET')->toContain('APP_NAME')->not->toContain('sk_live_abcdefghijklmnop');
});

it('removes a short secret value the deploy log keeps', function () {
    $brief = explainDeployBrief(['DB_PASSWORD' => 'hunter2'], ['[09:15:00] migrate: running migrations', 'Access denied for user shop using password hunter2', '[09:15:02] deploy failed: Run migrations failed']);

    expect($brief->text)->not->toContain('hunter2')->toContain('[REDACTED:DB_PASSWORD]');
});

it('puts the failed step first and keeps line numbers', function () {
    $log = [...array_fill(0, 80, 'compiling module'), ...AiFixtures::DEPLOY_LOG];
    $brief = explainDeployBrief(log: $log);

    expect($brief->text)->toContain('91 | Could not resolve "./components/Chart.vue" from "resources/js/app.js"')
        ->and(strpos($brief->text, '86 | [09:15:40] build: building the release'))->toBeLessThan(strpos($brief->text, '1 | compiling module'))
        ->and($brief->lines[91])->toBe('Could not resolve "./components/Chart.vue" from "resources/js/app.js"');
});

it('keeps at most 600 lines and says how many were left out', function () {
    $log = array_map(fn(int $line): string => "line {$line} of the build", range(1, 1212));
    $brief = explainDeployBrief(log: $log);

    expect($brief->text)->toContain('[612 earlier lines left out]')
        ->toContain('1212 | line 1212 of the build')
        ->not->toContain('612 | line 612 of the build')
        ->and(count($brief->lines))->toBe(600);
});

it('keeps the log under 48 KB', function () {
    $brief = explainDeployBrief(log: array_map(fn(int $line): string => str_repeat('x', 150) . " {$line}", range(1, 600)));

    expect(strlen($brief->text))->toBeLessThan(52_000)
        ->and(array_sum(array_map('strlen', $brief->lines)))->toBeLessThanOrEqual(49_152);
});

it('cuts one huge line and says so', function () {
    $brief = explainDeployBrief(log: ['[09:15:40] build: building the release', str_repeat('minified();', 300_000), '[09:15:52] deploy failed: Build assets failed']);

    expect(strlen($brief->text))->toBeLessThan(52_000)
        ->and($brief->text)->toContain('[line cut]');
});

it('takes terminal codes out of the deploy log', function () {
    $brief = explainDeployBrief(log: ['[09:15:40] build: building the release', "colour \e[31mred\e[0m output", '[09:15:52] deploy failed: Build assets failed']);

    expect($brief->text)->toContain('colour red output')->not->toContain("\e[");
});

it('scrubs invalid bytes from every line it sends', function () {
    $lines = (new BriefScrubber(null))->lines([1 => "broken \xC3\x28 bytes", 2 => str_repeat("\xFF", 3000)]);

    expect(mb_check_encoding(implode("\n", $lines), 'UTF-8'))->toBeTrue()
        ->and($lines[1])->toStartWith('broken ')
        ->and($lines[2])->toEndWith('[line cut]');
});

it('measures the brief for routing', function () {
    $brief = explainDeployBrief();

    expect($brief->inputHash)->toBe(hash('sha256', $brief->text))
        ->and($brief->inputTokens)->toBe((int) ceil(strlen($brief->text) / 3.5));
});

it('drops evidence that is not in the excerpt and lowers high confidence', function () {
    $brief = explainDeployBrief();

    $answer = app(ExplainDeployTask::class)->check([
        'cause' => 'The import names Chart.vue but the file is chart.vue.',
        'steps' => ['Rename the file with `git mv`.'],
        'evidence' => [['line' => 4, 'text' => 'Could not resolve "./components/Chart.vue"']],
        'confidence' => 'high',
        'setting' => 'none',
    ], $brief);

    expect($answer['evidence'])->toBe([])->and($answer['confidence'])->toBe('medium');
});

it('matches evidence despite trailing spaces and shows the line as logged', function () {
    $brief = explainDeployBrief();

    $answer = app(ExplainDeployTask::class)->check([
        'cause' => 'The import names Chart.vue but the file is chart.vue.',
        'steps' => ['Rename the file.'],
        'evidence' => [['line' => 11, 'text' => 'Could not resolve "./components/Chart.vue"   ']],
        'confidence' => 'high',
        'setting' => 'none',
    ], $brief);

    expect($answer['evidence'])->toBe([['line' => 11, 'text' => 'Could not resolve "./components/Chart.vue" from "resources/js/app.js"']])
        ->and($answer['confidence'])->toBe('high');
});

it('accepts only settings from the fixed list', function () {
    $brief = explainDeployBrief();
    $answer = fn(string $setting): array => ['cause' => 'It failed.', 'steps' => ['Fix it.'], 'evidence' => [], 'confidence' => 'low', 'setting' => $setting];

    expect(app(ExplainDeployTask::class)->check($answer('billing'), $brief))->toBeNull()
        ->and(app(ExplainDeployTask::class)->check($answer('runtime'), $brief)['setting'])->toBe('runtime');
});

it('keeps at most five steps of 300 characters', function () {
    $answer = app(ExplainDeployTask::class)->check([
        'cause' => 'It failed.',
        'steps' => [...array_fill(0, 6, 'Do this.'), str_repeat('a', 400)],
        'evidence' => [],
        'confidence' => 'low',
        'setting' => 'none',
    ], explainDeployBrief());

    expect($answer['steps'])->toHaveCount(5);
});

it("sends a script of the app's own with what Coresmith's checks found in it", function () {
    $deployment = AiFixtures::failedDeployment();
    $deployment->application->forceFill(['custom_blueprint' => "npm ci\nsudo npm run build\n"])->save();

    $brief = app(ExplainDeployTask::class)->brief(AiFixtures::request($deployment, AiTask::ExplainDeploy, team: $deployment->application->team));

    expect($brief->text)
        ->toContain("Custom deploy script:\nnpm ci\nsudo npm run build")
        ->toContain("Coresmith's checks on that script:\n- line 2, problem: Deploy scripts run as the app's own user and can't use sudo.");
});

it('adds no checks line when the script of its own has nothing to change', function () {
    $deployment = AiFixtures::failedDeployment();
    $deployment->application->forceFill(['custom_blueprint' => "npm ci\nnpm run build\n"])->save();

    $brief = app(ExplainDeployTask::class)->brief(AiFixtures::request($deployment, AiTask::ExplainDeploy, team: $deployment->application->team));

    expect($brief->text)->toContain("Custom deploy script:\nnpm ci\nnpm run build")->not->toContain("Coresmith's checks");
});
