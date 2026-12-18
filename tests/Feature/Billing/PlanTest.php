<?php

declare(strict_types=1);

use App\Enums\BillingInterval;
use App\Enums\Plan;
use App\Enums\PlanFeature;
use App\Enums\ReadOnlyReason;
use Tests\Support\CloudBilling;

test('each plan includes exactly the features it sells', function (Plan $plan, PlanFeature $feature, bool $included) {
    expect($plan->includes($feature))->toBe($included);
})->with(function () {
    $included = [
        Plan::SelfHosted->value => PlanFeature::cases(),
        Plan::Business->value => PlanFeature::cases(),
        Plan::Pro->value => [PlanFeature::TeamRoles, PlanFeature::Monitors, PlanFeature::AiHelp, PlanFeature::Agents, PlanFeature::OffsiteBackups, PlanFeature::TestCopies],
        Plan::Trial->value => [PlanFeature::TeamRoles, PlanFeature::Monitors, PlanFeature::AiHelp, PlanFeature::Agents, PlanFeature::OffsiteBackups, PlanFeature::TestCopies],
        Plan::Starter->value => [],
    ];

    foreach (Plan::cases() as $plan) {
        foreach (PlanFeature::cases() as $feature) {
            yield "{$plan->value} {$feature->value}" => [$plan, $feature, in_array($feature, $included[$plan->value], true)];
        }
    }
});

test('limits follow the plan', function (Plan $plan, ?int $servers, ?int $members) {
    expect($plan->serverLimit())->toBe($servers)
        ->and($plan->memberLimit())->toBe($members);
})->with([
    'trial' => [Plan::Trial, 1, null],
    'starter' => [Plan::Starter, 3, 1],
    'pro' => [Plan::Pro, null, null],
    'business' => [Plan::Business, null, null],
    'self-hosted' => [Plan::SelfHosted, null, null],
]);

test('amounts come from config and only purchasable plans cost anything', function () {
    expect(Plan::Starter->amount())->toBe(9)
        ->and(Plan::Pro->amount())->toBe(19)
        ->and(Plan::Business->amount())->toBe(39)
        ->and(Plan::Trial->amount())->toBe(0)
        ->and(Plan::SelfHosted->amount())->toBe(0);

    config(['coresmith.billing.plans.pro.amount' => 21]);

    expect(Plan::Pro->amount())->toBe(21);
});

test('a plan can be on more than one price and any of them names it', function () {
    config(['coresmith.billing.plans.pro.prices' => 'price_new, price_old,']);

    expect(Plan::Pro->priceIds())->toBe(['price_new', 'price_old'])
        ->and(Plan::Pro->checkoutPrice())->toBe('price_new')
        ->and(Plan::fromPriceId('price_old'))->toBe(Plan::Pro)
        ->and(Plan::fromPriceId('price_new'))->toBe(Plan::Pro)
        ->and(Plan::fromPriceId('price_test_starter'))->toBe(Plan::Starter)
        ->and(Plan::fromPriceId('price_unknown'))->toBeNull()
        ->and(Plan::fromPriceId(null))->toBeNull()
        ->and(Plan::Trial->priceIds())->toBe([])
        ->and(Plan::SelfHosted->checkoutPrice())->toBeNull();
});

test('only starter, pro and business can be bought, in that order', function () {
    expect(Plan::purchasable())->toBe([Plan::Starter, Plan::Pro, Plan::Business]);
});

test('every plan has its label and summary', function () {
    expect(array_map(fn(Plan $plan): string => $plan->label(), Plan::cases()))->toBe(['Trial', 'Starter', 'Pro', 'Business', 'Self-hosted'])
        ->and(Plan::Starter->summary())->toBe('$9 per month · 3 servers · one person')
        ->and(Plan::Pro->summary())->toBe('$19 per month · unlimited servers · teammates and roles · your own alert limits · nightly backups to S3 · ready-made AI agents · test copies of databases')
        ->and(Plan::Business->summary())->toBe('$39 per month · everything in Pro · single sign-on · hourly backups to S3 · databases back to any minute · a replica that can take over')
        ->and(Plan::SelfHosted->summary())->toBe('On your own server · you install, update and back it up')
        ->and(Plan::Trial->summary())->toBe('Pro features on 1 server for 14 days');

    config(['coresmith.billing.trial_days' => 30]);

    expect(Plan::Trial->summary())->toBe('Pro features on 1 server for 30 days');
});

test('pro and business name their AI answers when they have some, and starter never does', function () {
    expect(Plan::Pro->summary(null, 500))->toBe('$19 per month · unlimited servers · teammates and roles · 500 AI answers a month · your own alert limits · nightly backups to S3 · ready-made AI agents · test copies of databases')
        ->and(Plan::Business->summary('$29', 2000))->toBe('$29 per month · everything in Pro · single sign-on · hourly backups to S3 · databases back to any minute · a replica that can take over · 2,000 AI answers a month')
        ->and(Plan::Starter->summary(null, 100))->toBe('$9 per month · 3 servers · one person')
        ->and(Plan::Pro->summary(null, 0))->toBe('$19 per month · unlimited servers · teammates and roles · your own alert limits · nightly backups to S3 · ready-made AI agents · test copies of databases');
});

test('every feature says which plans have it', function () {
    expect(array_map(fn(PlanFeature $feature): string => $feature->note(), PlanFeature::cases()))->toBe([
        'Teammates and roles are part of Pro and Business.',
        'Single sign-on is part of Business.',
        'Database backups to S3 are part of Pro and Business.',
        'Hourly backups to S3 are part of Business.',
        'Going back in time is part of Business.',
        'A replica on another server is part of Business.',
        'Changing monitor limits is part of Pro and Business.',
        'AI help is part of Pro and Business.',
        'Ready-made agents are part of Pro and Business. Your own commands run on every plan.',
        'Test copies are part of Pro and Business.',
    ]);
});

test('every read-only reason says why', function () {
    expect(array_map(fn(ReadOnlyReason $reason): string => $reason->title(), ReadOnlyReason::cases()))->toBe([
        'This team has no plan yet, so it is read-only.',
        "This team's trial has ended, so it is read-only.",
        "This team's plan has ended, so it is read-only.",
        "This team's payments failed, so it is read-only.",
        "This team's free plan has ended, so it is read-only.",
    ]);
});

test('a plan can state a price other than the configured one', function () {
    expect(Plan::Starter->summary('$7'))->toBe('$7 per month · 3 servers · one person')
        ->and(Plan::Pro->summary('$15'))->toBe('$15 per month · unlimited servers · teammates and roles · your own alert limits · nightly backups to S3 · ready-made AI agents · test copies of databases')
        ->and(Plan::Business->summary('$29'))->toBe('$29 per month · everything in Pro · single sign-on · hourly backups to S3 · databases back to any minute · a replica that can take over');
});

test('yearly amounts are twelve months for the price of ten', function () {
    expect(Plan::Starter->amount(BillingInterval::Yearly))->toBe(90)
        ->and(Plan::Pro->amount(BillingInterval::Yearly))->toBe(190)
        ->and(Plan::Business->amount(BillingInterval::Yearly))->toBe(390)
        ->and(Plan::Trial->amount(BillingInterval::Yearly))->toBe(0)
        ->and(Plan::SelfHosted->amount(BillingInterval::Yearly))->toBe(0);
});

test('a yearly price names its plan and its billing period', function () {
    CloudBilling::yearly();
    config(['coresmith.billing.plans.pro.yearly.prices' => 'price_pro_year, price_pro_year_old']);

    expect(Plan::Pro->priceIds(BillingInterval::Yearly))->toBe(['price_pro_year', 'price_pro_year_old'])
        ->and(Plan::Pro->checkoutPrice(BillingInterval::Yearly))->toBe('price_pro_year')
        ->and(Plan::fromPriceId('price_pro_year_old'))->toBe(Plan::Pro)
        ->and(Plan::intervalOf('price_pro_year_old'))->toBe(BillingInterval::Yearly)
        ->and(Plan::fromPriceId('price_test_business_yearly'))->toBe(Plan::Business)
        ->and(Plan::intervalOf('price_test_business_yearly'))->toBe(BillingInterval::Yearly)
        ->and(Plan::intervalOf('price_test_pro'))->toBe(BillingInterval::Monthly)
        ->and(Plan::intervalOf('price_unknown'))->toBeNull()
        ->and(Plan::intervalOf(null))->toBeNull()
        ->and(Plan::Pro->checkoutPrice())->toBe('price_test_pro');
});

test('without a yearly price a plan is only billed monthly', function () {
    expect(Plan::Pro->priceIds(BillingInterval::Yearly))->toBe([])
        ->and(Plan::Pro->checkoutPrice(BillingInterval::Yearly))->toBeNull()
        ->and(Plan::Trial->checkoutPrice(BillingInterval::Yearly))->toBeNull();
});

test('a yearly summary shows the price per year and keeps AI answers per month', function () {
    expect(Plan::Starter->summary(null, null, BillingInterval::Yearly))->toBe('$90 per year · 3 servers · one person')
        ->and(Plan::Pro->summary(null, 500, BillingInterval::Yearly))->toBe('$190 per year · unlimited servers · teammates and roles · 500 AI answers a month · your own alert limits · nightly backups to S3 · ready-made AI agents · test copies of databases')
        ->and(Plan::Business->summary('$350', null, BillingInterval::Yearly))->toBe('$350 per year · everything in Pro · single sign-on · hourly backups to S3 · databases back to any minute · a replica that can take over');
});

test('each billing period reads the way people say it', function () {
    expect(BillingInterval::Monthly->per())->toBe('per month')
        ->and(BillingInterval::Yearly->per())->toBe('per year')
        ->and(BillingInterval::Monthly->billed())->toBe('monthly')
        ->and(BillingInterval::Yearly->billed())->toBe('yearly')
        ->and(BillingInterval::from('year'))->toBe(BillingInterval::Yearly);
});
