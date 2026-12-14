<?php

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Http\Controllers\DeploymentsController;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;

function appDeploymentsMember(Team $team, TeamRole $role = TeamRole::Member): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return $user->fresh();
}

function appDeploymentsApp(Team $team, string $name): Application
{
    $server = Server::query()->where('team_id', $team->id)->first() ?? Server::factory()->for($team)->create(['name' => 'web-1']);

    return Application::factory()->for($team)->for($server)->create(['name' => $name]);
}

function appDeploymentsUrl(Application $application, array $query = []): string
{
    return route('servers.applications.deployments.index', [$application->server, $application, ...$query]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 15:00:00'));
});

test("an app's deployments page lists only its own deploys, the running one first, then the newest", function () {
    $team = Team::factory()->create();
    $shop = appDeploymentsApp($team, 'shop');
    $blog = appDeploymentsApp($team, 'blog');
    $old = Deployment::factory()->for($shop)->create(['status' => DeploymentStatus::Succeeded, 'release' => '20261210-090000', 'created_at' => now()->subDays(4)]);
    $failed = Deployment::factory()->for($shop)->create(['status' => DeploymentStatus::Failed, 'release' => '20261213-090000', 'created_at' => now()->subDay()]);
    $running = Deployment::factory()->for($shop)->create(['status' => DeploymentStatus::Running, 'release' => '20261212-090000', 'created_at' => now()->subDays(2)]);
    Deployment::factory()->for($blog)->create(['status' => DeploymentStatus::Succeeded]);

    $this->actingAs(appDeploymentsMember($team))
        ->get(appDeploymentsUrl($shop))
        ->assertOk()
        ->assertInertia(fn($page) => $page
            ->component('deployments/Index')
            ->where('application', ['name' => 'shop', 'href' => route('servers.applications.show', [$shop->server, $shop]), 'deploy_href' => route('servers.applications.deploy', [$shop->server, $shop]), 'can_deploy' => true])
            ->where('deployments', fn($rows) => collect($rows)->pluck('id')->all() === [$running->id, $failed->id, $old->id])
            ->where('filters', fn($filters) => collect($filters)->map(fn($chip) => [$chip['key'], $chip['count'], $chip['href']])->all() === [
                ['all', 3, appDeploymentsUrl($shop)],
                ['running', 1, appDeploymentsUrl($shop, ['status' => 'running'])],
                ['deployed', 1, appDeploymentsUrl($shop, ['status' => 'deployed'])],
                ['failed', 1, appDeploymentsUrl($shop, ['status' => 'failed'])],
            ])
            ->missing('scopes'));
});

test("a filter narrows an app's deploys to one outcome", function () {
    $team = Team::factory()->create();
    $shop = appDeploymentsApp($team, 'shop');
    Deployment::factory()->for($shop)->create(['status' => DeploymentStatus::Succeeded]);
    $failed = Deployment::factory()->for($shop)->create(['status' => DeploymentStatus::Failed]);

    $this->actingAs(appDeploymentsMember($team))
        ->get(appDeploymentsUrl($shop, ['status' => 'failed']))
        ->assertInertia(fn($page) => $page
            ->where('filter', 'failed')
            ->where('deployments', fn($rows) => collect($rows)->pluck('id')->all() === [$failed->id]));
});

test("an app's deploys come in pages, and a page past the end goes to the last one", function () {
    $team = Team::factory()->create();
    $shop = appDeploymentsApp($team, 'shop');
    Deployment::factory()->for($shop)->count(DeploymentsController::PER_PAGE + 1)->create(['status' => DeploymentStatus::Succeeded]);
    $member = appDeploymentsMember($team);

    $this->actingAs($member)
        ->get(appDeploymentsUrl($shop))
        ->assertInertia(fn($page) => $page->has('deployments', DeploymentsController::PER_PAGE)->where('pages.last', 2));

    $this->actingAs($member)
        ->get(appDeploymentsUrl($shop, ['page' => 2]))
        ->assertInertia(fn($page) => $page->has('deployments', 1)->where('pages.current', 2));

    $this->actingAs($member)
        ->get(appDeploymentsUrl($shop, ['page' => 9]))
        ->assertRedirect(appDeploymentsUrl($shop, ['page' => 2]));
});

test("an app's deployments page is not found through another server, in another team, or by a developer who can't see the app", function () {
    $team = Team::factory()->create();
    $shop = appDeploymentsApp($team, 'shop');
    $other = Server::factory()->for($team)->create(['name' => 'web-2']);
    $member = appDeploymentsMember($team);

    $this->actingAs($member)
        ->get(route('servers.applications.deployments.index', [$other, $shop]))
        ->assertNotFound();

    $this->actingAs(appDeploymentsMember(Team::factory()->create()))
        ->get(appDeploymentsUrl($shop))
        ->assertNotFound();

    $developer = appDeploymentsMember($team, TeamRole::Developer);

    $this->actingAs($developer)
        ->get(appDeploymentsUrl($shop))
        ->assertNotFound();
});

test("the app page links to the app's deployments", function () {
    $team = Team::factory()->create();
    $shop = appDeploymentsApp($team, 'shop');

    $this->actingAs(appDeploymentsMember($team))
        ->get(route('servers.applications.show', [$shop->server, $shop]))
        ->assertInertia(fn($page) => $page->where('application.deployments_href', appDeploymentsUrl($shop)));
});
