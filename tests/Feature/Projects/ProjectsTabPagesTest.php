<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Http\Controllers\ProjectController;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Teams\TeamAccess;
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

test('pager links leave Create a project behind, so it opens only once', function () {
    $fleet = projectsTabTeam(ProjectController::PROJECTS_PER_PAGE + 1, ProjectController::UNFILED_PER_PAGE + 1);

    $this->actingAs($fleet['owner'])->get(route('projects.index', ['create' => 1]))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('projects_pages.older', route('projects.index', ['projects_page' => 2]))
        ->where('unfiled_pages.older', route('projects.index', ['page' => 2]) . '#no-project')
        ->where('projects_pages', fn($pages): bool => !str_contains(json_encode($pages), 'create'))
        ->where('unfiled_pages', fn($pages): bool => !str_contains(json_encode($pages), 'create')));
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

test('the projects tab builds its cards in the same queries for one project or twelve', function () {
    $queries = function (int $projects): int {
        $fleet = projectsTabTeam($projects);
        foreach ($fleet['projects'] as $index => $project) {
            $application = Application::factory()->for($fleet['team'])->for($fleet['server'])->create(['name' => "app-{$index}", 'project_id' => $project->id]);
            Deployment::factory()->for($application)->succeeded()->create();
            ManagedDatabase::factory()->for($fleet['team'])->for($fleet['server'])->create(['name' => "db_{$index}", 'project_id' => $project->id]);
        }

        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($fleet['owner'])->get(route('projects.index'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
            ->has('projects', $projects)
            ->where('projects.0.meta', '1 app · 1 database')
            ->where('projects.0.latest.application', 'app-0'));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries(1);

    expect($queries(ProjectController::PROJECTS_PER_PAGE))->toBe($queries(1));
});

/**
 * @return array{fleet: array{team: Team, owner: User, server: Server, projects: list<Project>}, alpha: list<Application>, beta: list<Application>}
 */
function projectsTabTwoProjects(): array
{
    $fleet = projectsTabTeam(2);
    $make = fn(Project $project, string $name): Application => Application::factory()->for($fleet['team'])->for($fleet['server'])->create(['name' => $name, 'project_id' => $project->id]);
    $alpha = array_map(fn(string $name): Application => $make($fleet['projects'][0], $name), ['a-1', 'a-2', 'a-3', 'a-4', 'a-5']);
    $beta = array_map(fn(string $name): Application => $make($fleet['projects'][1], $name), ['b-1', 'b-2']);
    ManagedDatabase::factory()->for($fleet['team'])->for($fleet['server'])->create(['name' => 'b_db', 'project_id' => $fleet['projects'][1]->id]);
    Deployment::factory()->for($alpha[4])->create(['created_at' => now()->subHour()]);
    Deployment::factory()->for($beta[0])->create(['created_at' => now()->subHours(2)]);
    Deployment::factory()->for($beta[1])->create(['created_at' => now()->subHours(3)]);

    return ['fleet' => $fleet, 'alpha' => $alpha, 'beta' => $beta];
}

test('each card on a page names, counts and dates only its own apps', function () {
    $made = projectsTabTwoProjects();

    $this->actingAs($made['fleet']['owner'])->get(route('projects.index'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('projects.0.meta', '5 apps')
        ->where('projects.0.apps', fn($apps): bool => collect($apps)->pluck('name')->all() === ['a-1', 'a-2', 'a-3', 'a-4'])
        ->where('projects.0.more', 1)
        ->where('projects.0.latest.application', 'a-5')
        ->where('projects.1.meta', '2 apps · 1 database')
        ->where('projects.1.apps', fn($apps): bool => collect($apps)->pluck('name')->all() === ['b-1', 'b-2'])
        ->where('projects.1.more', 0)
        ->where('projects.1.latest.application', 'b-1'));
});

test('each card on a page shows only what someone it is shared with in part may see', function () {
    $made = projectsTabTwoProjects();
    $team = $made['fleet']['team'];
    $admin = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value, 'sees_everything' => false]);
    app(TeamAccess::class)->sync($team, $admin, false, [], [], array_map(fn(Project $project): string => $project->id, $made['fleet']['projects']), [], [$made['alpha'][0]->id, $made['beta'][0]->id]);

    $this->actingAs($admin->fresh())->get(route('projects.index'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->where('projects.0.meta', '4 apps')
        ->where('projects.0.apps', fn($apps): bool => collect($apps)->pluck('name')->all() === ['a-2', 'a-3', 'a-4', 'a-5'])
        ->where('projects.0.more', 0)
        ->where('projects.0.latest.application', 'a-5')
        ->where('projects.1.meta', '1 app · 1 database')
        ->where('projects.1.apps', fn($apps): bool => collect($apps)->pluck('name')->all() === ['b-2'])
        ->where('projects.1.latest.application', 'b-2'));
});

test('a card shows a developer their own apps and what is shared, never another developer\'s', function () {
    $made = projectsTabTwoProjects();
    $team = $made['fleet']['team'];
    [$developer, $other] = array_map(function (): User {
        return User::factory()->create();
    }, [1, 2]);
    foreach ([$developer, $other] as $person) {
        $team->members()->attach($person, ['role' => TeamRole::Developer->value, 'sees_everything' => false]);
    }
    $developer->forceFill(['current_team_id' => $team->id])->save();
    $made['alpha'][0]->forceFill(['created_by' => $developer->id])->save();
    $made['alpha'][4]->forceFill(['created_by' => $other->id])->save();
    Deployment::factory()->for($made['alpha'][1])->create(['created_at' => now()->subHours(5)]);
    app(TeamAccess::class)->sync($team, $developer, false, [], [], [$made['fleet']['projects'][0]->id]);

    $this->actingAs($developer->fresh())->get(route('projects.index'))->assertOk()->assertInertia(fn(AssertableInertia $page) => $page
        ->has('projects', 1)
        ->where('projects.0.meta', '4 apps')
        ->where('projects.0.apps', fn($apps): bool => collect($apps)->pluck('name')->all() === ['a-1', 'a-2', 'a-3', 'a-4'])
        ->where('projects.0.more', 0)
        ->where('projects.0.latest.application', 'a-2'));
});

test('a card links its newest deploy without a lookup for each server it sits on', function () {
    $queries = function (int $projects): int {
        $fleet = projectsTabTeam($projects);
        $admin = User::factory()->create(['current_team_id' => $fleet['team']->id]);
        $fleet['team']->members()->attach($admin, ['role' => TeamRole::Admin->value, 'sees_everything' => false]);
        foreach ($fleet['projects'] as $index => $project) {
            $server = Server::factory()->for($fleet['team'])->create(['name' => "box-{$index}"]);
            Deployment::factory()->for(Application::factory()->for($fleet['team'])->for($server)->create(['name' => "app-{$index}", 'project_id' => $project->id]))->create();
        }
        app(TeamAccess::class)->sync($fleet['team'], $admin, false, [], [], array_map(fn(Project $project): string => $project->id, $fleet['projects']));
        $count = 0;

        $this->actingAs($admin->fresh())->get(route('projects.index'))->assertOk()->assertInertia(function (AssertableInertia $page) use ($projects, &$count): void {
            app()->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page->reloadOnly(['projects', 'projects_pages', 'unfiled_pages'], function (AssertableInertia $reload) use ($projects, &$count): void {
                $count = count(DB::getQueryLog());
                $reload->has('projects', $projects)->where('projects.0.latest.application', 'app-0');
            });
            DB::disableQueryLog();
        });

        return $count;
    };
    $queries(1);

    expect($queries(3))->toBe($queries(1));
});

test('paging the No project list does not build the project cards', function () {
    $fleet = projectsTabTeam(2, ProjectController::UNFILED_PER_PAGE + 1);
    $cards = fn(): int => collect(DB::getQueryLog())->filter(fn(array $query): bool => preg_match('/partition by [`"]?project_id/i', $query['query']) === 1)->count();

    DB::enableQueryLog();
    $this->actingAs($fleet['owner'])->get(route('projects.index'))->assertOk()->assertInertia(function (AssertableInertia $page) use ($cards): void {
        expect($cards())->toBe(1);
        DB::flushQueryLog();
        $page->reloadOnly(['unfiled', 'unfiled_pages', 'projects_pages'], fn() => expect($cards())->toBe(0));
        DB::flushQueryLog();
        $page->reloadOnly(['projects', 'projects_pages', 'unfiled_pages'], fn() => expect($cards())->toBe(1));
    });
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
