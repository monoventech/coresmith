<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Models\AiRequest;
use App\Models\Application;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\SSH\SSHConnectionManager;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeSSHTransport;

/**
 * @return array{server: Server, own: Server, person: User}
 */
function addRulesDeployerHereOwnerThere(): array
{
    $server = Server::factory()->create(['status' => ServerStatus::Active]);
    $own = Server::factory()->create(['status' => ServerStatus::Active]);
    $person = User::factory()->create(['current_team_id' => $server->team_id]);
    $server->team->members()->attach($person, ['role' => TeamRole::Member->value, 'sees_everything' => true]);
    $own->team->members()->attach($person, ['role' => TeamRole::Owner->value, 'sees_everything' => true]);

    return ['server' => $server, 'own' => $own, 'person' => $person->fresh()];
}

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

test('owning another team offers a Deployer nothing to add on this one', function () {
    ['server' => $server, 'person' => $person] = addRulesDeployerHereOwnerThere();

    $this->actingAs($person)->get(route('servers.show', $server))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('server.can.createApplication', false)
        ->where('server.can.createService', false));
    $this->get(route('servers.databases.index', $server))->assertInertia(fn(AssertableInertia $page) => $page->where('can.create', false));
});

test('owning another team opens none of the forms that add something to this one', function (string $name) {
    ['server' => $server, 'person' => $person] = addRulesDeployerHereOwnerThere();

    $this->actingAs($person)->get(route($name, in_array($name, ['applications.new', 'services.new'], true) ? [] : $server))->assertForbidden();
})->with(['applications.new', 'services.new', 'servers.applications.create', 'servers.databases.create', 'servers.services.create']);

test("owning another team doesn't let a Deployer read a repository or ask AI through this one", function () {
    ['server' => $server, 'person' => $person] = addRulesDeployerHereOwnerThere();
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    $this->actingAs($person)->getJson(route('servers.repository-stack', [$server, 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main']))->assertForbidden();
    $this->postJson(route('servers.repository-stack.ai.store', $server), ['detection' => str_repeat('a', 32), 'fields' => ['framework']])->assertForbidden();

    expect($transport->commands())->toBe([])
        ->and(AiRequest::query()->count())->toBe(0);
});

test('a role counts only in its own team', function (string $model) {
    ['server' => $server, 'own' => $own, 'person' => $person] = addRulesDeployerHereOwnerThere();

    expect($person->can('create', [$model, $own->team]))->toBeTrue()
        ->and($person->can('create', [$model, $server->team]))->toBeFalse()
        ->and($person->can('create', [$model, null]))->toBeFalse();
})->with(['apps' => [Application::class], 'databases' => [ManagedDatabase::class], 'services' => [Service::class]]);

test('the same person still adds to the team they own', function () {
    ['own' => $own, 'person' => $person] = addRulesDeployerHereOwnerThere();

    $this->actingAs($person)->get(route('servers.show', $own))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('server.can.createApplication', true)
        ->where('server.can.createService', true));
    $this->get(route('servers.applications.create', $own))->assertOk();
    $this->get(route('servers.databases.create', $own))->assertOk();
});
