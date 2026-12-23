<?php

declare(strict_types=1);

use App\Http\Controllers\ProjectController;
use App\Models\Application;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{team: Team, owner: User, server: Server, projects: list<Project>}
 */
function projectsTabTeam(int $projects, int $unfiled = 0): array
{
    $team = Team::factory()->owned()->create();
    $server = Server::factory()->for($team)->create(['name' => 'web']);
    $made = collect(range(1, $projects))->map(fn(int $n): Project => Project::factory()->for($team)->create(['name' => sprintf('Project %02d', $n)]))->all();
    Application::factory()->for($team)->for($server)->count($unfiled)->sequence(fn($sequence): array => ['name' => sprintf('loose-%02d', $sequence->index + 1)])->create();

    return ['team' => $team, 'owner' => $team->owner->fresh(), 'server' => $server, 'projects' => $made];
}

test('projects come twelve a page by name, with the rest a page away', function () {
    $fleet = projectsTabTeam(ProjectController::PROJECTS_PER_PAGE + 1);

    $this->actingAs($fleet['owner'])->get(route('projects.index'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->has('projects', ProjectController::PROJECTS_PER_PAGE)
        ->where('projects.0.name', 'Project 01')
        ->where('projects.11.name', 'Project 12')
        ->where('projects_pages.from', 1)
        ->where('projects_pages.to', 12)
        ->where('projects_pages.total', 13)
        ->where('projects_pages.newer', null)
        ->where('projects_pages.older', route('projects.index', ['projects_page' => 2])));

    $this->actingAs($fleet['owner'])->get(route('projects.index', ['projects_page' => 2]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->has('projects', 1)
        ->where('projects.0.name', 'Project 13')
        ->where('projects_pages.from', 13)
        ->where('projects_pages.newer', route('projects.index', ['projects_page' => 1]))
        ->where('projects_pages.older', null));
});

test('a page of projects past the end goes to the last page', function () {
    $fleet = projectsTabTeam(ProjectController::PROJECTS_PER_PAGE + 1);

    $this->actingAs($fleet['owner'])->get(route('projects.index', ['projects_page' => 9]))
        ->assertRedirect(route('projects.index', ['projects_page' => 2]));
});

test('paging one list keeps the page of the other', function () {
    $fleet = projectsTabTeam(ProjectController::PROJECTS_PER_PAGE + 1, ProjectController::UNFILED_PER_PAGE + 1);

    $this->actingAs($fleet['owner'])->get(route('projects.index', ['projects_page' => 2, 'page' => 2]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('projects.0.name', 'Project 13')
        ->where('unfiled.0.name', sprintf('loose-%02d', ProjectController::UNFILED_PER_PAGE + 1))
        ->where('projects_pages.newer', route('projects.index', ['page' => 2, 'projects_page' => 1]))
        ->where('unfiled_pages.newer', route('projects.index', ['projects_page' => 2, 'page' => 1]) . '#no-project'));
});

test('a card names its first four apps and counts the rest', function () {
    $fleet = projectsTabTeam(1);
    collect(range(1, 6))->each(fn(int $n) => Application::factory()->for($fleet['team'])->for($fleet['server'])->create(['name' => "shop-{$n}", 'project_id' => $fleet['projects'][0]->id]));

    $this->actingAs($fleet['owner'])->get(route('projects.index'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('projects.0.meta', '6 apps')
        ->where('projects.0.apps', fn($apps): bool => collect($apps)->pluck('name')->all() === ['shop-1', 'shop-2', 'shop-3', 'shop-4'])
        ->where('projects.0.more', 2));
});

test('the projects tab costs the same queries for twelve projects or thirteen, and one app a project or five', function () {
    $queries = function (int $projects, int $apps): int {
        $fleet = projectsTabTeam($projects);
        foreach ($fleet['projects'] as $index => $project) {
            Application::factory()->for($fleet['team'])->for($fleet['server'])->count($apps)->sequence(fn($sequence): array => ['name' => "app-{$index}-{$sequence->index}"])->create(['project_id' => $project->id]);
        }

        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($fleet['owner'])->get(route('projects.index'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page->has('projects', min($projects, ProjectController::PROJECTS_PER_PAGE)));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries(12, 1);

    expect($queries(13, 1))->toBe($queries(12, 1))
        ->and($queries(12, 5))->toBe($queries(12, 1));
});

test('paging one list reloads it and both pagers, not the other list', function () {
    $fleet = projectsTabTeam(ProjectController::PROJECTS_PER_PAGE + 1, ProjectController::UNFILED_PER_PAGE + 1);

    $this->actingAs($fleet['owner'])->get(route('projects.index', ['projects_page' => 2, 'page' => 2]))->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->reloadOnly(['unfiled', 'unfiled_pages', 'projects_pages'], fn(AssertableInertia $reload) => $reload
                ->missing('projects')
                ->where('projects_pages.newer', route('projects.index', ['page' => 2, 'projects_page' => 1])))
            ->reloadOnly(['projects', 'projects_pages', 'unfiled_pages'], fn(AssertableInertia $reload) => $reload
                ->missing('unfiled')
                ->where('projects.0.name', 'Project 13')
                ->where('unfiled_pages.newer', route('projects.index', ['projects_page' => 2, 'page' => 1]) . '#no-project')));
});
