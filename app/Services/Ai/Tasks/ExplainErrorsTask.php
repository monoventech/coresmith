<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai\Tasks;

use App\Exceptions\AiBriefMissing;
use App\Jobs\ReadAppLogs;
use App\Models\AiRequest;
use App\Models\Application;
use App\Services\Ai\Brief;
use App\Services\Ai\BriefScrubber;
use App\Services\Ai\LogGroups;
use App\Services\Ai\StackSummary;
use App\Services\Logs\LogQuery;
use App\Services\Panel\CronJobs;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;

final class ExplainErrorsTask implements AiTaskHandler
{
    public const GROUPS = 10;

    public function brief(AiRequest $request): Brief
    {
        $application = $request->subject;

        if (!$application instanceof Application) {
            throw new AiBriefMissing('subject_gone');
        }

        $input = (array) $request->input;
        $from = (int) ($input['from'] ?? 0);
        $to = (int) ($input['to'] ?? 0);
        $query = self::query($input);
        $entries = array_values(array_filter(
            $this->entries($application, $query),
            fn(array $entry): bool => ($entry['level'] ?? null) === 'error'
                && $query->wants((string) ($entry['source'] ?? ''))
                && self::moment($entry) !== null
                && self::moment($entry) >= $from
                && self::moment($entry) <= $to,
        ));

        if ($entries === []) {
            throw new AiBriefMissing('no_errors');
        }

        $scrub = new BriefScrubber($application);
        $timezone = CronJobs::timezone($application);
        $groups = array_slice(LogGroups::from($entries), 0, self::GROUPS);
        $time = fn(?float $at): string => $at === null ? 'unknown' : CarbonImmutable::createFromTimestamp((int) $at, $timezone)->format('D j M H:i:s');

        $text = ['These errors come from an app\'s own logs on its server. Coresmith grouped them by message.', 'App: ' . $scrub->text((string) $application->name, 120), 'Stack: ' . StackSummary::of($application), "Times are in {$timezone}.", ''];

        foreach ($groups as $index => $group) {
            $number = $index + 1;
            $text[] = "Group {$number}: {$group['count']} times, first at {$time($group['first'])}, last at {$time($group['last'])}. Latest example:";
            $text[] = $scrub->text($group['example'], LogGroups::EXAMPLE_BYTES);
            $text[] = '';
        }

        return new Brief(implode("\n", $text), context: [
            'range' => ['from' => $from, 'to' => $to],
            'groups' => array_map(fn(array $group): array => ['count' => $group['count'], 'first' => $group['first'] === null ? null : (int) round($group['first'] * 1000), 'last' => $group['last'] === null ? null : (int) round($group['last'] * 1000)], $groups),
        ]);
    }

    public function instructions(): string
    {
        return implode("\n", [
            'You explain errors from an app\'s logs to the developer who runs it with Coresmith, on their own Linux server.',
            'Pick up to three groups that matter most. For each, give the group number, a short title, what causes it in at most three sentences, and one to five steps that fix it.',
            'Pick the Coresmith setting a fix needs, or none when the fix is in the code.',
            AnswerRules::DATA,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'issues' => $schema->array()->items($schema->object([
                'group' => $schema->integer()->description('The group number from the brief.')->required(),
                'title' => $schema->string()->description('A short title for the problem.')->required(),
                'explanation' => $schema->string()->description('What causes it, in at most three sentences.')->required(),
                'steps' => $schema->array()->items($schema->string())->min(1)->max(5)->required(),
                'setting' => $schema->string()->enum([...AnswerRules::SETTINGS, 'none'])->required(),
            ]))->min(1)->max(3)->required(),
        ];
    }

    public function check(array $answer, Brief $brief): ?array
    {
        if (AnswerRules::echoes($answer, $this->instructions())) {
            return null;
        }

        $groups = (array) ($brief->context['groups'] ?? []);

        $issues = collect(is_array($answer['issues'] ?? null) ? $answer['issues'] : [])
            ->filter(fn(mixed $issue): bool => is_array($issue) && is_int($issue['group'] ?? null) && isset($groups[$issue['group'] - 1]))
            ->unique('group')
            ->map(fn(array $issue): array => [
                'group' => $issue['group'],
                'title' => AnswerRules::text($issue['title'] ?? null, 120),
                'explanation' => AnswerRules::text($issue['explanation'] ?? null, 700),
                'steps' => AnswerRules::steps($issue['steps'] ?? null),
                'setting' => AnswerRules::setting($issue['setting'] ?? null),
                ...$groups[$issue['group'] - 1],
            ])
            ->filter(fn(array $issue): bool => $issue['title'] !== '' && $issue['explanation'] !== '' && $issue['steps'] !== [] && $issue['setting'] !== null)
            ->take(3)
            ->values()
            ->all();

        return $issues === [] ? null : ['range' => $brief->context['range'] ?? null, 'issues' => $issues];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function moment(array $entry): ?int
    {
        $at = $entry['at'] ?? $entry['sort'] ?? null;

        return is_numeric($at) ? (int) round((float) $at * 1000) : null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function query(array $input): LogQuery
    {
        return new LogQuery((string) ($input['window'] ?? '1h'), (string) ($input['q'] ?? ''), isset($input['around']) ? (int) $input['around'] : null, array_values(array_map('strval', (array) ($input['sources'] ?? []))));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(Application $application, LogQuery $query): array
    {
        $key = ReadAppLogs::cacheKey($application, $query);

        if (!is_array(Cache::get($key))) {
            ReadAppLogs::dispatchSync($application, $query);
        }

        $cached = Cache::get($key);

        return is_array($cached) ? array_values(array_filter((array) ($cached['entries'] ?? []), 'is_array')) : [];
    }
}
