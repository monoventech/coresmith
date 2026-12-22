<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\Panel\ExplorerPresenter;
use App\Services\Teams\TeamAccess;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

function explorerMember(Team $team, TeamRole $role = TeamRole::Admin, bool $everything = false): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value, 'sees_everything' => $everything]);

    return $user->fresh();
}

/**
 * @return array<string, mixed>
 */
function explorerFleet(Team $team): array
{
    $web = Server::factory()->for($team)->create(['name' => 'web', 'created_at' => now()->subMinutes(2)]);
    $db = Server::factory()->for($team)->create(['name' => 'db', 'created_at' => now()->subMinute()]);
    $storefront = Project::factory()->for($team)->create(['name' => 'Storefront']);

    return [
        'web' => $web,
        'db' => $db,
        'storefront' => $storefront,
        'shop' => Application::factory()->for($team)->for($web)->create(['name' => 'shop', 'project_id' => $storefront->id, 'tags' => ['production']]),
        'shopStaging' => Application::factory()->for($team)->for($db)->create(['name' => 'shop-staging', 'project_id' => $storefront->id, 'tags' => ['staging']]),
        'blog' => Application::factory()->for($team)->for($web)->create(['name' => 'blog']),
        'shopDb' => ManagedDatabase::factory()->for($team)->for($web)->create(['name' => 'shop_db', 'project_id' => $storefront->id]),
        'stagingDb' => ManagedDatabase::factory()->for($team)->for($db)->create(['name' => 'staging_db', 'project_id' => $storefront->id]),
        'blogDb' => ManagedDatabase::factory()->for($team)->for($web)->create(['name' => 'blog_db']),
    ];
}

/**
 * @return array<string, mixed>
 */
function explorerFor(User $user, Team $team): array
{
    app()->forgetScopedInstances();

    return app(ExplorerPresenter::class)->present($user, $team);
}

test('the owner sees every project with its apps and databases, the other apps and every server', function () {
    $team = Team::factory()->owned()->create(['name' => 'Monoven Ltd']);
    $fleet = explorerFleet($team);

    $explorer = explorerFor($team->owner, $team);
    $storefront = $explorer['projects'][0];

    expect($explorer['team'])->toBe(['name' => 'Monoven Ltd', 'detail' => 'Owner · 1 person'])
        ->and($explorer['projects'])->toHaveCount(1)
        ->and($storefront)->toMatchArray(['name' => 'Storefront', 'href' => route('projects.show', $fleet['storefront']), 'deploying' => false])
        ->and(collect($storefront['apps'])->map(fn(array $app): array => [$app['name'], $app['tags']])->all())->toBe([['shop', ['production']], ['shop-staging', ['staging']]])
        ->and(collect($storefront['databases'])->pluck('name')->all())->toBe(['shop_db', 'staging_db'])
        ->and($storefront['apps'][0])->toMatchArray(['server' => 'web', 'href' => route('servers.applications.show', [$fleet['web'], $fleet['shop']])])
        ->and($storefront['databases'][0]['href'])->toBe(route('servers.databases.show', [$fleet['web'], $fleet['shopDb']]))
        ->and(collect($explorer['unfiled'])->pluck('name')->all())->toBe(['blog'])
        ->and(collect($explorer['servers'])->pluck('name')->all())->toBe(['web', 'db'])
        ->and($explorer['servers'][0]['href'])->toBe(route('servers.show', $fleet['web']))
        ->and($explorer['running'])->toBeNull()
        ->and($explorer['can'])->toBe(['createProject' => true, 'createServer' => true, 'createApplication' => true, 'createService' => true]);
});

test('a member a project is shared with in part sees what is shared and no servers', function () {
    $team = Team::factory()->owned()->create();
    $fleet = explorerFleet($team);
    $member = explorerMember($team);
    app(TeamAccess::class)->sync($team, $member, false, [], [], [$fleet['storefront']->id], [], [$fleet['shop']->id], [$fleet['shopDb']->id]);

    $explorer = explorerFor($member, $team);

    expect(collect($explorer['projects'])->pluck('name')->all())->toBe(['Storefront'])
        ->and(collect($explorer['projects'][0]['apps'])->pluck('name')->all())->toBe(['shop-staging'])
        ->and(collect($explorer['projects'][0]['databases'])->pluck('name')->all())->toBe(['staging_db'])
        ->and($explorer['unfiled'])->toBe([])
        ->and($explorer['servers'])->toBe([]);
});

test('a member narrowed to a server sees it and its apps, with apps of projects they cannot open among the other apps', function () {
    $team = Team::factory()->owned()->create();
    $fleet = explorerFleet($team);
    $member = explorerMember($team);
    app(TeamAccess::class)->grant($team, $member, $fleet['web']);

    $explorer = explorerFor($member, $team);

    expect($explorer['projects'])->toBe([])
        ->and(collect($explorer['unfiled'])->pluck('name')->all())->toBe(['blog', 'shop'])
        ->and(collect($explorer['servers'])->pluck('name')->all())->toBe(['web']);
});

test('a project nobody shared with the member is left out, and one shared with everything held back shows empty', function () {
    $team = Team::factory()->owned()->create();
    $fleet = explorerFleet($team);
    Project::factory()->for($team)->create(['name' => 'Atlas']);
    $member = explorerMember($team);

    expect(explorerFor($member, $team)['projects'])->toBe([]);

    app(TeamAccess::class)->sync($team, $member, false, [], [], [$fleet['storefront']->id], [], [$fleet['shop']->id, $fleet['shopStaging']->id], [$fleet['shopDb']->id, $fleet['stagingDb']->id]);

    $explorer = explorerFor($member, $team);

    expect(collect($explorer['projects'])->pluck('name')->all())->toBe(['Storefront'])
        ->and($explorer['projects'][0]['apps'])->toBe([])
        ->and($explorer['projects'][0]['databases'])->toBe([]);
});

test('each row carries the first thing that needs attention about it, and a database says whether it was created', function () {
    $team = Team::factory()->owned()->create();
    $fleet = explorerFleet($team);
    $fleet['db']->forceFill(['status' => ServerStatus::Disconnected])->save();
    $fleet['shopDb']->forceFill(['status' => ManagedDatabase::FAILED])->save();
    $fleet['stagingDb']->forceFill(['status' => ManagedDatabase::CREATING])->save();
    Deployment::factory()->for($fleet['blog'])->create(['status' => DeploymentStatus::Failed]);

    $explorer = explorerFor($team->owner, $team);
    [$shopDb, $stagingDb] = $explorer['projects'][0]['databases'];
    $servers = collect($explorer['servers'])->keyBy('name');

    expect($shopDb)->toMatchArray(['state' => ['key' => 'failed', 'label' => 'Not created', 'tone' => 'destructive'], 'alert' => ['severity' => 'critical', 'summary' => 'not created']])
        ->and($stagingDb)->toMatchArray(['state' => ['key' => 'creating', 'label' => 'Creating', 'tone' => 'accent'], 'alert' => null])
        ->and($explorer['unfiled'][0])->toMatchArray(['name' => 'blog', 'alert' => ['severity' => 'warning', 'summary' => 'last deploy failed']])
        ->and($explorer['projects'][0]['apps'][0]['alert'])->toBeNull()
        ->and($servers['db']['alert'])->toBe(['severity' => 'critical', 'summary' => 'unreachable'])
        ->and($servers['web']['alert'])->toBeNull();
});

test('a running deploy shows its app, server, phase states and link', function () {
    $team = Team::factory()->owned()->create();
    $fleet = explorerFleet($team);
    $deployment = Deployment::factory()->for($fleet['shop'], 'application')->create([
        'status' => DeploymentStatus::Running,
        'started_at' => now()->subMinute(),
        'log' => "[10:00:00] clone: cloning the release\n[10:00:04] deps: composer install\n",
    ]);

    $explorer = explorerFor($team->owner, $team);

    expect($explorer['running'])->toMatchArray([
        'application' => 'shop',
        'server' => 'web',
        'href' => route('servers.applications.deployments.show', [$fleet['web'], $fleet['shop'], $deployment]),
        'phase' => 'installing dependencies',
        'states' => ['done', 'running', 'pending', 'pending', 'pending', 'pending'],
        'more' => 0,
    ])->and($explorer['projects'][0]['deploying'])->toBeTrue();
});

test('a cloud team with no plan yet shows the role instead', function () {
    config(['coresmith.edition' => 'cloud']);
    $team = Team::factory()->owned()->create();

    expect(explorerFor($team->owner, $team)['team']['detail'])->toBe('Owner · 1 person');
});

test('what a member may create follows their role', function () {
    $team = Team::factory()->owned()->create();
    explorerFleet($team);
    $member = explorerMember($team, TeamRole::Member, everything: true);

    expect(explorerFor($member, $team)['can'])->toBe(['createProject' => false, 'createServer' => false, 'createApplication' => false, 'createService' => false]);
});

test('the explorer costs the same queries for one app as for five', function () {
    $queries = function (int $apps): int {
        $team = Team::factory()->owned()->create();
        $server = Server::factory()->for($team)->create();
        $project = Project::factory()->for($team)->create();
        Application::factory()->count($apps)->for($team)->for($server)->create(['project_id' => $project->id]);
        Application::factory()->count($apps)->for($team)->for($server)->create();
        ManagedDatabase::factory()->count($apps)->for($team)->for($server)->create(['project_id' => $project->id]);

        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ExplorerPresenter::class)->present($team->owner, $team);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queries(5))->toBe($queries(1));
});

test('the explorer looks up no server one at a time, however many servers its apps, databases and services are on', function () {
    $queries = function (int $servers): int {
        $team = Team::factory()->owned()->create();
        $project = Project::factory()->for($team)->create();
        collect(range(1, $servers))->each(function () use ($team, $project) {
            $server = Server::factory()->for($team)->create();
            Application::factory()->for($team)->for($server)->create(['project_id' => $project->id]);
            Application::factory()->for($team)->for($server)->create();
            ManagedDatabase::factory()->for($team)->for($server)->create(['project_id' => $project->id]);
            Service::factory()->for($team)->for($server)->create();
        });

        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ExplorerPresenter::class)->present($team->owner, $team);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queries(5))->toBe($queries(1));
});

test('a page and its explorer read the fleet once between them', function (string $page, ?string $rows) {
    $team = Team::factory()->owned()->create();
    explorerFleet($team);
    Server::query()->where('team_id', $team->id)->update(['status' => ServerStatus::Active]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $this->actingAs($team->owner)->get(route($page))->assertOk();
    DB::disableQueryLog();

    if ($rows !== null) {
        $response->assertInertia(fn(AssertableInertia $inertia) => $inertia->has($rows, 2));
    }

    expect(collect(DB::getQueryLog())->filter(fn(array $query): bool => preg_match('/from ["`]servers["`].*order by ["`]created_at["`] asc, ["`]name["`] asc/', $query['query']) === 1)->count())->toBe(1);
})->with([
    'the Fleet page' => ['dashboard', null],
    'Projects' => ['projects.index', null],
    'Add an app' => ['applications.new', 'servers'],
    'Add a service' => ['services.new', 'servers'],
]);

test("the explorer looks up no server one at a time for someone who sees a project's apps and databases but not their servers", function () {
    $queries = function (int $servers): int {
        $team = Team::factory()->owned()->create();
        $developer = explorerMember($team, TeamRole::Developer);
        $project = Project::factory()->for($team)->create();
        collect(range(1, $servers))->each(function () use ($team, $project) {
            Application::factory()->for($team)->for(Server::factory()->for($team))->create(['project_id' => $project->id]);
            ManagedDatabase::factory()->for($team)->for(Server::factory()->for($team))->create(['project_id' => $project->id]);
        });
        app(TeamAccess::class)->grant($team, $developer, $project);

        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $explorer = app(ExplorerPresenter::class)->present($developer, $team);
        DB::disableQueryLog();

        expect($explorer['servers'])->toBe([])
            ->and($explorer['projects'][0]['apps'])->toHaveCount($servers)
            ->and($explorer['projects'][0]['databases'])->toHaveCount($servers);

        return count(DB::getQueryLog());
    };

    expect($queries(5))->toBe($queries(1));
});

test('the Fleet page looks up no server one at a time for what needs attention', function () {
    $team = Team::factory()->owned()->create();
    collect(range(1, 3))->each(function (int $n) use ($team) {
        $server = Server::factory()->for($team)->create(['name' => "web-{$n}"]);
        $application = Application::factory()->for($team)->for($server)->create();
        Deployment::factory()->for($application)->create(['status' => DeploymentStatus::Failed]);
    });

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->actingAs($team->owner)->get(route('dashboard'))->assertOk()->assertInertia(fn(AssertableInertia $inertia) => $inertia->has('explorer.attention', 3));
    DB::disableQueryLog();

    expect(collect(DB::getQueryLog())->filter(fn(array $query): bool => preg_match('/select ["`]handle["`] from ["`]servers["`] where/', $query['query']) === 1)->count())->toBe(0);
});

test('the shared prop carries the explorer for a member and nothing for a guest', function () {
    $team = Team::factory()->owned()->create(['name' => 'Monoven Ltd']);
    explorerFleet($team);

    $this->actingAs($team->owner)->get(route('dashboard'))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('explorer.team.name', 'Monoven Ltd')
            ->has('explorer.projects', 1)
            ->has('explorer.servers', 2));

    auth()->logout();

    $this->get(route('login'))->assertInertia(fn(AssertableInertia $page) => $page->where('explorer', null));
});
