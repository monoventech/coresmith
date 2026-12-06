<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Ai\Tasks;

use App\Enums\ApplicationType;
use App\Exceptions\AiBriefMissing;
use App\Models\AiRequest;
use App\Models\Application;
use App\Models\Server;
use App\Models\User;
use App\Services\Ai\Brief;
use App\Services\Ai\BriefScrubber;
use App\Services\Detection\DetectionStore;
use App\Services\Detection\StackDetector;
use App\Services\SafeName;
use App\Stacks\GoTooling;
use App\Stacks\RustTooling;
use Illuminate\Contracts\JsonSchema\JsonSchema;

final class SuggestSetupTask implements AiTaskHandler
{
    public const FIELDS = ['type', 'framework', 'js_runtime', 'web_directory', 'main_package'];

    private const MANIFESTS = ['package.json', 'composer.json', 'pyproject.toml', 'requirements.txt', 'Pipfile', 'go.mod', 'Cargo.toml', 'Gemfile', 'pom.xml', 'build.gradle', 'build.gradle.kts', 'deno.json', 'deno.jsonc'];

    private const FILES = 6;

    private const FILE_BYTES = 16_384;

    public function __construct(private readonly DetectionStore $store, private readonly StackDetector $detector) {}

    public function brief(AiRequest $request): Brief
    {
        $subject = $request->subject;
        $server = $subject instanceof Application ? $subject->server : $subject;
        $read = $server instanceof Server && $request->user instanceof User ? $this->store->stored((string) (((array) $request->input)['detection'] ?? ''), $request->user, $server) : null;

        if ($read?->facts === null) {
            throw new AiBriefMissing('read_expired');
        }

        $detected = $this->detector->detect($read->facts, fn(string $runtime): array => $read->installed($runtime), fn(string $version): ?array => $read->extensions($version), $read->arch)->toArray();
        $stuck = [...array_column($detected['blockers'], 'reason', 'field'), ...$detected['unsettled']];
        $asked = array_values(array_intersect(array_map('strval', (array) (((array) $request->input)['fields'] ?? [])), self::FIELDS, array_keys($stuck)));

        if ($asked === []) {
            throw new AiBriefMissing('nothing_stuck');
        }

        $scrub = new BriefScrubber($subject instanceof Application ? $subject : null);
        $files = $this->files($read->facts->files, $scrub);
        $fields = array_combine($asked, array_map(fn(string $field): string => $scrub->text((string) $stuck[$field], 600), $asked));
        $options = array_intersect_key($detected['options'], $fields);

        $text = ['Coresmith reads a repository to set up an app on the user\'s own Linux server. It got stuck on these fields:'];

        foreach ($fields as $field => $reason) {
            $text[] = "- {$field}: {$reason}" . (isset($options[$field]) ? ' Choose one of: ' . implode(', ', $options[$field]) . '.' : '');
        }

        $text[] = 'What Coresmith found so far: ' . collect($detected['fields'])->filter()->map(fn(mixed $value, string $field): string => "{$field} {$value}")->implode(', ');
        $text[] = 'Lockfiles: ' . (implode(', ', $read->facts->lockfiles) ?: 'none');
        $text[] = 'Files and folders it saw: ' . implode(', ', array_slice($read->facts->markers, 0, 200));

        foreach ($files as $path => $content) {
            $text[] = '';
            $text[] = "File {$path}:";
            $text[] = $content;
        }

        return new Brief(implode("\n", $text), context: ['fields' => $fields, 'options' => $options, 'type' => $detected['fields']['type'], 'files' => $files]);
    }

    public function instructions(): string
    {
        return implode("\n", [
            'You help Coresmith finish setting up an app from its repository. For each stuck field, suggest the value the repository points to.',
            'Name the file the value comes from, exactly as the brief names it, and say why in one sentence. Leave a field out when the files don\'t show its value.',
            'Field values: type is one of ' . implode(', ', array_column(ApplicationType::cases(), 'value')) . '; js_runtime is node, bun or deno; web_directory is a folder inside the repository, such as public; main_package is the folder of the main package.',
            AnswerRules::DATA,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'suggestions' => $schema->array()->items($schema->object([
                'field' => $schema->string()->enum(self::FIELDS)->required(),
                'value' => $schema->string()->required(),
                'file' => $schema->string()->description('The file the value comes from.')->required(),
                'why' => $schema->string()->description('One sentence on why.')->required(),
            ]))->min(1)->max(count(self::FIELDS))->required(),
        ];
    }

    public function check(array $answer, Brief $brief): ?array
    {
        if (AnswerRules::echoes($answer, $this->instructions())) {
            return null;
        }

        $files = (array) ($brief->context['files'] ?? []);

        $suggestions = collect(is_array($answer['suggestions'] ?? null) ? $answer['suggestions'] : [])
            ->filter(fn(mixed $item): bool => is_array($item) && is_string($item['field'] ?? null) && is_string($item['value'] ?? null) && is_string($item['file'] ?? null))
            ->map(fn(array $item): array => ['field' => $item['field'], 'value' => trim($item['value']), 'file' => trim($item['file']), 'why' => AnswerRules::text($item['why'] ?? null, 300)])
            ->filter(fn(array $item): bool => array_key_exists($item['field'], (array) ($brief->context['fields'] ?? [])) && isset($files[$item['file']]) && $this->valid($item['field'], $item['value'], $brief->context))
            ->unique('field')
            ->map(fn(array $item): array => ['field' => $item['field'], 'value' => $item['value'], 'file' => $item['file'], 'line' => $this->line((string) $files[$item['file']], $item['value']), 'why' => $item['why']])
            ->values()
            ->all();

        return $suggestions === [] ? null : ['suggestions' => $suggestions];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function valid(string $field, string $value, array $context): bool
    {
        $options = (array) (($context['options'] ?? [])[$field] ?? []);

        if ($value === '' || ($options !== [] && !in_array($value, $options, true))) {
            return false;
        }

        return match ($field) {
            'type' => ApplicationType::tryFrom($value) !== null,
            'js_runtime' => in_array($value, ['node', 'bun', 'deno'], true),
            'framework' => strlen($value) <= 64 && preg_match('/^[a-z0-9][a-z0-9.-]*$/', $value) === 1,
            'web_directory' => strlen($value) <= 255 && preg_match(SafeName::RELATIVE_PATH_PATTERN, $value) === 1,
            'main_package' => strlen($value) <= 200 && preg_match(($context['type'] ?? null) === ApplicationType::Rust->value ? RustTooling::NAME : GoTooling::PACKAGE, $value) === 1,
            default => false,
        };
    }

    private function line(string $content, string $value): ?int
    {
        foreach (explode("\n", $content) as $index => $line) {
            if (str_contains($line, $value)) {
                return $index + 1;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    private function files(array $files, BriefScrubber $scrub): array
    {
        uksort($files, fn(string $a, string $b): int => [!in_array(basename($a), self::MANIFESTS, true), substr_count($a, '/'), $a] <=> [!in_array(basename($b), self::MANIFESTS, true), substr_count($b, '/'), $b]);

        return array_map(fn(string $content): string => $scrub->text($content, self::FILE_BYTES), array_slice($files, 0, self::FILES, true));
    }
}
