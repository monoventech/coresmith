<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Services\Ai\AiStatus;
use App\Services\Ai\ModelSource;
use Carbon\CarbonImmutable;
use Tests\Support\CloudBilling;
use Tests\Support\FakeModelSource;

beforeEach(function () {
    CloudBilling::enable();
});

function billingAiLineFor(User $user): mixed
{
    $line = false;

    test()->actingAs($user)->get(route('settings.billing'))->assertOk()->assertInertia(function ($page) use (&$line) {
        $plan = $page->toArray()['props']['plan'];
        $line = array_key_exists('ai', $plan) ? $plan['ai'] : false;
    });

    return $line;
}

function billingAiLineAllowance(AiStatus $status): void
{
    app()->instance(ModelSource::class, new FakeModelSource([], $status->withAllowance(37, 500, CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC'))));
}

test('billing shows the team allowance to everyone who can open it', function (TeamRole $role) {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    billingAiLineAllowance(AiStatus::on());

    $user = $role === TeamRole::Owner ? CloudBilling::owner($team) : CloudBilling::member($team, $role);

    expect(billingAiLineFor($user))->toBe('AI help: 37 of 500 answers used in December. Resets on 1 January.');
})->with([TeamRole::Owner, TeamRole::Admin, TeamRole::Developer, TeamRole::Member]);

test('billing keeps the allowance line while answers are used up or paused', function (AiOffReason $reason) {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    billingAiLineAllowance(AiStatus::off($reason));

    expect(billingAiLineFor(CloudBilling::owner($team)))->toBe('AI help: 37 of 500 answers used in December. Resets on 1 January.');
})->with([AiOffReason::AllowanceUsed, AiOffReason::Paused]);

test('billing shows no AI line when nothing provides an allowance', function () {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();

    expect(billingAiLineFor(CloudBilling::owner($team)))->toBeNull();
});

test('billing shows no AI line for an allowance-free status', function () {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::on()));

    expect(billingAiLineFor(CloudBilling::owner($team)))->toBeNull();
});
