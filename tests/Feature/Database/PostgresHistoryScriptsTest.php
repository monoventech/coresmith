<?php

declare(strict_types=1);

use App\Services\Database\History\PostgresHistoryScripts;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/postgres-history-' . Str::lower(Str::random(8));
    mkdir("{$this->root}/log", 0o700, true);
    file_put_contents("{$this->root}/fetch", PostgresHistoryScripts::FETCH);
});

afterEach(fn() => Process::run(['rm', '-rf', $this->root]));

/**
 * @param  list<string>  $names
 */
function keptInBucket(array $names): void
{
    $root = test()->root;
    file_put_contents("{$root}/addresses", implode('', array_map(function (string $name) use ($root): string {
        file_put_contents("{$root}/{$name}.sent", (string) gzencode("changes {$name}"));

        return "{$name} file://{$root}/{$name}.sent\n";
    }, $names)));
}

function fetched(string $name): ProcessResult
{
    return Process::run(['bash', test()->root . '/fetch', $name, test()->root . '/got']);
}

test('a rebuild gets the piece it asks for, and hears when there are no more', function (array $names, string $next) {
    keptInBucket($names);

    foreach ($names as $name) {
        expect(fetched($name)->exitCode())->toBe(0)
            ->and(file_get_contents("{$this->root}/got"))->toBe("changes {$name}");
    }

    expect(fetched($next)->exitCode())->toBe(1)
        ->and(trim((string) file_get_contents("{$this->root}/last")))->toBe(last($names));
})->with([
    'names with a letter' => [['00000001000000000000001E', '00000001000000000000001F'], '00000001000000000000002A'],
    'names of digits only' => [['000000090000000000000020', '000000090000000000000021'], '000000090000000000000022'],
    'names of digits only, on the first line of time' => [['000000010000000000000019', '000000010000000000000020'], '000000010000000000000021'],
    'names that start like a large number' => [['000000010000000000000E20', '000000010000000000000E21'], '000000010000000000000E22'],
]);

test('a piece that does not arrive whole stops the rebuild instead of ending it early', function () {
    keptInBucket(['000000010000000000000019']);
    file_put_contents("{$this->root}/000000010000000000000019.sent", 'not zipped');
    expect(fetched('000000010000000000000019')->exitCode())->toBe(200);

    Process::run(['rm', '-f', "{$this->root}/000000010000000000000019.sent", "{$this->root}/log/000000010000000000000019.gz"]);
    expect(fetched('000000010000000000000019')->exitCode())->toBe(200);
});
