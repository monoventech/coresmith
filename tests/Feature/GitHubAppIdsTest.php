<?php

declare(strict_types=1);

use Database\Factories\GitHubAppFactory;
use Illuminate\Support\Facades\File;

test('no test or seed sets a GitHub App ID the factory could also draw at random', function () {
    $offenders = collect([...File::allFiles(base_path('tests')), ...File::allFiles(database_path())])
        ->filter(fn(SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.php'))
        ->flatMap(function (SplFileInfo $file): array {
            preg_match_all("~'app_id'\s*=>\s*'?(\d+)'?~", (string) file_get_contents($file->getPathname()), $matches);

            return array_map(fn(string $id): string => "{$file->getRelativePathname()}: {$id}", array_filter($matches[1], fn(string $id): bool => (int) $id >= GitHubAppFactory::FIRST_APP_ID));
        })
        ->unique()
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});
