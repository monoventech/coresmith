<?php

declare(strict_types=1);

use App\Enums\Plan;
use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\CloudBilling;

function servicePlansServer(Plan $plan): Server
{
    $team = Team::factory()->subscribed($plan)->owned()->create();

    return Server::factory()->for($team)->create(['status' => ServerStatus::Active, 'meta' => ['memory_mb' => 16000]]);
}

beforeEach(function () {
    CloudBilling::enable();
    Queue::fake();
});

test('Starter runs its own commands, and the form says where ready-made agents are', function () {
    $server = servicePlansServer(Plan::Starter);
    $this->actingAs(User::query()->findOrFail($server->team->owner_id));

    $this->get(route('servers.services.create', $server))->assertInertia(fn(AssertableInertia $page) => $page
        ->where('plan_note', 'Ready-made agents are part of Pro and Business. Your own commands run on every plan.')
        ->where('kinds', fn($kinds) => collect($kinds)->pluck('included', 'value')->all() === ['command' => true, 'amp' => false, 'claude-code' => false]));

    $this->post(route('servers.services.store', $server), ['name' => 'bot', 'kind' => 'command', 'command' => './bot', 'memory_mb' => 512])->assertSessionHasNoErrors();
    $this->post(route('servers.services.store', $server), ['name' => 'amp', 'kind' => 'amp', 'memory_mb' => 4096])
        ->assertSessionHas('error', 'Ready-made agents are part of Pro and Business. Your own commands run on every plan. Change the plan in Billing settings.');

    expect(Service::query()->pluck('name')->all())->toBe(['bot']);
});

test('Pro and Business add a ready-made agent', function (Plan $plan) {
    $server = servicePlansServer($plan);

    $this->actingAs(User::query()->findOrFail($server->team->owner_id))
        ->post(route('servers.services.store', $server), ['name' => 'amp', 'kind' => 'amp', 'memory_mb' => 4096])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('servers.services.show', [$server, 'amp']));
})->with([Plan::Pro, Plan::Business]);
