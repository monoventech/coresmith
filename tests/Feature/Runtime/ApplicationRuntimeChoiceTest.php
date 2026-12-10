<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\RuntimeRelease;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{User, Application}
 */
function runtimeChoiceApp(TeamRole $role = TeamRole::Owner): array
{
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);
    $application = Application::factory()->for($team)->for(Server::factory()->for($team))->create(['type' => ApplicationType::Php, 'framework' => 'laravel']);

    return [$user->fresh(), $application];
}

function runtimeChoiceRoute(Application $application): string
{
    return route('servers.applications.runtime', [$application->server, $application]);
}

test('an owner sets the app to a php version and the next deploy uses it', function () {
    [$user, $application] = runtimeChoiceApp();

    $this->actingAs($user)
        ->put(runtimeChoiceRoute($application), ['runtime_version' => '8.4'])
        ->assertRedirect()
        ->assertSessionHas('success', 'Saved. The next deploy uses PHP 8.4.');

    expect($application->fresh()->runtime_pins)->toBe(['php' => '8.4']);
});

test('from the repository clears the version chosen for the app', function () {
    [$user, $application] = runtimeChoiceApp();
    $application->forceFill(['runtime_pins' => ['php' => '8.4']])->save();

    $this->actingAs($user)
        ->put(runtimeChoiceRoute($application), ['runtime_version' => ''])
        ->assertSessionHas('success', 'Saved. The next deploy uses the version the repository asks for.');

    expect($application->fresh()->runtime_pins)->toBeNull();
});

test('a version past its security fixes needs confirming', function () {
    [$user, $application] = runtimeChoiceApp();

    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime_version' => '8.1'])->assertSessionHasErrors(['runtime_version']);
    expect($application->fresh()->runtime_pins)->toBeNull();

    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime_version' => '8.1', 'acknowledge_eol' => true])->assertSessionHasNoErrors();
    expect($application->fresh()->runtime_pins)->toBe(['php' => '8.1']);
});

test('a version Coresmith does not build is refused', function () {
    [$user, $application] = runtimeChoiceApp();

    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime_version' => '7.4'])->assertSessionHasErrors(['runtime_version']);

    expect($application->fresh()->runtime_pins)->toBeNull();
});

test('a deployer cannot change the php version', function () {
    [$user, $application] = runtimeChoiceApp(TeamRole::Member);

    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime_version' => '8.4'])->assertForbidden();

    expect($application->fresh()->runtime_pins)->toBeNull();
});

test('the app page offers the version choice and says when the lock holds php back', function () {
    [$user, $application] = runtimeChoiceApp();
    $application->forceFill(['runtime_pins' => ['php' => '8.4'], 'current_release' => '20261112-091400'])->save();
    Deployment::factory()->for($application)->create([
        'release' => '20261112-091400',
        'status' => DeploymentStatus::Succeeded,
        'stack' => ['runtimes' => ['php' => ['runtime' => 'php', 'version' => '8.4.20', 'source' => 'composer.json', 'detail' => '^8.2', 'held_by' => ['nette/schema 1.3.2', 'nette/utils 4.0.5'], 'newest' => '8.5.10']]],
    ]);

    $this->actingAs($user)
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->has('runtime_choices', 1)
            ->where('runtime_choices.0.runtime', 'php')
            ->where('runtime_choices.0.label', 'PHP')
            ->where('runtime_choices.0.pin', '8.4')
            ->where('runtime_choices.0.href', runtimeChoiceRoute($application))
            ->has('runtime_choices.0.options')
            ->where('held.current', '8.4')
            ->where('held.newest', '8.5')
            ->where('held.packages', ['nette/schema 1.3.2', 'nette/utils 4.0.5'])
            ->where('held.command', 'composer update nette/schema nette/utils'));
});

test('a deployer sees the held note but no version choice', function () {
    [$user, $application] = runtimeChoiceApp(TeamRole::Member);

    $this->actingAs($user)
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page->where('runtime_choices', [])->where('held', null));
});

test('an owner picks an exact version Coresmith knows, and the app stays on it', function () {
    [$user, $application] = runtimeChoiceApp();
    RuntimeRelease::query()->create(['runtime' => 'php', 'version' => '8.4.24', 'line' => '8.4']);

    $this->actingAs($user)
        ->put(runtimeChoiceRoute($application), ['runtime_version' => '8.4.24'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Saved. The next deploy uses PHP 8.4.24.');

    expect($application->fresh()->runtime_pins)->toBe(['php' => '8.4.24']);
});

test('an exact version Coresmith has never seen is refused', function (string $version) {
    [$user, $application] = runtimeChoiceApp();

    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime_version' => $version])->assertSessionHasErrors(['runtime_version']);

    expect($application->fresh()->runtime_pins)->toBeNull();
})->with(['a patch not out yet' => '8.4.99', 'a line Coresmith does not list' => '8.6.0']);

test('an exact version past its security fixes needs confirming like its line', function () {
    [$user, $application] = runtimeChoiceApp();

    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime_version' => '8.1.34'])->assertSessionHasErrors(['runtime_version']);
    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime_version' => '8.1.34', 'acknowledge_eol' => true])->assertSessionHasNoErrors();

    expect($application->fresh()->runtime_pins)->toBe(['php' => '8.1.34']);
});

test('each runtime the app runs gets its own version, and choosing one keeps the others', function () {
    [$user, $application] = runtimeChoiceApp();
    $application->forceFill(['php_version' => '8.5.10', 'node_version' => '24.21.0', 'runtime_pins' => ['php' => '8.4']])->save();

    $this->actingAs($user)
        ->put(runtimeChoiceRoute($application), ['runtime' => 'nodejs', 'runtime_version' => '22'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Saved. The next deploy uses Node.js 22.');

    expect($application->fresh()->runtime_pins)->toEqual(['php' => '8.4', 'nodejs' => '22']);

    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime' => 'nodejs', 'runtime_version' => '']);

    expect($application->fresh()->runtime_pins)->toBe(['php' => '8.4']);
});

test('a runtime the app does not run cannot be given a version', function () {
    [$user, $application] = runtimeChoiceApp();

    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime' => 'ruby', 'runtime_version' => '3.4'])->assertSessionHasErrors(['runtime']);

    expect($application->fresh()->runtime_pins)->toBeNull();
});

test('the app page offers a choice for each runtime the app runs, with every version of each line', function () {
    [$user, $application] = runtimeChoiceApp();
    $application->forceFill(['php_version' => '8.5.10', 'node_version' => '24.21.0', 'runtime_pins' => ['nodejs' => '24.21.0']])->save();
    RuntimeRelease::query()->create(['runtime' => 'php', 'version' => '8.5.9', 'line' => '8.5']);

    $this->actingAs($user)
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->has('runtime_choices', 2)
            ->where('runtime_choices.0.runtime', 'php')
            ->where('runtime_choices.0.options.0.line', '8.5')
            ->where('runtime_choices.0.options.0.versions', ['8.5.10', '8.5.9'])
            ->where('runtime_choices.1.runtime', 'nodejs')
            ->where('runtime_choices.1.label', 'Node.js')
            ->where('runtime_choices.1.pin', '24.21.0'));
});

test('a version picked exactly on the page is not offered patch updates', function () {
    [$user, $application] = runtimeChoiceApp();
    $application->forceFill(['php_version' => '8.4.20', 'runtime_pins' => ['php' => '8.4.20']])->save();

    $this->actingAs($user)
        ->get(route('servers.applications.show', [$application->server, $application]))
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('runtimes.0.newest', '8.4.25')
            ->where('runtimes.0.chosen', true)
            ->where('runtimes.0.update_href', null));

    $this->actingAs($user)
        ->post(route('servers.applications.runtime.patch', [$application->server, $application]), ['runtime' => 'php'])
        ->assertSessionHas('error', 'You picked exactly PHP 8.4.20 for this app. Change version to move to 8.4.25.');
});

test('saving the version the app already has never fails, even one Coresmith has not listed', function () {
    [$user, $application] = runtimeChoiceApp();
    $application->forceFill(['runtime_pins' => ['php' => '8.4.20']])->save();

    $this->actingAs($user)->put(runtimeChoiceRoute($application), ['runtime_version' => '8.4.20'])->assertSessionHasNoErrors();

    expect($application->fresh()->runtime_pins)->toBe(['php' => '8.4.20']);
});
