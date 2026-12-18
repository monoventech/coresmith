<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\Team;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Panel\ServerChoice;
use Inertia\Testing\AssertableInertia;

test('a long list of servers pages by name, and a page past the end goes to the last one', function (string $name, string $component) {
    $team = Team::factory()->owned()->create();
    Server::factory()->for($team)->count(ServerChoice::PER_PAGE + 1)->sequence(fn($sequence): array => ['name' => sprintf('box-%02d', $sequence->index)])->create(['status' => ServerStatus::Active]);

    $this->actingAs($team->owner)->get(route($name))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->component($component)
            ->has('servers', ServerChoice::PER_PAGE)
            ->where('servers.0.name', 'box-00')
            ->where('pages.total', ServerChoice::PER_PAGE + 1)
            ->where('pages.older', route($name, ['page' => 2])));

    $this->get(route($name, ['page' => 2]))->assertInertia(fn(AssertableInertia $page) => $page->has('servers', 1)->where('servers.0.name', 'box-50'));
    $this->get(route($name, ['page' => 3]))->assertRedirect(route($name, ['page' => 2]));
})->with([
    'apps' => ['applications.new', 'applications/ChooseServer'],
    'services' => ['services.new', 'services/ChooseServer'],
]);

test('a server is left out only while it is being destroyed', function (string $type, bool $failed, bool $offered) {
    $team = Team::factory()->owned()->create();
    Server::factory()->for($team)->create(['name' => 'calm', 'status' => ServerStatus::Active]);
    Server::factory()->for($team)->create(['name' => 'steady', 'status' => ServerStatus::Active]);
    $busy = Server::factory()->for($team)->create(['name' => 'busy', 'status' => ServerStatus::Active]);
    CloudTask::start($busy, $type, 'working');

    if ($failed) {
        CloudTask::fail($busy, 'The provider refused.');
    }

    $this->actingAs($team->owner)->get(route('services.new'))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('servers', fn($servers): bool => collect($servers)->pluck('name')->all() === ($offered ? ['busy', 'calm', 'steady'] : ['calm', 'steady'])));
})->with([
    'being destroyed' => [CloudTask::DESTROY, false, false],
    'whose destroy failed' => [CloudTask::DESTROY, true, true],
    'being resized' => [CloudTask::RESIZE, false, true],
]);
