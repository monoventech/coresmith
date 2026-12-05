<?php

declare(strict_types=1);

use App\Enums\AiTask;
use App\Jobs\ReadAppLogs;
use App\Models\Application;
use App\Services\Ai\LogGroups;
use App\Services\Ai\Tasks\ExplainErrorsTask;
use App\Services\Logs\LogQuery;
use Illuminate\Support\Facades\Cache;
use Tests\Support\AiFixtures;

function explainErrorsEntries(Application $application, array $entries, string $window = '1h'): void
{
    Cache::put(ReadAppLogs::cacheKey($application, new LogQuery($window)), ['entries' => $entries, 'read_at' => now()->timestamp], 120);
}

function explainErrorsEntry(float $at, string $text, string $level = 'error', string $source = 'framework'): array
{
    return ['id' => md5($at . $text), 'at' => $at, 'sort' => $at, 'source' => $source, 'process' => null, 'level' => $level, 'text' => $text, 'more' => [], 'request' => null];
}

it('groups errors by message with numbers and ids taken out', function () {
    $groups = LogGroups::from([
        explainErrorsEntry(1000, 'Order 1234 failed: SQLSTATE[23000] duplicate key 7f3a9c2e1b'),
        explainErrorsEntry(1060, 'Order 1288 failed: SQLSTATE[23000] duplicate key 0c1d2e3f4a'),
        explainErrorsEntry(1100, 'Undefined variable $cart'),
    ]);

    expect($groups)->toHaveCount(2)
        ->and($groups[0])->toMatchArray(['count' => 2, 'first' => 1000.0, 'last' => 1060.0])
        ->and($groups[0]['example'])->toContain('Order 1288 failed')
        ->and($groups[1]['count'])->toBe(1);
});

it('sends the largest ten groups from the range on screen, without secrets', function () {
    $application = AiFixtures::application(env: ['MAIL_PASSWORD' => 'mailpass99']);
    $base = now()->subMinutes(30)->timestamp;
    explainErrorsEntries($application, [
        ...array_map(fn(int $i): array => explainErrorsEntry($base + $i, "Error kind {$i}: something broke " . str_repeat('x', $i)), range(0, 11)),
        explainErrorsEntry($base + 20, 'SMTP login failed with mailpass99'),
        explainErrorsEntry($base + 30, 'A warning, not an error', 'warning'),
        explainErrorsEntry($base - 4000, 'Before the range'),
    ]);

    $brief = app(ExplainErrorsTask::class)->brief(AiFixtures::request($application, AiTask::ExplainErrors, ['window' => '1h', 'sources' => [], 'from' => $base * 1000, 'to' => ($base + 60) * 1000]));

    expect($brief->text)->not->toContain('mailpass99')
        ->not->toContain('A warning, not an error')
        ->not->toContain('Before the range')
        ->and($brief->context['groups'])->toHaveCount(10);
});

it('sends errors whose lines carry no time, at the time the Logs page places them', function () {
    $application = AiFixtures::application();
    $base = now()->subMinutes(10)->timestamp;
    explainErrorsEntries($application, [
        [...explainErrorsEntry($base, 'TypeError: cart is undefined'), 'at' => null],
        [...explainErrorsEntry($base - 4000, 'An untimed error before the range'), 'at' => null],
    ]);

    $brief = app(ExplainErrorsTask::class)->brief(AiFixtures::request($application, AiTask::ExplainErrors, ['window' => '1h', 'sources' => [], 'from' => $base * 1000, 'to' => $base * 1000]));

    expect($brief->text)->toContain('TypeError: cart is undefined')
        ->toContain('first at unknown')
        ->not->toContain('An untimed error before the range');
});

it('counts error groups in code, not from the model', function () {
    $application = AiFixtures::application();
    $base = now()->subMinutes(10)->timestamp;
    explainErrorsEntries($application, [
        explainErrorsEntry($base, 'Undefined variable $cart'),
        explainErrorsEntry($base + 5, 'Undefined variable $cart'),
        explainErrorsEntry($base + 9, 'Undefined variable $cart'),
    ]);
    $brief = app(ExplainErrorsTask::class)->brief(AiFixtures::request($application, AiTask::ExplainErrors, ['window' => '1h', 'sources' => [], 'from' => $base * 1000, 'to' => ($base + 60) * 1000]));

    $answer = app(ExplainErrorsTask::class)->check(['issues' => [
        ['group' => 1, 'title' => 'A missing variable', 'explanation' => 'The cart is never set.', 'steps' => ['Set $cart first.'], 'setting' => 'none', 'count' => 999],
        ['group' => 7, 'title' => 'Made up', 'explanation' => 'No such group.', 'steps' => ['Nothing.'], 'setting' => 'none'],
    ]], $brief);

    expect($answer['issues'])->toHaveCount(1)
        ->and($answer['issues'][0])->toMatchArray(['group' => 1, 'count' => 3, 'title' => 'A missing variable'])
        ->and($answer['range'])->toBe(['from' => $base * 1000, 'to' => ($base + 60) * 1000]);
});
