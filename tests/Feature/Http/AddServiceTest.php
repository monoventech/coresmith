<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\Cloud\Tasks\CloudTask;
use App\Services\Panel\CommandPalette;
use App\Services\Panel\ExplorerPresenter;
use App\Services\Teams\TeamAccess;
use Inertia\Testing\AssertableInertia;

function addServicePerson(Team $team, TeamRole $role, bool $everything = true): User
{
    $user = User::factory()->create(['current_team_id' => $team->id]);
    $team->members()->attach($user, ['role' => $role->value, 'sees_everything' => $everything]);

    return $user->fresh();
}

test('with one server ready, Add a service goes straight to its form', function () {
    $team = Team::factory()->owned()->create();
    $agents = Server::factory()->for($team)->create(['name' => 'agents', 'status' => ServerStatus::Active]);
    Server::factory()->for($team)->create(['name' => 'new-box', 'status' => ServerStatus::Pending]);

    $this->actingAs($team->owner)->get(route('services.new'))->assertRedirect(route('servers.services.create', $agents));
});

test('with several servers ready, Add a service asks which one runs it, listing only ready servers the person can see and none being destroyed', function () {
    $team = Team::factory()->owned()->create();
    $agents = Server::factory()->for($team)->create(['name' => 'agents', 'status' => ServerStatus::Active]);
    $web = Server::factory()->for($team)->create(['name' => 'web', 'status' => ServerStatus::Active]);
    Server::factory()->for($team)->create(['name' => 'vault', 'status' => ServerStatus::Active]);
    Server::factory()->for($team)->create(['name' => 'new-box', 'status' => ServerStatus::Pending]);
    $leaving = Server::factory()->for($team)->create(['name' => 'leaving', 'status' => ServerStatus::Active]);
    CloudTask::start($leaving, CloudTask::DESTROY, 'delete', ['requested' => true]);
    Service::factory()->for($team)->for($agents)->count(2)->create();
    Service::factory()->for($team)->for($web)->create();
    $admin = addServicePerson($team, TeamRole::Admin, everything: false);
    app(TeamAccess::class)->sync($team, $admin, false, [$agents->id, $web->id, $leaving->id], []);

    $this->actingAs($admin)->get(route('services.new'))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->component('services/ChooseServer')
            ->where('servers', fn($servers): bool => collect($servers)->map(fn(array $server): array => [$server['name'], $server['href'], $server['meta']])->all() === [
                ['agents', route('servers.services.create', $agents), '2 services'],
                ['web', route('servers.services.create', $web), '1 service'],
            ])
            ->where('pages.total', 2)
            ->where('can.createServer', true));
});

test('with no server ready, it says so and offers provisioning to people who can', function () {
    $team = Team::factory()->owned()->create();
    Server::factory()->for($team)->create(['name' => 'new-box', 'status' => ServerStatus::Provisioning]);

    $this->actingAs($team->owner)->get(route('services.new'))
        ->assertInertia(fn(AssertableInertia $page) => $page->component('services/ChooseServer')->where('servers', [])->where('can.createServer', true));
});

test('a developer is offered the servers shared with them and their own, counting only the services they can see', function () {
    $team = Team::factory()->owned()->create();
    $shared = Server::factory()->for($team)->create(['name' => 'shared', 'status' => ServerStatus::Active]);
    Server::factory()->for($team)->create(['name' => 'theirs', 'status' => ServerStatus::Active]);
    $developer = addServicePerson($team, TeamRole::Developer, everything: false);
    $own = Server::factory()->for($team)->create(['name' => 'lena', 'status' => ServerStatus::Active, 'created_by' => $developer->id]);
    app(TeamAccess::class)->sync($team, $developer, false, [$shared->id], []);
    Service::factory()->for($team)->for($shared)->create(['created_by' => $developer->id]);
    Service::factory()->for($team)->for($shared)->create(['created_by' => $team->owner->id]);

    $this->actingAs($developer)->get(route('services.new'))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->component('services/ChooseServer')
            ->where('servers', fn($servers): bool => collect($servers)->map(fn(array $server): array => [$server['href'], $server['meta']])->all() === [
                [route('servers.services.create', $own), '0 services'],
                [route('servers.services.create', $shared), '1 service'],
            ]));
});

test('people who cannot add services are refused', function () {
    $team = Team::factory()->owned()->create();
    Server::factory()->for($team)->create(['status' => ServerStatus::Active]);

    $this->actingAs(addServicePerson($team, TeamRole::Member))->get(route('services.new'))->assertForbidden();
});

test('search offers Add a service, found by agent, worker or bot too, to people who can add one', function (TeamRole $role, bool $offered) {
    $team = Team::factory()->owned()->create();
    $commands = collect((new CommandPalette(addServicePerson($team, $role), $team))->items())->keyBy('label');

    expect($commands->get('Add a service'))->toBe($offered ? ['id' => 'action:add-service', 'kind' => 'action', 'label' => 'Add a service', 'icon' => 'plus', 'hint' => 'a bot, worker or agent', 'href' => route('services.new'), 'keywords' => ['agent', 'worker', 'bot']] : null);
})->with([
    'an admin' => [TeamRole::Admin, true],
    'a developer' => [TeamRole::Developer, true],
    'a deployer' => [TeamRole::Member, false],
]);

test('search suggests Add a service right after Add an app', function () {
    $team = Team::factory()->owned()->create();
    $actions = collect((new CommandPalette($team->owner, $team))->items())->where('kind', 'action')->pluck('label')->all();

    expect($actions)->toBe(['Add an app', 'Add a service', 'Provision a server', 'Create a project', 'Switch theme', 'Pause live updates']);
});

test("the explorer's Services heading adds a service for people who can", function (TeamRole $role, bool $offered) {
    $team = Team::factory()->owned()->create();

    expect(app(ExplorerPresenter::class)->present(addServicePerson($team, $role), $team)['can']['createService'])->toBe($offered);
})->with([
    'an admin' => [TeamRole::Admin, true],
    'a developer' => [TeamRole::Developer, true],
    'a deployer' => [TeamRole::Member, false],
]);
