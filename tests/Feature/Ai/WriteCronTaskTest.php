<?php

declare(strict_types=1);

use App\Enums\AiTask;
use App\Services\Ai\Brief;
use App\Services\Ai\Tasks\WriteCronTask;
use Carbon\CarbonImmutable;
use Tests\Support\AiFixtures;

it('sends the words and the server timezone', function () {
    $application = AiFixtures::application(server: ['meta' => ['timezone' => 'Africa/Lagos']]);

    $brief = app(WriteCronTask::class)->brief(AiFixtures::request($application, AiTask::WriteCron, ['words' => 'every weekday at 6am']));

    expect($brief->text)->toContain('every weekday at 6am')->toContain('Africa/Lagos')
        ->and($brief->context['timezone'])->toBe('Africa/Lagos');
});

it('refuses a cron expression CronExpression rejects', function () {
    expect(app(WriteCronTask::class)->check(['expression' => '61 * * * *'], new Brief('x', context: ['timezone' => 'UTC'])))->toBeNull();
});

it('gives the next three runs in the server timezone', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00', 'UTC'));

    $answer = app(WriteCronTask::class)->check(['expression' => ' 0 6 * * 1-5 '], new Brief('x', context: ['timezone' => 'Africa/Lagos']));

    expect($answer)->toBe([
        'expression' => '0 6 * * 1-5',
        'timezone' => 'Africa/Lagos',
        'next' => ['2026-12-07T06:00:00+01:00', '2026-12-08T06:00:00+01:00', '2026-12-09T06:00:00+01:00'],
    ]);
});
