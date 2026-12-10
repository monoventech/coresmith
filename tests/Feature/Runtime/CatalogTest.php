<?php

declare(strict_types=1);

use App\Models\RuntimeRelease;
use App\Services\Runtime\Catalog;

test('lines are listed newest first', function () {
    expect(array_column(app(Catalog::class)->lines('php'), 'line'))->toBe(['8.6', '8.5', '8.4', '8.3', '8.2', '8.1'])
        ->and(array_column(app(Catalog::class)->lines('nodejs'), 'line'))->toBe(['26', '24', '22', '20']);
});

test('php and ruby are tracked by minor version, node, bun and deno by major', function () {
    $catalog = app(Catalog::class);

    expect($catalog->lineOf('php', '8.4.25'))->toBe('8.4')
        ->and($catalog->lineOf('ruby', '3.3.12'))->toBe('3.3')
        ->and($catalog->lineOf('nodejs', '24.21.0'))->toBe('24')
        ->and($catalog->lineOf('nodejs', 'v22.16.0'))->toBe('22')
        ->and($catalog->lineOf('bun', '1.4.2'))->toBe('1')
        ->and($catalog->lineOf('php', 'nightly'))->toBeNull();
});

test('each runtime names its recommended line, its newest and its oldest', function () {
    $catalog = app(Catalog::class);

    expect($catalog->recommendedLine('php'))->toBe('8.5')
        ->and($catalog->recommendedLine('nodejs'))->toBe('24')
        ->and($catalog->newestLine('nodejs'))->toBe('26')
        ->and($catalog->oldestLine('php'))->toBe('8.1')
        ->and($catalog->range('php'))->toBe('8.1–8.6')
        ->and($catalog->range('bun'))->toBe('1');
});

test('the newest patch of each line is what gets installed', function () {
    expect(app(Catalog::class)->versions('php'))->toBe(['8.6.0', '8.5.10', '8.4.25', '8.3.33', '8.2.33', '8.1.34'])
        ->and(app(Catalog::class)->line('ruby', '3.3'))->toBe(['line' => '3.3', 'latest' => '3.3.12', 'active_until' => '2026-03-31', 'eol_at' => '2027-03-31'])
        ->and(app(Catalog::class)->line('ruby', '2.7'))->toBeNull();
});

test('every runtime Coresmith installs has a label and at least one line', function (string $runtime) {
    expect(app(Catalog::class)->label($runtime))->not->toBe($runtime)
        ->and(app(Catalog::class)->lines($runtime))->not->toBe([]);
})->with(Catalog::RUNTIMES);

function catalogStore(string $runtime, string $line, string ...$versions): void
{
    foreach ($versions as $version) {
        RuntimeRelease::query()->create(['runtime' => $runtime, 'version' => $version, 'line' => $line]);
    }
}

test('the newest patch of a line follows the releases Coresmith has read', function () {
    catalogStore('ruby', '4.0', '4.0.8', '4.0.10');

    expect(app(Catalog::class)->line('ruby', '4.0')['latest'])->toBe('4.0.10')
        ->and(app(Catalog::class)->lines('ruby')[0]['latest'])->toBe('4.0.10')
        ->and(app(Catalog::class)->versions('ruby')[0])->toBe('4.0.10');
});

test('a release older than the listed one never lowers the newest patch', function () {
    catalogStore('ruby', '4.0', '4.0.5');

    expect(app(Catalog::class)->line('ruby', '4.0')['latest'])->toBe('4.0.7');
});

test('a line lists every version Coresmith can install there, newest first', function () {
    catalogStore('ruby', '4.0', '4.0.8', '4.0.10', '4.0.9');

    expect(app(Catalog::class)->releases('ruby', '4.0'))->toBe(['4.0.10', '4.0.9', '4.0.8', '4.0.7'])
        ->and(app(Catalog::class)->releases('ruby', '3.4'))->toBe(['3.4.10'])
        ->and(app(Catalog::class)->releases('ruby', '2.7'))->toBe([]);
});

test('releases of a line Coresmith does not list yet stay out of its lines', function () {
    catalogStore('ruby', '4.1', '4.1.0');

    expect(array_column(app(Catalog::class)->lines('ruby'), 'line'))->toBe(['4.0', '3.4', '3.3', '3.2'])
        ->and(app(Catalog::class)->releases('ruby', '4.1'))->toBe([]);
});

test('the listed lines come from Coresmith itself, newest first', function () {
    expect(app(Catalog::class)->listedLines('java'))->toBe(['25', '21', '17']);
});
