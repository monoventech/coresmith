<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Finder\SplFileInfo;

/**
 * @return list<string>
 */
function shellPipesScripts(): array
{
    return collect([...glob(base_path('scripts/*.sh')) ?: [], ...glob(base_path('tests/*/*.sh')) ?: []])
        ->filter(fn(string $path): bool => str_contains((string) file_get_contents($path), 'pipefail'))
        ->values()
        ->all();
}

/**
 * @return list<string>
 */
function shellPipesServerScripts(): array
{
    return collect(File::allFiles(app_path()))
        ->filter(fn(SplFileInfo $file): bool => $file->getExtension() === 'php' && str_contains($file->getContents(), 'pipefail'))
        ->map(fn(SplFileInfo $file): string => $file->getPathname())
        ->sort()
        ->values()
        ->all();
}

/**
 * @return list<string>
 */
function shellPipesFind(string $script): array
{
    $joined = (string) preg_replace(['/\\\\\R\s*/', '/(?<!\|)\|&?[ \t]*\R\s*/'], [' ', '| '], $script);

    return collect(preg_split('/\R/', $joined))
        ->filter(fn(string $line): bool => preg_match('/(?<!\|)\|&?\s*(?:\{\s*)?(?:[A-Za-z_][A-Za-z0-9_]*=\S*\s+)*(?:command\s+|env\s+|sudo(?:\s+-[A-Za-z]+(?:\s+[\w.-]+)?)*\s+)?[ef]?grep\b(?=(?:[^|;&\n\'"]|\'[^\'\n]*\'|"[^"\n]*")*\s(?:-[A-Za-z]*[qm]|--(?:quiet|silent|max-count)))/', $line) === 1)
        ->map(fn(string $line): string => trim($line))
        ->values()
        ->all();
}

test('the check finds every way of piping into a grep that stops early', function (string $script) {
    expect(shellPipesFind($script))->toHaveCount(1);
})->with([
    'grep -q' => ['printf x | grep -q a'],
    'q after another option' => ['printf x | grep -E -q a'],
    'q after a pattern' => ['printf x | grep -e a -q'],
    'quiet' => ['printf x | grep --quiet a'],
    'silent' => ['printf x | grep --silent a'],
    'egrep' => ['printf x | egrep -q a'],
    'fgrep' => ['printf x | fgrep -q a'],
    'command grep' => ['printf x | command grep -q a'],
    'a variable first' => ['printf x | LC_ALL=C grep -q a'],
    'stderr too' => ['printf x |& grep -q a'],
    'max count' => ['printf x | grep -m1 a'],
    'across two lines' => ["printf x |\n    grep -q a"],
    'through sudo' => ['printf x | sudo grep -q a'],
    'through sudo as someone' => ['printf x | sudo -u postgres grep -q a'],
    'in a group' => ['printf x | { grep -q a; }'],
    'q after a pattern with a bar' => ["printf x | grep -E 'a|b' -q"],
]);

test('the check leaves alone what is not a pipe into an early grep', function (string $script) {
    expect(shellPipesFind($script))->toBe([]);
})->with([
    'a logical or' => ['[ -f f ] || grep -q a f'],
    'grep reading a file' => ['grep -q a f'],
    'a counting grep' => ['printf x | grep -c a'],
    'a grep that reads it all' => ['printf x | grep -v a | sort'],
    'a counting grep with a bar' => ["printf x | grep -E 'a|b' -c"],
]);

test('a script that sets pipefail never pipes into a grep that stops early, which can stop the writer and fail the pipeline', function () {
    $scripts = shellPipesScripts();
    $pipes = collect($scripts)
        ->flatMap(fn(string $path): array => array_map(fn(string $line): string => Str::after($path, base_path() . '/') . ': ' . $line, shellPipesFind((string) file_get_contents($path))))
        ->all();

    expect($scripts)->not->toBeEmpty()
        ->and($pipes)->toBe([]);
});

test('a server script in a file that sets pipefail never pipes into a grep that stops early', function () {
    $files = shellPipesServerScripts();
    $pipes = collect($files)
        ->flatMap(fn(string $path): array => array_map(fn(string $line): string => Str::after($path, base_path() . '/') . ': ' . $line, shellPipesFind((string) file_get_contents($path))))
        ->all();

    expect($files)->toContain(app_path('Services/Detection/RepositoryReader.php'), app_path('Services/Database/History/PostgresHistoryScripts.php'))
        ->and($pipes)->toBe([]);
});
