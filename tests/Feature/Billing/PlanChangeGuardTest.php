<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\Plan;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\TeamDomain;
use App\Models\TeamSsoConnection;
use App\Services\Ai\AiStatus;
use App\Services\Ai\ModelSource;
use App\Services\Billing\PlanChangeGuard;
use Tests\Support\CloudBilling;
use Tests\Support\FakeModelSource;

function planChangeGuard(): PlanChangeGuard
{
    return app(PlanChangeGuard::class);
}

beforeEach(function () {
    CloudBilling::enable();
});

test('a team with more servers than the plan includes has to detach some first', function () {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $servers = collect(['web-1', 'web-2', 'web-3', 'web-4', 'web-5'])
        ->map(fn(string $name) => Server::factory()->for($team)->create(['name' => $name, 'status' => ServerStatus::Active]));

    expect(planChangeGuard()->blockers($team, Plan::Starter))->toBe([[
        'message' => 'Starter includes 3 servers and this team has 5. Detach 2 first.',
        'links' => $servers->map(fn(Server $server) => ['label' => $server->name, 'href' => route('servers.show', $server)])->all(),
    ]]);
});

test('detached servers do not count against the plan', function () {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    Server::factory()->for($team)->count(4)->create(['status' => ServerStatus::Active]);
    $team->servers()->first()->delete();

    expect(planChangeGuard()->blockers($team, Plan::Starter))->toBe([]);
});

test('starter is for one person, so the other members go first', function (int $others, string $message) {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();

    foreach (range(1, $others) as $ignored) {
        CloudBilling::member($team, TeamRole::Member);
    }

    expect(planChangeGuard()->blockers($team, Plan::Starter))->toBe([[
        'message' => $message,
        'links' => [['label' => 'Team settings', 'href' => route('teams.index')]],
    ]]);
})->with([
    'two others' => [2, 'Starter is for one person. Remove the other 2 members first.'],
    'one other' => [1, 'Starter is for one person. Remove the other member first.'],
]);

test('a team domain saved before Cloud dropped them never blocks a plan change', function (bool $verified) {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $domain = TeamDomain::factory()->for($team)->create(['hostname' => 'deploy.example.test']);

    if ($verified) {
        $domain->forceFill(['verified_at' => now()])->save();
    }

    expect(planChangeGuard()->blockers($team, Plan::Starter))->toBe([]);
})->with(['verified' => [true], 'waiting for dns' => [false]]);

test('single sign-on goes before a plan without it', function () {
    $team = Team::factory()->subscribed(Plan::Business)->owned()->create();
    TeamSsoConnection::factory()->for($team)->create();

    expect(planChangeGuard()->blockers($team, Plan::Pro))->toBe([[
        'message' => 'Pro has no single sign-on. Remove it first, once everyone can sign in with a password.',
        'links' => [['label' => 'Team settings', 'href' => route('teams.index')]],
    ]]);
});

test('every blocker is listed, in order', function () {
    $team = Team::factory()->subscribed(Plan::Business)->owned()->create();
    Server::factory()->for($team)->count(4)->create(['status' => ServerStatus::Active]);
    CloudBilling::member($team, TeamRole::Admin);
    TeamSsoConnection::factory()->for($team)->create();

    expect(array_column(planChangeGuard()->blockers($team, Plan::Starter), 'message'))->toBe([
        'Starter includes 3 servers and this team has 4. Detach 1 first.',
        'Starter is for one person. Remove the other member first.',
        'Starter has no single sign-on. Remove it first, once everyone can sign in with a password.',
    ]);
});

test('leaving business says what happens to backups to s3, and only when the team sends them there', function (?string $frequency, array $toPro, array $toStarter) {
    $team = Team::factory()->subscribed(Plan::Business)->owned()->create();

    if ($frequency !== null) {
        BackupDestination::factory()->for($team)->create(['frequency' => $frequency]);
    }

    expect(planChangeGuard()->notes($team, Plan::Pro))->toBe($toPro)
        ->and(planChangeGuard()->notes($team, Plan::Starter))->toBe($toStarter);
})->with([
    'every hour' => ['hourly', ['Database backups to S3 go from every hour to every night.'], ['Database backups to S3 stop.']],
    'every night' => ['daily', [], ['Database backups to S3 stop.']],
    'no destination' => [null, [], []],
]);

test('pro moving to starter says its backups to s3 stop', function () {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    BackupDestination::factory()->for($team)->create(['frequency' => 'daily']);

    expect(planChangeGuard()->notes($team, Plan::Starter))->toBe(['Database backups to S3 stop.']);
});

test('plans without business features lose nothing by moving', function () {
    $pro = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $trial = Team::factory()->onTrial()->owned()->create();
    $lapsed = Team::factory()->trialEnded()->owned()->create();

    expect(planChangeGuard()->notes($pro, Plan::Starter))->toBe([])
        ->and(planChangeGuard()->notes($trial, Plan::Starter))->toBe([])
        ->and(planChangeGuard()->notes($lapsed, Plan::Starter))->toBe([])
        ->and(planChangeGuard()->notes(Team::factory()->subscribed(Plan::Business)->owned()->create(), Plan::Business))->toBe([]);
});

test('moving to starter says what happens to the agents the team has', function () {
    $pro = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $server = Server::factory()->for($pro)->create();
    $says = "The AI agents you've added keep running, and you can't add another.";
    Service::factory()->for($server)->create(['team_id' => $pro->id, 'slug' => 'bot']);

    expect(planChangeGuard()->notes($pro, Plan::Starter))->not->toContain($says);

    Service::factory()->for($server)->create(['team_id' => $pro->id, 'slug' => 'amp', 'kind' => ServiceKind::Amp]);

    expect(planChangeGuard()->notes($pro, Plan::Starter))->toContain($says)
        ->and(planChangeGuard()->notes($pro, Plan::Business))->not->toContain($says);
});

test('moving to starter says AI help stops while AI help runs', function (AiStatus $status) {
    app()->instance(ModelSource::class, new FakeModelSource([], $status));
    $pro = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $business = Team::factory()->subscribed(Plan::Business)->owned()->create();

    expect(planChangeGuard()->notes($pro, Plan::Starter))->toBe(['AI help stops.'])
        ->and(planChangeGuard()->notes(Team::factory()->onTrial()->owned()->create(), Plan::Starter))->toBe(['AI help stops.'])
        ->and(planChangeGuard()->notes($business, Plan::Starter))->toContain('AI help stops.')
        ->and(planChangeGuard()->notes($business, Plan::Pro))->not->toContain('AI help stops.')
        ->and(planChangeGuard()->notes($pro, Plan::Business))->toBe([]);
})->with([
    'on' => [AiStatus::on()],
    'used up' => [AiStatus::off(AiOffReason::AllowanceUsed)],
    'paused' => [AiStatus::off(AiOffReason::Paused)],
]);

test('moving to starter says nothing about AI help while Cloud has none', function () {
    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::off(AiOffReason::Unavailable)));

    expect(planChangeGuard()->notes(Team::factory()->subscribed(Plan::Pro)->owned()->create(), Plan::Starter))->toBe([]);
});

test('moving up is never blocked', function () {
    $team = Team::factory()->subscribed(Plan::Starter)->owned()->create();
    Server::factory()->for($team)->count(3)->create(['status' => ServerStatus::Active]);
    $busy = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    Server::factory()->for($busy)->count(8)->create(['status' => ServerStatus::Active]);
    CloudBilling::member($busy, TeamRole::Admin);
    TeamDomain::factory()->for($busy)->create();

    expect(planChangeGuard()->blockers($team, Plan::Pro))->toBe([])
        ->and(planChangeGuard()->blockers($team, Plan::Business))->toBe([])
        ->and(planChangeGuard()->blockers($busy, Plan::Business))->toBe([]);
});
