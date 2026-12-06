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

function billingAiLineAllowance(AiStatus $status): void
{
    app()->instance(ModelSource::class, new FakeModelSource([], $status->withAllowance(37, 500, CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC'))));
}

function billingAiLineSees(User $user, ?string $line): void
{
    test()->actingAs($user)->get(route('settings.billing'))->assertOk()->assertInertia(fn($page) => $page->where('plan.ai', $line));
}

test('billing shows the team allowance to everyone who can open it', function (TeamRole $role) {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    billingAiLineAllowance(AiStatus::on());

    billingAiLineSees($role === TeamRole::Owner ? CloudBilling::owner($team) : CloudBilling::member($team, $role), 'AI help: 37 of 500 answers used in December. Resets on 1 January.');
})->with([TeamRole::Owner, TeamRole::Admin, TeamRole::Developer, TeamRole::Member]);

test('billing keeps the allowance line while answers are used up or paused', function (AiOffReason $reason) {
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    billingAiLineAllowance(AiStatus::off($reason));

    billingAiLineSees(CloudBilling::owner($team), 'AI help: 37 of 500 answers used in December. Resets on 1 January.');
})->with([AiOffReason::AllowanceUsed, AiOffReason::Paused]);

test('billing shows no AI line when nothing provides an allowance', function () {
    billingAiLineSees(CloudBilling::owner(Team::factory()->subscribed(Plan::Pro)->owned()->create()), null);
});

test('billing shows no AI line for an allowance-free status', function () {
    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::on()));

    billingAiLineSees(CloudBilling::owner(Team::factory()->subscribed(Plan::Pro)->owned()->create()), null);
});

test('billing tells a starter team which plans include AI help', function () {
    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::off(AiOffReason::NotInPlan)));

    billingAiLineSees(CloudBilling::owner(Team::factory()->subscribed(Plan::Starter)->owned()->create()), 'AI help is part of Pro and Business.');
});
