<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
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

test('a page past the end with one server still ends on its form', function (string $name, string $form) {
    $team = Team::factory()->owned()->create();
    $only = Server::factory()->for($team)->create(['status' => ServerStatus::Active]);

    $this->actingAs($team->owner)->get(route($name, ['page' => 2]))->assertRedirect(route($name, ['page' => 1]));
    $this->get(route($name, ['page' => 1]))->assertRedirect(route($form, $only));
})->with([
    'apps' => ['applications.new', 'servers.applications.create'],
    'services' => ['services.new', 'servers.services.create'],
]);

test('a page past the end keeps the project an app is for', function () {
    $team = Team::factory()->owned()->create();
    Server::factory()->for($team)->count(2)->create(['status' => ServerStatus::Active]);
    $project = Project::factory()->for($team)->create();

    $this->actingAs($team->owner)->get(route('applications.new', ['project' => $project->id, 'page' => 5]))
        ->assertRedirect(route('applications.new', ['project' => $project->id, 'page' => 1]));
});

test('each server counts only what the person may see on it', function (string $name, string $model, string $meta) {
    $team = Team::factory()->owned()->create();
    $one = Server::factory()->for($team)->create(['name' => 'one', 'status' => ServerStatus::Active]);
    Server::factory()->for($team)->create(['name' => 'two', 'status' => ServerStatus::Active]);
    $developer = User::factory()->create();
    $team->members()->attach($developer, ['role' => TeamRole::Developer->value, 'sees_everything' => false]);
    $admin = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value, 'sees_everything' => true]);
    $model::factory()->for($team)->for($one)->create(['created_by' => $team->owner->id]);
    $model::factory()->for($team)->for($one)->create(['created_by' => $developer->id]);

    $this->actingAs($admin->fresh())->get(route($name))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('servers.0.name', 'one')->where('servers.0.meta', $meta));
})->with([
    'apps' => ['applications.new', Application::class, '1 app'],
    'services' => ['services.new', Service::class, '1 service'],
]);
