<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai\Tasks;

use App\Exceptions\AiBriefMissing;
use App\Models\AiRequest;
use App\Models\Application;
use App\Services\Ai\Brief;
use App\Services\Ai\BriefScrubber;
use App\Services\Cron\CronDue;
use App\Services\Deployment\CronExpression;
use App\Services\Panel\CronJobs;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class WriteCronTask implements AiTaskHandler
{
    public const MAX_WORDS = 200;

    public function brief(AiRequest $request): Brief
    {
        $application = $request->subject;

        if (!$application instanceof Application) {
            throw new AiBriefMissing('subject_gone');
        }

        $timezone = CronJobs::timezone($application);
        $words = (new BriefScrubber($application))->text(trim((string) ((array) $request->input)['words']), self::MAX_WORDS);

        return new Brief("Write a cron schedule for: {$words}\nThe server's timezone is {$timezone}, and cron reads the schedule in it.", context: ['timezone' => $timezone]);
    }

    public function instructions(): string
    {
        return implode("\n", [
            'You turn a plain description of when a job runs into a standard five-field cron expression: minute, hour, day of the month, month, day of the week.',
            'Use only digits and * / , - in each field, separated by single spaces. No names, no seconds and no @ shortcuts.',
            'If the words don\'t say when a job should run, leave the expression empty.',
            AnswerRules::DATA,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['expression' => $schema->string()->description('A five-field cron expression, such as 0 6 * * 1-5.')->required()];
    }

    public function check(array $answer, Brief $brief): ?array
    {
        if (AnswerRules::echoes($answer, $this->instructions())) {
            return null;
        }

        $expression = trim((string) preg_replace('/\s+/', ' ', is_string($answer['expression'] ?? null) ? $answer['expression'] : ''));
        $timezone = (string) ($brief->context['timezone'] ?? 'UTC');

        if ($expression === '' || CronExpression::problem($expression) !== null) {
            return null;
        }

        $next = [];
        $moment = now()->getTimestamp();

        for ($run = 0; $run < 3; $run++) {
            $moment = CronDue::next($expression, $moment, $timezone);
            $next[] = CarbonImmutable::createFromTimestamp($moment, $timezone)->toIso8601String();
        }

        return ['expression' => $expression, 'timezone' => $timezone, 'next' => $next];
    }
}
