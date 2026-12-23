<?php

declare(strict_types=1);

/**
 * @return list<string>
 */
function shellPipesScripts(): array
{
    return collect(glob(base_path('scripts/*.sh')) ?: [])
        ->filter(fn(string $path): bool => str_contains((string) file_get_contents($path), 'pipefail'))
        ->values()
        ->all();
}

test('a script that sets pipefail never pipes into grep -q, which can stop the writer and fail the pipeline', function () {
    $pipes = collect(shellPipesScripts())
        ->flatMap(fn(string $path): array => collect(preg_split('/\R/', (string) file_get_contents($path)))
            ->map(fn(string $line, int $index): string => basename($path) . ':' . ($index + 1) . ' ' . trim($line))
            ->filter(fn(string $line): bool => preg_match('/(?<!\|)\|(?!\|)\s*grep\s+-[A-Za-z]*q/', $line) === 1)
            ->values()
            ->all())
        ->all();

    expect(shellPipesScripts())->not->toBeEmpty()
        ->and($pipes)->toBe([]);
});
