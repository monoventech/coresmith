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
use App\Services\Ai\StackSummary;
use App\Services\Deployment\DeployScript;
use App\Services\Deployment\DeployScriptChecks;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class ReviewDeployScriptTask implements AiTaskHandler
{
    private const MAX_BYTES = 16000;

    public function __construct(private readonly DeployScript $scripts, private readonly DeployScriptChecks $checks) {}

    public function brief(AiRequest $request): Brief
    {
        $application = $request->subject;

        if (!$application instanceof Application) {
            throw new AiBriefMissing('subject_gone');
        }

        $scrub = new BriefScrubber($application);
        $original = (string) DeployScript::normalize((string) (((array) $request->input)['script'] ?? ''));
        $script = $scrub->text($original, self::MAX_BYTES);
        $stack = $this->scripts->stack($application);
        $findings = $this->checks->check($original, $stack);
        $lines = explode("\n", rtrim($script, "\n"));
        $numbered = implode("\n", array_map(fn(string $line, int $index): string => ($index + 1) . ": {$line}", $lines, array_keys($lines)));

        $text = implode("\n", array_filter([
            'Review a deploy script for an app on Coresmith, which deploys apps to the user\'s own Linux servers.',
            'How Coresmith runs it: it checks out the deploy\'s commit and writes the environment file, then runs the script with bash and set -e in the new release folder, as the app\'s own user with no way to gain root. After the script, it checks the release, moves visitors to it, starts and restarts the app\'s processes, writes the crontab from Cron jobs, and keeps the previous release for rollbacks.',
            'App: ' . $scrub->text((string) $application->name, 120),
            'Stack: ' . StackSummary::of($application),
            'Environment variable names (values are never sent): ' . (implode(', ', $scrub->variableNames()) ?: 'none'),
            $findings === [] ? 'Coresmith\'s checks found nothing.' : "Coresmith's checks on the script:\n" . implode("\n", array_map(fn(array $finding): string => "- line {$finding['line']}, {$finding['level']}: {$finding['message']}", $findings)),
            '',
            'The script, with line numbers:',
            $numbered,
        ], fn(?string $part): bool => $part !== null));

        return new Brief($text, context: ['original' => $original, 'whole' => $script === $original, 'findings' => $findings]);
    }

    public function instructions(): string
    {
        return implode("\n", [
            'You review a deploy script and write a better version of it.',
            'Keep every step the app needs, and keep the author\'s commands where they work. Fix what Coresmith\'s checks found and anything else that would fail or harm the app.',
            'Leave out what Coresmith already does: checking out the code, the environment file, switching visitors to the release, restarting processes and the crontab.',
            'Never add sudo, a command that downloads and runs a script, or a command that prints or sends environment values.',
            'If the script needs no change, return it unchanged and list no changes.',
            AnswerRules::DATA,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'summary' => $schema->string()->description('What the changes do, in at most two sentences.')->required(),
            'changes' => $schema->array()->items($schema->object([
                'line' => $schema->integer()->description('The line number in the original script, or 0 for a new line.')->required(),
                'why' => $schema->string()->description('One sentence on why this line changes.')->required(),
            ]))->max(10)->required(),
            'script' => $schema->string()->description('The whole improved script.')->required(),
        ];
    }

    public function check(array $answer, Brief $brief): ?array
    {
        if (AnswerRules::echoes($answer, $this->instructions())) {
            return null;
        }

        $summary = AnswerRules::text($answer['summary'] ?? null, 400);
        $script = DeployScript::normalize(is_string($answer['script'] ?? null) ? $answer['script'] : '');
        $original = (string) ($brief->context['original'] ?? '');

        if ($summary === '' || $script === null || mb_strlen($script) > DeployScript::LIMIT) {
            return null;
        }

        $changes = collect(is_array($answer['changes'] ?? null) ? $answer['changes'] : [])
            ->filter(fn(mixed $change): bool => is_array($change) && is_int($change['line'] ?? null) && AnswerRules::text($change['why'] ?? null, 300) !== '')
            ->map(fn(array $change): array => ['line' => max(0, $change['line']), 'why' => AnswerRules::text($change['why'], 300)])
            ->take(10)
            ->values()
            ->all();

        $before = array_column(array_filter((array) ($brief->context['findings'] ?? []), fn(array $finding): bool => $finding['level'] === 'problem'), 'rule');
        $added = collect($this->checks->check($script))->first(fn(array $finding): bool => $finding['level'] === 'problem' && !in_array($finding['rule'], $before, true));
        $held = match (true) {
            ($brief->context['whole'] ?? false) !== true => 'Coresmith held back the script because it sent yours with secret values hidden or cut short, so a copy of it would be wrong.',
            $added !== null => "Coresmith held back the script because it added a problem on line {$added['line']}: {$added['message']}",
            default => null,
        };

        return [
            'summary' => $summary,
            'changes' => $changes,
            'script' => $held === null && $script !== $original ? $script : null,
            'same' => $script === $original,
            'held' => $held,
        ];
    }
}
