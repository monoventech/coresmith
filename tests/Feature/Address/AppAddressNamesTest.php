<?php

declare(strict_types=1);

use App\Models\Application;
use App\Models\Server;
use App\Models\Team;
use App\Services\Address\AppAddressNames;
use App\Services\Address\ReservedNames;

function appAddressNamesApp(string $name, string $team = 'monoven'): Application
{
    $owner = Team::factory()->create(['slug' => $team]);
    $server = Server::factory()->for($owner)->create();

    return Application::factory()->for($owner)->for($server)->create(['name' => $name]);
}

/**
 * @param  list<string>  $names
 */
function appAddressNamesReserve(array $names): void
{
    app()->instance(ReservedNames::class, new class($names) implements ReservedNames
    {
        /**
         * @param  list<string>  $names
         */
        public function __construct(private readonly array $names) {}

        public function names(): array
        {
            return $this->names;
        }
    });
}

test('a label is the name slugged, whatever the name holds', function (string $name, string $label) {
    expect(AppAddressNames::label($name))->toBe($label);
})->with([
    'spaces' => ['My Blog', 'my-blog'],
    'dots, as handles drop them' => ['app.coresmith.io', 'appcoresmithio'],
    'underscores' => ['shop_front', 'shop-front'],
    'accents' => ['Café Crème', 'cafe-creme'],
    'ends trimmed' => ['--Atlas--', 'atlas'],
]);

test('a label never runs past 63 characters', function () {
    expect(strlen(AppAddressNames::label(str_repeat('long name ', 20))))->toBeLessThanOrEqual(63);
});

test("an app's label is its name, slugged, and nothing else", function (string $name, ?string $label) {
    expect(app(AppAddressNames::class)->for(appAddressNamesApp($name)))->toBe($label);
})->with([
    'one word' => ['Blog', 'blog'],
    'spaces and capitals' => ['Shop Front', 'shop-front'],
    'dots' => ['app.coresmith.io', 'appcoresmithio'],
    'no letters or numbers' => ['!!!', null],
]);

test('a long name is cut to 63 characters without a trailing hyphen', function () {
    $label = app(AppAddressNames::class)->for(appAddressNamesApp(str_repeat('a', 62) . ' b'));

    expect(strlen((string) $label))->toBeLessThanOrEqual(63)
        ->and((string) $label)->not->toEndWith('-');
});

test('mail and the other service names are never handed out, in any edition', function (string $label) {
    expect(app(AppAddressNames::class)->refused($label))->toBeTrue();
})->with(['www', 'mail', 'smtp', 'autodiscover', 'vpn']);

test('self-hosted leaves every other name to the owner', function (string $label) {
    expect(app(AppAddressNames::class)->refused($label))->toBeFalse();
})->with(['app', 'admin', 'coresmith-test', 'jo']);

test("on Cloud, Coresmith's own names and team addresses' reserved words are refused", function (string $label) {
    config(['coresmith.edition' => 'cloud']);

    expect(app(AppAddressNames::class)->refused($label))->toBeTrue();
})->with(['app', 'admin', 'api', 'dev', 'staging', 'status', 'my-coresmith', 'monoven-tools']);

test('on Cloud, a reserved name refuses a label when it is the whole label or one of its parts', function () {
    config(['coresmith.edition' => 'cloud']);
    appAddressNamesReserve(['jo', 'Jane Doe']);
    $names = app(AppAddressNames::class);

    expect($names->refused('jo'))->toBeTrue()
        ->and($names->refused('jo-blog'))->toBeTrue()
        ->and($names->refused('my-jane-doe-shop'))->toBeTrue()
        ->and($names->refused('john'))->toBeFalse()
        ->and($names->refused('enjoy'))->toBeFalse();
});

test('on Cloud, profanity from the word list is refused as a part, and the worst words anywhere', function () {
    config(['coresmith.edition' => 'cloud']);
    $names = app(AppAddressNames::class);

    expect($names->refused('shit-show'))->toBeTrue()
        ->and($names->refused('superfuckingblog'))->toBeTrue()
        ->and($names->refused('classic-cars'))->toBeFalse()
        ->and($names->refused('assets'))->toBeFalse();
});

test('on Cloud, an app whose name is reserved or kept out gets no label', function (string $name) {
    config(['coresmith.edition' => 'cloud']);
    appAddressNamesReserve(['jo']);

    expect(app(AppAddressNames::class)->for(appAddressNamesApp($name)))->toBeNull();
})->with(['Jo', 'Jo Blog', 'Admin', 'Monoven Tools']);

test('self-hosted ignores reserved names', function () {
    appAddressNamesReserve(['jo']);

    expect(app(AppAddressNames::class)->refused('jo'))->toBeFalse();
});

test('nothing beyond the shipped lists is reserved until something supplies names', function () {
    expect(app(ReservedNames::class)->names())->toBe([]);
});

test('a name counts as part of a label only as whole words between hyphens', function (string $label, string $name, bool $contains) {
    expect(AppAddressNames::contains($label, $name))->toBe($contains);
})->with([
    'the whole label' => ['orbit', 'orbit', true],
    'one part' => ['my-orbit-shop', 'orbit', true],
    'two words' => ['my-jane-doe-shop', 'jane-doe', true],
    'inside a word' => ['orbitx', 'orbit', false],
    'across a word' => ['jane-does', 'jane-doe', false],
]);
