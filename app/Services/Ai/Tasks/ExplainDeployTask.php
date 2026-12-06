<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai\Tasks;

use App\Exceptions\AiBriefMissing;
use App\Models\AiRequest;
use App\Models\Application;
use App\Models\Deployment;
use App\Services\Ai\Brief;
use App\Services\Ai\BriefScrubber;
use App\Services\Ai\StackSummary;
use App\Services\Deployment\DeploymentPhases;
use App\Services\Deployment\DeployScript;
use App\Services\Deployment\DeployScriptChecks;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class ExplainDeployTask implements AiTaskHandler
{
    public const MAX_LINES = 600;

    public const MAX_BYTES = 49_152;

    private const STEP_LINES = 400;

    private const STEP_BYTES = 32_768;

    public function __construct(private readonly DeploymentPhases $phases) {}

    public function brief(AiRequest $request): Brief
    {
        $deployment = $request->subject;

        if (!$deployment instanceof Deployment || !$deployment->application instanceof Application) {
            throw new AiBriefMissing('subject_gone');
        }

        $application = $deployment->application;
        $scrub = new BriefScrubber($application);
        $raw = explode("\n", (string) $deployment->log);
        $failed = collect($this->phases->states($deployment))->firstWhere('state', 'failed');
        $step = $this->step($raw, is_array($failed) ? (string) $failed['key'] : null);
        $picked = $this->pick($raw, $step);
        $lines = $scrub->lines($picked);

        while (array_sum(array_map('strlen', $lines)) > self::MAX_BYTES) {
            unset($lines[array_key_first($lines)]);
        }

        $script = DeployScript::custom($application) ? $scrub->text((string) $application->custom_blueprint, 4096) : null;
        $checks = $script === null ? [] : app(DeployScriptChecks::class)->check((string) $application->custom_blueprint, app(DeployScript::class)->stack($application));

        $text = implode("\n", array_filter([
            'A deploy failed on Coresmith, which deploys apps to the user\'s own Linux servers.',
            'App: ' . $scrub->text((string) $application->name, 120),
            'Stack: ' . StackSummary::of($application, (array) $deployment->stack),
            is_array($failed) ? "Failed step: {$failed['label']}" : 'Coresmith could not tell which step failed.',
            $deployment->failure_reason ? "Coresmith's own reading of the failure: " . $scrub->text((string) $deployment->failure_reason, 600) : null,
            $deployment->commit_message ? 'Commit message: ' . $scrub->text((string) strtok((string) $deployment->commit_message, "\n"), 200) : null,
            $script === null ? 'Deploy script: Coresmith\'s standard steps for this stack.' : "Custom deploy script:\n{$script}",
            $checks === [] ? null : "Coresmith's checks on that script:\n" . implode("\n", array_map(fn(array $finding): string => "- line {$finding['line']}, {$finding['level']}: {$finding['message']}", $checks)),
            'Environment variable names (values are never sent): ' . (implode(', ', $scrub->variableNames()) ?: 'none'),
            '',
            'Log lines, numbered as on the deploy page:',
            $this->render($lines, $step),
        ], fn(?string $part): bool => $part !== null));

        return new Brief($text, $lines);
    }

    public function instructions(): string
    {
        return implode("\n", [
            'You explain why a deploy failed on Coresmith, a tool that deploys apps to the user\'s own Linux servers.',
            'Say what went wrong in at most two sentences. Then give one to five short steps that fix it, each under 300 characters.',
            'Quote up to three log lines that show the problem, each with its line number exactly as numbered.',
            'Pick the one Coresmith setting the fix needs, or none when the fix is in the repository.',
            'Say how sure you are: high only when the log shows the cause directly.',
            AnswerRules::DATA,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cause' => $schema->string()->description('What went wrong, in at most two sentences.')->required(),
            'steps' => $schema->array()->items($schema->string())->min(1)->max(5)->description('One to five steps that fix it.')->required(),
            'evidence' => $schema->array()->items($schema->object([
                'line' => $schema->integer()->description('The log line number as numbered in the brief.')->required(),
                'text' => $schema->string()->description('The text of that log line.')->required(),
            ]))->max(3)->required(),
            'confidence' => $schema->string()->enum(['high', 'medium', 'low'])->required(),
            'setting' => $schema->string()->enum([...AnswerRules::SETTINGS, 'none'])->required(),
        ];
    }

    public function check(array $answer, Brief $brief): ?array
    {
        if (AnswerRules::echoes($answer, $this->instructions())) {
            return null;
        }

        $cause = AnswerRules::text($answer['cause'] ?? null, 600);
        $steps = AnswerRules::steps($answer['steps'] ?? null);
        $setting = AnswerRules::setting($answer['setting'] ?? null);
        $confidence = in_array($answer['confidence'] ?? null, ['high', 'medium', 'low'], true) ? $answer['confidence'] : 'low';

        if ($cause === '' || $steps === [] || $setting === null) {
            return null;
        }

        $evidence = collect(is_array($answer['evidence'] ?? null) ? $answer['evidence'] : [])
            ->filter(fn(mixed $item): bool => is_array($item) && is_int($item['line'] ?? null) && isset($brief->lines[$item['line']]) && mb_strlen(trim((string) ($item['text'] ?? ''))) >= 3 && AnswerRules::same($brief->lines[$item['line']], (string) $item['text']))
            ->unique('line')
            ->take(3)
            ->map(fn(array $item): array => ['line' => $item['line'], 'text' => AnswerRules::text($brief->lines[$item['line']], 300)])
            ->values()
            ->all();

        return [
            'cause' => $cause,
            'steps' => $steps,
            'evidence' => $evidence,
            'confidence' => $evidence === [] && $confidence === 'high' ? 'medium' : $confidence,
            'setting' => $setting,
        ];
    }

    /**
     * @param  list<string>  $raw
     * @return array{int, int}|null
     */
    private function step(array $raw, ?string $key): ?array
    {
        if ($key === null) {
            return null;
        }

        $start = null;

        foreach ($raw as $index => $line) {
            if ($start === null && preg_match('/^\[\d{2}:\d{2}:\d{2}\] ' . preg_quote($key, '/') . ':/', $line) === 1) {
                $start = $index;

                continue;
            }

            if ($start !== null && preg_match('/^\[\d{2}:\d{2}:\d{2}\] [a-z][a-z-]*:/', $line) === 1) {
                return [$start, $index - 1];
            }
        }

        return $start === null ? null : [$start, count($raw) - 1];
    }

    /**
     * @param  list<string>  $raw
     * @param  array{int, int}|null  $step
     * @return array<int, string>
     */
    private function pick(array $raw, ?array $step): array
    {
        $picked = [];
        $bytes = 0;

        foreach ([[$step, self::STEP_LINES, self::STEP_BYTES], [[0, count($raw) - 1], self::MAX_LINES, self::MAX_BYTES]] as [$range, $lines, $budget]) {
            if ($range === null) {
                continue;
            }

            for ($index = $range[1]; $index >= $range[0]; $index--) {
                if (isset($picked[$index + 1])) {
                    continue;
                }

                $size = min(strlen($raw[$index]), BriefScrubber::LINE_BYTES + 12);

                if (count($picked) >= $lines || $bytes + $size > $budget) {
                    break;
                }

                $picked[$index + 1] = $raw[$index];
                $bytes += $size;
            }
        }

        ksort($picked);

        return $picked;
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array{int, int}|null  $step
     */
    private function render(array $lines, ?array $step): string
    {
        $inStep = fn(int $number): bool => $step !== null && $number - 1 >= $step[0] && $number - 1 <= $step[1];
        $first = array_filter($lines, fn(int $number): bool => $inStep($number), ARRAY_FILTER_USE_KEY);
        $rest = array_diff_key($lines, $first);
        $out = [];

        if ($first !== []) {
            $left = (int) array_key_first($first) - 1 - $step[0];
            $out[] = 'The failed step\'s lines:';
            $out[] = $left > 0 ? "[{$left} earlier lines of this step left out]" : null;

            foreach ($first as $number => $line) {
                $out[] = "{$number} | {$line}";
            }

            $out[] = '';
            $out[] = 'The rest of the log:';
        }

        $previous = 0;

        foreach (array_keys($lines) as $number) {
            if (isset($rest[$number])) {
                $gap = $number - $previous - 1;
                $out[] = $gap > 0 ? "[{$gap} earlier lines left out]" : null;
                $out[] = "{$number} | {$rest[$number]}";
            }

            $previous = $number;
        }

        return implode("\n", array_filter($out, fn(?string $line): bool => $line !== null));
    }
}
