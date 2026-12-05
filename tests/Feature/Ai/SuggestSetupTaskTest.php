<?php

declare(strict_types=1);

use App\Enums\AiTask;
use App\Exceptions\AiBriefMissing;
use App\Models\AiRequest;
use App\Models\Server;
use App\Models\Team;
use App\Services\Ai\Brief;
use App\Services\Ai\Tasks\SuggestSetupTask;
use App\Services\Detection\DetectionStore;
use App\Services\Detection\RepositoryAccess;
use App\Services\Detection\RepositoryRead;
use App\Services\Runtime\RepositoryFacts;
use Tests\Support\AiFixtures;

function suggestSetupBrief(): Brief
{
    return new Brief("package.json\n...", context: [
        'fields' => ['framework' => 'Coresmith found two frameworks.', 'web_directory' => 'There is no public folder.'],
        'options' => ['framework' => ['nextjs', 'nuxt']],
        'type' => 'js',
        'files' => ['package.json' => "{\n  \"name\": \"shop\",\n  \"scripts\": {\n    \"build\": \"nuxt build\"\n  }\n}"],
    ]);
}

it('refuses a suggestion that names a file it was not sent', function () {
    $answer = app(SuggestSetupTask::class)->check(['suggestions' => [
        ['field' => 'framework', 'value' => 'nuxt', 'file' => 'nuxt.config.ts', 'why' => 'It has a Nuxt config.'],
    ]], suggestSetupBrief());

    expect($answer)->toBeNull();
});

it('finds the line in the file the value came from', function () {
    $answer = app(SuggestSetupTask::class)->check(['suggestions' => [
        ['field' => 'framework', 'value' => 'nuxt', 'file' => 'package.json', 'why' => 'The build script runs nuxt build.'],
    ]], suggestSetupBrief());

    expect($answer['suggestions'])->toBe([['field' => 'framework', 'value' => 'nuxt', 'file' => 'package.json', 'line' => 4, 'why' => 'The build script runs nuxt build.']]);
});

it('runs a suggested value through the field rules', function (string $field, string $value) {
    $answer = app(SuggestSetupTask::class)->check(['suggestions' => [
        ['field' => $field, 'value' => $value, 'file' => 'package.json', 'why' => 'Because.'],
    ]], suggestSetupBrief());

    expect($answer)->toBeNull();
})->with([
    'a framework that is not offered' => ['framework', 'remix'],
    'a folder that climbs out' => ['web_directory', '../../etc'],
    'a folder with a command in it' => ['web_directory', 'public; rm -rf /'],
    'a field nobody asked about' => ['type', 'php'],
]);

function suggestSetupRequest(array $fields, ?string $detection = null): AiRequest
{
    $team = Team::factory()->owned()->create();
    $server = Server::factory()->for($team)->create();
    $files = ['package.json' => '{"name":"shop","dependencies":{"next":"15.0.0","nuxt":"4.0.0"}}', ...collect(range(1, 7))->mapWithKeys(fn(int $n): array => ["config/part{$n}.json" => '{"part":' . $n . '}'])->all()];
    $read = new RepositoryRead(new RepositoryFacts($files, ['package-lock.json'], [], array_keys($files), [], true));
    $id = app(DetectionStore::class)->put($team->owner, $server, RepositoryAccess::public('https://github.com/acme/shop'), 'main', '/', $read);
    $request = AiFixtures::request($server, AiTask::SuggestSetup, ['detection' => $detection ?? $id, 'fields' => $fields], $team);
    $request->update(['user_id' => $team->owner_id]);

    return $request->fresh();
}

it('sends the stuck fields with their reasons and at most six files', function () {
    $brief = app(SuggestSetupTask::class)->brief(suggestSetupRequest(['framework', 'type']));

    expect($brief->text)->toContain('next is in package.json')->toContain('File package.json:')->toContain('package-lock.json')
        ->and(array_keys($brief->context['fields']))->toBe(['framework'])
        ->and($brief->context['files'])->toHaveCount(6)
        ->and(array_key_first($brief->context['files']))->toBe('package.json');
});

it('says when the repository read has expired', function () {
    expect(fn() => app(SuggestSetupTask::class)->brief(suggestSetupRequest(['framework'], str_repeat('a', 32))))->toThrow(AiBriefMissing::class, 'read_expired');
});
