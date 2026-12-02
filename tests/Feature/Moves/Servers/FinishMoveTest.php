<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

use App\Enums\DeploymentStatus;
use App\Enums\PowerState;
use App\Enums\TeamRole;
use App\Jobs\ClearMovedApplication;
use App\Jobs\DetachApplication;
use App\Jobs\QuietMovedApplication;
use App\Jobs\SweepApplicationMoves;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\Deployment;
use App\Models\ManagedDatabase;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\Deployment\ApplicationDetacher;
use App\Services\Moves\Servers\MoveSnapshot;
use App\Services\Process\SystemdUnitBuilder;
use App\Services\SSH\SSHConnectionManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\FakeSSHTransport;

afterEach(fn() => SSHConnectionManager::createTransportUsing(null));

function finishMove(string $state = ApplicationMove::CUT_OVER, array $application = []): ApplicationMove
{
    $team = Team::factory()->create();
    $from = Server::factory()->active()->for($team)->create(['name' => 'forge-01']);
    $to = Server::factory()->active()->for($team)->create(['name' => 'forge-02']);
    $app = Application::factory()->for($team)->for($from)->create(['name' => 'atlas', 'slug' => 'atlas', 'system_user' => 'coresmith-app-atlas', 'base_port' => 8100, 'current_release' => '20261130-090000', 'domain' => 'atlas.example.com', ...$application]);
    $snapshot = MoveSnapshot::take($app);
    $app->forceFill(['server_id' => $to->id, 'slug' => 'atlas-new', 'system_user' => 'coresmith-app-atlas-new', 'base_port' => 8000, 'current_release' => '20261130-120000', 'power_state' => PowerState::Active])->save();

    return ApplicationMove::factory()->for($app)->create(['team_id' => $team->id, 'from_server_id' => $from->id, 'to_server_id' => $to->id, 'snapshot' => $snapshot, 'state' => $state, 'cut_over_at' => $state === ApplicationMove::CUT_OVER ? now()->subMinutes(10) : null]);
}

function finishMoveClear(ApplicationMove $move, FakeSSHTransport $transport, string $side = MoveSnapshot::FROM): void
{
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    app()->call([new ClearMovedApplication($move, $side), 'handle']);
}

test('finishing clears the old copy by its old name and leaves the app on the new server alone', function () {
    $move = finishMove();
    $transport = new FakeSSHTransport;

    finishMoveClear($move, $transport);

    $commands = implode("\n", $transport->commands());
    $application = $move->application->fresh();

    expect($commands)->toContain('coresmith-app-atlas')
        ->and($commands)->not->toContain('atlas-new')
        ->and($application->server_id)->toBe($move->to_server_id)
        ->and($application->slug)->toBe('atlas-new')
        ->and($application->base_port)->toBe(8000)
        ->and($application->power_state)->toBe(PowerState::Active)
        ->and($move->fresh()->state)->toBe(ApplicationMove::FINISHED)
        ->and(Activity::query()->where('description', 'application_move_finished')->value('properties')->all())->toEqual(['from' => 'forge-01', 'left' => false]);
});

test("an old server that doesn't answer keeps the move waiting, and after a week the move ends with a note", function () {
    $move = finishMove();

    finishMoveClear($move, (new FakeSSHTransport)->refuseConnections());

    expect($move->fresh()->state)->toBe(ApplicationMove::CUT_OVER)
        ->and($move->fresh()->notes['clear'])->toBe(MoveSnapshot::FROM)
        ->and($move->fresh()->notes['clear_tried_at'])->toBeString();

    $move->forceFill(['cut_over_at' => now()->subDays(8)])->save();
    finishMoveClear($move->fresh(), (new FakeSSHTransport)->refuseConnections());

    expect($move->fresh()->state)->toBe(ApplicationMove::FINISHED)
        ->and($move->fresh()->notes['left'])->toBe("forge-01 never answered, so its copy of atlas is still there. Remove it from forge-01 when it's back.")
        ->and($move->fresh()->notes)->not->toHaveKey('clear');
});

test('the sweep finishes a move once every domain answers from the new server, or after a day whatever DNS says', function () {
    Bus::fake([ClearMovedApplication::class]);
    $answered = finishMove();
    $answered->application->forceFill(['domain_reach' => ['atlas.example.com' => ['ready' => true, 'checked_at' => now()->toIso8601String()]]])->save();
    $waiting = finishMove(application: ['name' => 'ledger', 'slug' => 'ledger', 'domain' => 'ledger.example.com']);
    $waiting->application->forceFill(['domain_reach' => ['ledger.example.com' => ['ready' => false, 'checked_at' => now()->toIso8601String()]]])->save();
    $old = finishMove(application: ['name' => 'wharf', 'slug' => 'wharf', 'domain' => 'wharf.example.com']);
    $old->forceFill(['cut_over_at' => now()->subHours(25)])->save();

    app()->call([new SweepApplicationMoves, 'handle']);

    Bus::assertDispatchedTimes(ClearMovedApplication::class, 2);
    Bus::assertDispatched(ClearMovedApplication::class, fn(ClearMovedApplication $job): bool => $job->move->is($answered));
    Bus::assertDispatched(ClearMovedApplication::class, fn(ClearMovedApplication $job): bool => $job->move->is($old));

    app()->call([new SweepApplicationMoves, 'handle']);

    Bus::assertDispatchedTimes(ClearMovedApplication::class, 2);
});

test('Finish now clears the old copy at once', function () {
    Bus::fake([ClearMovedApplication::class]);
    $move = finishMove();
    $owner = User::factory()->create();
    $move->application->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $this->actingAs($owner->fresh())->post(route('servers.applications.move.finish', [$move->toServer, $move->application]))
        ->assertSessionHas('success', 'Removing atlas from forge-01.');

    Bus::assertDispatched(ClearMovedApplication::class, fn(ClearMovedApplication $job): bool => $job->side === MoveSnapshot::FROM);
});

test('removing an app during a move clears both servers', function () {
    Bus::fake([ClearMovedApplication::class, DetachApplication::class]);
    $move = finishMove(ApplicationMove::DEPLOYING);
    Deployment::factory()->for($move->application)->create(['status' => DeploymentStatus::Running]);
    $owner = User::factory()->create();
    $move->application->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $this->actingAs($owner->fresh())->delete(route('servers.applications.destroy', [$move->toServer, $move->application]))->assertRedirect();

    expect($move->fresh()->state)->toBe(ApplicationMove::CANCELLED);

    Bus::assertDispatched(DetachApplication::class);
    Bus::assertDispatched(ClearMovedApplication::class, fn(ClearMovedApplication $job): bool => $job->side === MoveSnapshot::FROM);
});

test('a reverted move clears the new server under the name it had there', function () {
    $move = finishMove(ApplicationMove::FAILED);
    $move->forceFill(['notes' => [MoveSnapshot::TO => [...MoveSnapshot::take($move->application), 'server_id' => $move->to_server_id]]])->save();
    $transport = new FakeSSHTransport;

    finishMoveClear($move->fresh(), $transport, MoveSnapshot::TO);

    expect(implode("\n", $transport->commands()))->toContain('coresmith-app-atlas-new')
        ->and($move->fresh()->state)->toBe(ApplicationMove::FAILED);
});

test('a link to the app on its old server leads to its new one, and other wrong servers stay not found', function () {
    $move = finishMove();
    $owner = User::factory()->create();
    $move->application->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $stranger = Server::factory()->active()->for($move->application->team)->create(['name' => 'forge-03']);

    $this->actingAs($owner->fresh())->get(route('servers.applications.releases.index', [$move->fromServer, $move->application, 'page' => 2]))
        ->assertRedirect(route('servers.applications.releases.index', [$move->toServer, $move->application, 'page' => 2]));

    $this->actingAs($owner->fresh())->get(route('servers.applications.releases.index', [$stranger, $move->application]))->assertNotFound();
});

test('at the cut-over the old copy stops its cron jobs and workers, and its web process keeps answering', function () {
    $move = finishMove(application: ['processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']]]);
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);
    $old = MoveSnapshot::side($move, MoveSnapshot::FROM);
    $units = app(SystemdUnitBuilder::class);

    (new QuietMovedApplication($move))->handle(app(SSHConnectionManager::class), app(ApplicationDetacher::class));

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain($units->unitName($old, 'queue'))
        ->and($commands)->not->toContain($units->unitName($old, 'web'))
        ->and($commands)->not->toContain('atlas-new')
        ->and($move->application->fresh()->power_state)->toBe(PowerState::Active);
});

test('the old copy has the processes it had when the move began as well as the ones the app has now', function () {
    $move = finishMove(application: ['processes' => [['name' => 'ssr', 'command' => 'node bootstrap/ssr/ssr.mjs']]]);
    $move->application->forceFill(['processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']]])->save();

    expect(array_column((array) MoveSnapshot::side($move->fresh(), MoveSnapshot::FROM)?->processes, 'name'))->toBe(['ssr', 'queue']);
});

test('a move begun before processes were recorded gives the old copy the processes the app has now', function () {
    $move = finishMove(application: ['processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']]]);
    $move->forceFill(['snapshot' => Arr::except($move->snapshot, 'processes')])->save();

    expect(array_column((array) MoveSnapshot::side($move->fresh(), MoveSnapshot::FROM)?->processes, 'name'))->toBe(['queue']);
});

test("clearing the old copy removes a process the app stopped running after the move began, and the copy's environment file", function () {
    $move = finishMove(application: ['processes' => [['name' => 'ssr', 'command' => 'node bootstrap/ssr/ssr.mjs']]]);
    $move->application->forceFill(['processes' => null])->save();
    $transport = new FakeSSHTransport;

    finishMoveClear($move->fresh(), $transport);

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("systemctl disable --now 'coresmith-app-atlas-ssr' || true")
        ->and($commands)->toContain("rm -f '/etc/systemd/system/coresmith-app-atlas-ssr.service'")
        ->and($commands)->toContain("'/etc/coresmith/env/atlas.env'")
        ->and($commands)->not->toContain('atlas-new');
});

test('clearing the old copy removes its certificates from the old server, but keeps one for a name Caddy there still serves', function () {
    $move = finishMove(application: ['additional_domains' => ['www.atlas.example.com', 'shop.example.com']]);
    $transport = (new FakeSSHTransport)->respondTo("/config/'", (string) json_encode(['apps' => ['http' => ['servers' => ['coresmith' => ['routes' => [['match' => [['host' => ['shop.example.com']]]]]]]]]]));

    finishMoveClear($move->fresh(), $transport);

    $commands = implode("\n", $transport->commands());

    expect($commands)->toContain("rm -rf certificates/*/'atlas.example.com' certificates/*/'www.atlas.example.com'")
        ->and($commands)->not->toContain("certificates/*/'shop.example.com'")
        ->and($move->fresh()->state)->toBe(ApplicationMove::FINISHED);
});

test("certificates Coresmith can't remove never keep a move from finishing", function () {
    $move = finishMove();
    $transport = (new FakeSSHTransport)->respondTo("/config/'", (string) json_encode(['apps' => []]))->respondTo('rm -rf certificates/', 'Permission denied', 1);

    finishMoveClear($move->fresh(), $transport);

    expect($move->fresh()->state)->toBe(ApplicationMove::FINISHED);
});

test('clearing the new server after a failed move removes the certificates the move copied there', function () {
    $move = finishMove(ApplicationMove::FAILED);
    $move->forceFill(['notes' => [MoveSnapshot::TO => [...MoveSnapshot::take($move->application), 'server_id' => $move->to_server_id]]])->save();
    $transport = (new FakeSSHTransport)->respondTo("/config/'", (string) json_encode(['apps' => []]));

    finishMoveClear($move->fresh(), $transport, MoveSnapshot::TO);

    expect(implode("\n", $transport->commands()))->toContain("rm -rf certificates/*/'atlas.example.com'");
});

test('at the cut-over the old copy also stops a worker the app stopped running after the move began', function () {
    $move = finishMove(application: ['processes' => [['name' => 'ssr', 'command' => 'node bootstrap/ssr/ssr.mjs']]]);
    $move->application->forceFill(['processes' => null])->save();
    $transport = new FakeSSHTransport;
    SSHConnectionManager::createTransportUsing(fn(): FakeSSHTransport => $transport);

    (new QuietMovedApplication($move->fresh()))->handle(app(SSHConnectionManager::class), app(ApplicationDetacher::class));

    expect(implode("\n", $transport->commands()))->toContain("systemctl disable --now 'coresmith-app-atlas-ssr' || true");
});

test('clearing the new server after a failed move drops the databases the move made there', function () {
    $move = finishMove(ApplicationMove::FAILED);
    $copy = ManagedDatabase::factory()->postgres()->for($move->application->team)->create(['server_id' => $move->to_server_id, 'name' => 'atlas_production', 'db_user' => 'atlas_production']);
    $kept = ManagedDatabase::factory()->postgres()->for($move->application->team)->create(['server_id' => $move->to_server_id, 'name' => 'ledger_production', 'db_user' => 'ledger_production']);
    $kept->applications()->attach(Application::factory()->for($move->application->team)->for($move->toServer)->create());
    $move->forceFill(['notes' => [
        MoveSnapshot::TO => [...MoveSnapshot::take($move->application), 'server_id' => $move->to_server_id],
        'created' => [['copy' => $copy->id, 'source' => 'gone'], ['copy' => $kept->id, 'source' => 'gone']],
    ]])->save();

    finishMoveClear($move->fresh(), new FakeSSHTransport, MoveSnapshot::TO);

    expect(ManagedDatabase::query()->find($copy->id))->toBeNull()
        ->and(ManagedDatabase::query()->find($kept->id))->not->toBeNull()
        ->and($move->fresh()->notes)->not->toHaveKey('created');
});

test("clearing an old copy that still had a route of its own never writes the old server's values back", function () {
    $move = finishMove();
    $move->forceFill(['snapshot' => [...$move->snapshot, 'former_route_id' => 'app-leftover']])->save();

    finishMoveClear($move->fresh(), new FakeSSHTransport);

    $application = $move->application->fresh();

    expect($move->fresh()->state)->toBe(ApplicationMove::FINISHED)
        ->and($application->server_id)->toBe($move->to_server_id)
        ->and($application->slug)->toBe('atlas-new')
        ->and($application->base_port)->toBe(8000)
        ->and($application->power_state)->toBe(PowerState::Active);
});
