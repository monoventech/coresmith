<?php

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\Teams\TeamAccess;

/**
 * @return array{team: Team, owner: User, admin: User, developer: User, deployer: User, shared: Server, hidden: Server, owners: Service, developers: Service, elsewhere: Service}
 */
function serviceAccessSetup(): array
{
    $team = Team::factory()->create();
    $people = collect(['owner' => TeamRole::Owner, 'admin' => TeamRole::Admin, 'developer' => TeamRole::Developer, 'deployer' => TeamRole::Member])->map(function (TeamRole $role) use ($team): User {
        $user = User::factory()->create();
        $team->members()->attach($user, ['role' => $role->value, 'sees_everything' => in_array($role, [TeamRole::Owner, TeamRole::Admin], true)]);

        return $user->fresh();
    });
    $shared = Server::factory()->for($team)->create(['name' => 'beelink', 'status' => ServerStatus::Active, 'created_by' => $people['owner']->id]);
    $hidden = Server::factory()->for($team)->create(['name' => 'vault', 'status' => ServerStatus::Active, 'created_by' => $people['owner']->id]);
    app(TeamAccess::class)->grant($team, $people['developer'], $shared);
    app(TeamAccess::class)->grant($team, $people['deployer'], $shared);

    return [
        'team' => $team,
        ...$people->all(),
        'shared' => $shared,
        'hidden' => $hidden,
        'owners' => Service::factory()->for($team)->for($shared)->create(['name' => 'alerts', 'created_by' => $people['owner']->id]),
        'developers' => Service::factory()->for($team)->for($shared)->create(['name' => 'amp', 'created_by' => $people['developer']->id]),
        'elsewhere' => Service::factory()->for($team)->for($hidden)->create(['name' => 'vault-bot', 'created_by' => $people['owner']->id]),
    ];
}

test('each person sees the services they should, on the server and across the team', function () {
    ['team' => $team, 'owner' => $owner, 'admin' => $admin, 'developer' => $developer, 'deployer' => $deployer, 'shared' => $shared] = serviceAccessSetup();
    $access = app(TeamAccess::class);
    $names = fn(User $user): array => $access->services($user, $team)->orderBy('name')->pluck('name')->all();

    expect($names($owner))->toBe(['alerts', 'amp', 'vault-bot'])
        ->and($names($admin))->toBe(['alerts', 'vault-bot'])
        ->and($names($developer))->toBe(['amp'])
        ->and($names($deployer))->toBe(['alerts'])
        ->and($access->servicesOn($developer, $shared)->pluck('name')->all())->toBe(['amp'])
        ->and($access->servicesOn($owner, $shared)->orderBy('name')->pluck('name')->all())->toBe(['alerts', 'amp']);
});

test('what each person may do with a service', function () {
    ['owner' => $owner, 'admin' => $admin, 'developer' => $developer, 'deployer' => $deployer, 'owners' => $owners, 'developers' => $developers] = serviceAccessSetup();
    $may = fn(User $user, Service $service): array => array_values(array_filter(['view', 'viewLogs', 'update', 'delete', 'openTerminal', 'changeLocalNetwork'], fn(string $ability): bool => $user->can($ability, $service)));

    expect($may($owner, $owners))->toBe(['view', 'viewLogs', 'update', 'delete', 'openTerminal', 'changeLocalNetwork'])
        ->and($may($owner, $developers))->toBe(['view', 'viewLogs', 'update', 'delete', 'openTerminal', 'changeLocalNetwork'])
        ->and($may($admin, $owners))->toBe(['view', 'viewLogs', 'update', 'delete', 'changeLocalNetwork'])
        ->and($may($developer, $developers))->toBe(['view', 'viewLogs', 'update', 'delete', 'openTerminal'])
        ->and($may($developer, $owners))->toBe([])
        ->and($may($deployer, $owners))->toBe(['view', 'viewLogs'])
        ->and($may($deployer, $developers))->toBe([]);
});

test('a developer adds services on a server shared with them, and nowhere else', function () {
    ['developer' => $developer, 'deployer' => $deployer, 'shared' => $shared, 'hidden' => $hidden] = serviceAccessSetup();

    expect($developer->can('create', [Service::class, $shared]))->toBeTrue()
        ->and($developer->can('create', [Service::class, $hidden]))->toBeFalse()
        ->and($deployer->can('create', [Service::class, $shared]))->toBeFalse();
});

test('a developer who no longer has the server loses the terminal, and keeps seeing the service they added', function () {
    ['team' => $team, 'developer' => $developer, 'developers' => $service] = serviceAccessSetup();
    app(TeamAccess::class)->sync($team, $developer, false, [], []);

    expect($developer->can('view', $service->fresh()))->toBeTrue()
        ->and($developer->can('openTerminal', $service->fresh()))->toBeFalse();
});

test('services on a detached server are gone from every list', function () {
    ['team' => $team, 'owner' => $owner, 'hidden' => $hidden] = serviceAccessSetup();
    $hidden->delete();

    expect(app(TeamAccess::class)->services($owner, $team)->pluck('name')->all())->not->toContain('vault-bot');
});
