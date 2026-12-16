<?php

declare(strict_types=1);

use App\Enums\AiOffReason;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Services\Ai\AiStatus;
use App\Services\Ai\ModelSource;
use App\Services\Ai\PlanAnswers;
use Tests\Support\CloudBilling;
use Tests\Support\FakeModelSource;

beforeEach(function () {
    CloudBilling::enable();
});

function billingAiUpgradeStatus(AiOffReason $reason): void
{
    app()->instance(ModelSource::class, new FakeModelSource([], AiStatus::off($reason)));
}

function billingAiUpgradeAnswers(?int $pro): void
{
    app()->instance(PlanAnswers::class, new class($pro) implements PlanAnswers
    {
        public function __construct(private readonly ?int $pro) {}

        public function monthly(Plan $plan): ?int
        {
            return $plan === Plan::Pro ? $this->pro : null;
        }
    });
}

test('a starter team is offered pro for AI help, with the answers pro includes', function () {
    billingAiUpgradeStatus(AiOffReason::NotInPlan);
    billingAiUpgradeAnswers(500);
    $team = Team::factory()->subscribed(Plan::Starter)->owned()->create();

    $this->actingAs(CloudBilling::owner($team))->get(route('settings.billing'))->assertInertia(fn($page) => $page
        ->where('plan.ai', null)
        ->where('plan.upgrade', [
            'title' => 'Get AI help with Pro',
            'body' => 'Pro adds AI help, with 500 answers a month. It explains failed deploys, app errors and slow queries, suggests setup values, and writes cron schedules and SQL. Pro also lifts the server limit and lets you invite teammates.',
            'plan' => 'pro',
        ]));
});

test('the offer leaves the number out when Coresmith Cloud has none to give', function () {
    billingAiUpgradeStatus(AiOffReason::NotInPlan);
    $team = Team::factory()->subscribed(Plan::Starter)->owned()->create();

    $this->actingAs(CloudBilling::owner($team))->get(route('settings.billing'))->assertInertia(fn($page) => $page
        ->where('plan.upgrade.body', 'Pro adds AI help. It explains failed deploys, app errors and slow queries, suggests setup values, and writes cron schedules and SQL. Pro also lifts the server limit and lets you invite teammates.'));
});

test('no offer while AI help is on, unavailable, used up or paused', function (?AiOffReason $reason) {
    app()->instance(ModelSource::class, new FakeModelSource([], $reason === null ? AiStatus::on() : AiStatus::off($reason)));
    $team = Team::factory()->subscribed(Plan::Pro)->owned()->create();

    $this->actingAs(CloudBilling::owner($team))->get(route('settings.billing'))->assertInertia(fn($page) => $page->where('plan.upgrade', null));
})->with([null, AiOffReason::Unavailable, AiOffReason::AllowanceUsed, AiOffReason::Paused, AiOffReason::ReadOnly]);

test('the address can open the plan dialog on a plan, for the owner only', function () {
    $starter = Team::factory()->subscribed(Plan::Starter)->owned()->create();
    $pro = Team::factory()->subscribed(Plan::Pro)->owned()->create();
    $admin = CloudBilling::member($pro, TeamRole::Admin);
    $chosen = fn($user, array $query): mixed => $this->actingAs($user)->get(route('settings.billing', $query))->assertOk()->inertiaProps('choose');

    expect($chosen(CloudBilling::owner($starter), ['plan' => 'pro']))->toBe('pro')
        ->and($chosen(CloudBilling::owner($starter), ['plan' => 'business']))->toBe('business')
        ->and($chosen(CloudBilling::owner($starter), ['plan' => 'starter']))->toBeNull()
        ->and($chosen(CloudBilling::owner($starter), ['plan' => 'enterprise']))->toBeNull()
        ->and($chosen(CloudBilling::owner($starter), []))->toBeNull()
        ->and($chosen($admin, ['plan' => 'business']))->toBeNull();
});
