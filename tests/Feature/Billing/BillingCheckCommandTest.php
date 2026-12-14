<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Cashier\Cashier;
use Tests\Support\CloudBilling;
use Tests\Support\FakeStripe;

function billingCheckPrice(string $id, int $amount, array $overrides = []): array
{
    return array_replace_recursive([
        'id' => $id,
        'object' => 'price',
        'active' => true,
        'currency' => 'usd',
        'unit_amount' => $amount,
        'recurring' => ['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'],
        'tax_behavior' => 'exclusive',
    ], $overrides);
}

function billingCheckTaxSettings(array $overrides = []): array
{
    return array_replace_recursive([
        'object' => 'tax.settings',
        'status' => 'active',
        'status_details' => ['active' => []],
        'defaults' => ['tax_behavior' => 'exclusive', 'tax_code' => 'txcd_10103001'],
    ], $overrides);
}

function billingCheckRegistration(string $country): array
{
    return ['id' => 'taxreg_' . strtolower($country), 'object' => 'tax.registration', 'country' => $country, 'status' => 'active'];
}

function billingCheckEndpoint(array $overrides = []): array
{
    return array_replace([
        'id' => 'we_1',
        'object' => 'webhook_endpoint',
        'url' => route('cashier.webhook'),
        'status' => 'enabled',
        'api_version' => Cashier::STRIPE_VERSION,
        'enabled_events' => config('cashier.webhook.events'),
    ], $overrides);
}

function billingCheckStripe(array $prices = [], array $endpoints = [], ?array $taxSettings = null, ?array $registrations = null): void
{
    $prices += [
        'price_test_starter' => billingCheckPrice('price_test_starter', 900),
        'price_test_pro' => billingCheckPrice('price_test_pro', 1900),
        'price_test_business' => billingCheckPrice('price_test_business', 3900),
    ];

    $fakes = [
        FakeStripe::url('webhook_endpoints*') => Http::response(['object' => 'list', 'data' => $endpoints === [] ? [billingCheckEndpoint()] : $endpoints, 'has_more' => false]),
        FakeStripe::url('tax/settings*') => Http::response($taxSettings ?? billingCheckTaxSettings()),
        FakeStripe::url('tax/registrations*') => Http::response(['object' => 'list', 'data' => $registrations ?? [billingCheckRegistration('GB')], 'has_more' => false]),
    ];

    foreach ($prices as $id => $price) {
        $fakes[FakeStripe::url("prices/{$id}*")] = Http::response($price);
    }

    FakeStripe::fake($fakes);
}

/**
 * @return array{0: int, 1: string}
 */
function billingCheck(array $options = []): array
{
    $code = Artisan::call('coresmith:billing-check', $options);

    return [$code, Artisan::output()];
}

beforeEach(function () {
    CloudBilling::enable();
    config(['cashier.key' => 'pk_test_coresmith_fake_key', 'cashier.secret' => FakeStripe::SECRET, 'cashier.webhook.secret' => FakeStripe::WEBHOOK_SECRET, 'coresmith.billing.tax' => true]);
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.username' => 'mailer-login-e2e', 'mail.mailers.smtp.password' => 'mailer-password-e2e']);
});

test('a panel ready for stripe passes every check', function () {
    billingCheckStripe();

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('✓ Coresmith runs as Coresmith Cloud.')
        ->and($output)->toContain('✓ STRIPE_KEY is set.')
        ->and($output)->toContain('✓ STRIPE_SECRET is set.')
        ->and($output)->toContain('✓ STRIPE_WEBHOOK_SECRET is set.')
        ->and($output)->toContain('✓ Starter has a price.')
        ->and($output)->toContain('✓ Pro has a price.')
        ->and($output)->toContain('✓ Business has a price.')
        ->and($output)->toContain('✓ Starter costs $9 a month in Stripe.')
        ->and($output)->toContain('✓ Pro costs $19 a month in Stripe.')
        ->and($output)->toContain('✓ Business costs $39 a month in Stripe.')
        ->and($output)->toContain('✓ Stripe sends every event Coresmith needs to ' . route('cashier.webhook') . '.')
        ->and($output)->toContain('✓ STRIPE_TAX is on, so checkout adds tax where it applies.')
        ->and($output)->toContain('✓ Stripe Tax is set up, with 1 tax registration.')
        ->and($output)->toContain('✓ MAIL_MAILER is smtp, so Coresmith can send email.')
        ->and($output)->not->toContain('✗')
        ->and($output)->not->toContain(FakeStripe::SECRET)
        ->and($output)->not->toContain(FakeStripe::WEBHOOK_SECRET)
        ->and($output)->not->toContain('pk_test_coresmith_fake_key')
        ->and($output)->not->toContain('mailer-login-e2e')
        ->and($output)->not->toContain('mailer-password-e2e');
});

test('a panel whose mail goes nowhere fails the check', function (string $mailer) {
    config(['mail.default' => $mailer]);
    FakeStripe::fake();

    [$code, $output] = billingCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain("✗ MAIL_MAILER is {$mailer}, so sign-up, invitation and billing emails are never delivered. Set MAIL_MAILER and the other MAIL_* settings.")
        ->and($output)->toContain('✓ Pro has a price.')
        ->and($output)->not->toContain('mailer-login-e2e')
        ->and($output)->not->toContain('mailer-password-e2e');
})->with(['log', 'array']);

test('a panel with no mailer, or one it does not know, fails the check', function (?string $mailer, string $line) {
    config(['mail.default' => $mailer]);
    FakeStripe::fake();

    [$code, $output] = billingCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain($line)
        ->and($output)->not->toContain('✓ MAIL_MAILER')
        ->and($output)->not->toContain('mailer-login-e2e')
        ->and($output)->not->toContain('mailer-password-e2e');
})->with([
    'none set' => [null, '✗ MAIL_MAILER is not set, so sign-up, invitation and billing emails are never delivered. Set MAIL_MAILER and the other MAIL_* settings.'],
    'an empty name' => ['', '✗ MAIL_MAILER is not set, so sign-up, invitation and billing emails are never delivered. Set MAIL_MAILER and the other MAIL_* settings.'],
    'a name with a typo' => ['stmp', '✗ MAIL_MAILER is stmp, which is not a mailer Coresmith knows, so no email can be sent. Set it to a configured mailer such as smtp.'],
]);

test('without --live nothing is asked of stripe', function () {
    FakeStripe::fake();

    [$code, $output] = billingCheck();

    expect($code)->toBe(0)
        ->and($output)->toContain('✓ Pro has a price.')
        ->and($output)->not->toContain('a month in Stripe');

    Http::assertNothingSent();
});

test('a missing secret fails the check', function (string $config, string $line) {
    config([$config => null]);
    FakeStripe::fake();

    [$code, $output] = billingCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain($line);
})->with([
    'the publishable key' => ['cashier.key', '✗ STRIPE_KEY is missing.'],
    'the secret key' => ['cashier.secret', '✗ STRIPE_SECRET is missing.'],
    'the webhook secret' => ['cashier.webhook.secret', '✗ STRIPE_WEBHOOK_SECRET is missing.'],
]);

test('a plan without a price fails the check', function () {
    config(['coresmith.billing.plans.pro.prices' => null]);
    FakeStripe::fake();

    [$code, $output] = billingCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain('✗ STRIPE_PRICE_PRO is missing.')
        ->and($output)->toContain('✓ Business has a price.');
});

test('a price that disagrees with the panel is named', function () {
    billingCheckStripe(['price_test_pro' => billingCheckPrice('price_test_pro', 2500)]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('✗ Pro costs $25 a month in Stripe, but Coresmith says $19.');
});

test('a price stripe cannot bill monthly in dollars is named', function (array $overrides, string $line) {
    billingCheckStripe(['price_test_business' => billingCheckPrice('price_test_business', 3900, $overrides)]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain($line);
})->with([
    'archived' => [['active' => false], '✗ Business uses price_test_business, which is archived in Stripe.'],
    'yearly' => [['recurring' => ['interval' => 'year']], '✗ Business uses price_test_business, which Stripe bills every year, not every month.'],
    'in euros' => [['currency' => 'eur'], '✗ Business uses price_test_business, which is in EUR, not USD.'],
]);

test('without yearly prices every plan is billed monthly', function () {
    FakeStripe::fake();

    [$code, $output] = billingCheck();

    expect($code)->toBe(0)
        ->and($output)->toContain('✓ No yearly prices are set, so every plan is billed monthly.')
        ->and($output)->not->toContain('yearly price.');
});

test('yearly prices are checked like the monthly ones', function () {
    CloudBilling::yearly();
    billingCheckStripe([
        'price_test_starter_yearly' => billingCheckPrice('price_test_starter_yearly', 9000, ['recurring' => ['interval' => 'year']]),
        'price_test_pro_yearly' => billingCheckPrice('price_test_pro_yearly', 19000, ['recurring' => ['interval' => 'year']]),
        'price_test_business_yearly' => billingCheckPrice('price_test_business_yearly', 39000, ['recurring' => ['interval' => 'year']]),
    ]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('✓ Starter has a yearly price.')
        ->and($output)->toContain('✓ Business has a yearly price.')
        ->and($output)->toContain('✓ Starter yearly costs $90 a year in Stripe.')
        ->and($output)->toContain('✓ Pro yearly costs $190 a year in Stripe.')
        ->and($output)->toContain('✓ Business yearly costs $390 a year in Stripe.')
        ->and($output)->toContain('✓ Pro costs $19 a month in Stripe.')
        ->and($output)->not->toContain('✗');
});

test('a yearly price that stripe bills another way is named', function (array $overrides, string $line) {
    CloudBilling::yearly();
    billingCheckStripe([
        'price_test_starter_yearly' => billingCheckPrice('price_test_starter_yearly', 9000, ['recurring' => ['interval' => 'year']]),
        'price_test_pro_yearly' => billingCheckPrice('price_test_pro_yearly', 19000, array_replace_recursive(['recurring' => ['interval' => 'year']], $overrides)),
        'price_test_business_yearly' => billingCheckPrice('price_test_business_yearly', 39000, ['recurring' => ['interval' => 'year']]),
    ]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain($line);
})->with([
    'monthly' => [['recurring' => ['interval' => 'month']], '✗ Pro yearly uses price_test_pro_yearly, which Stripe bills every month, not every year.'],
    'another amount' => [['unit_amount' => 22800], '✗ Pro yearly costs $228 a year in Stripe, but Coresmith says $190.'],
    'archived' => [['active' => false], '✗ Pro yearly uses price_test_pro_yearly, which is archived in Stripe.'],
]);

test('a missing yearly price is named once any plan has one', function () {
    CloudBilling::yearly();
    config(['coresmith.billing.plans.business.yearly.prices' => null]);
    FakeStripe::fake();

    [$code, $output] = billingCheck();

    expect($code)->toBe(1)
        ->and($output)->toContain('✓ Pro has a yearly price.')
        ->and($output)->toContain('✗ STRIPE_PRICE_BUSINESS_YEARLY is missing, so Business can only be billed monthly.');
});

test('a price stripe does not know is named', function () {
    FakeStripe::fake([
        FakeStripe::url('prices/price_test_starter*') => FakeStripe::error('invalid_request_error', 'No such price: price_test_starter', 404, 'resource_missing'),
        FakeStripe::url('prices/*') => Http::response(billingCheckPrice('price_test_pro', 1900)),
        FakeStripe::url('webhook_endpoints*') => Http::response(['object' => 'list', 'data' => [billingCheckEndpoint()], 'has_more' => false]),
        FakeStripe::url('tax/settings*') => Http::response(billingCheckTaxSettings()),
        FakeStripe::url('tax/registrations*') => Http::response(['object' => 'list', 'data' => [billingCheckRegistration('GB')], 'has_more' => false]),
    ]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('✗ Stripe has no price price_test_starter for Starter.');
});

test('an endpoint missing an event names it', function () {
    billingCheckStripe(endpoints: [billingCheckEndpoint(['enabled_events' => array_values(array_diff(config('cashier.webhook.events'), ['invoice.paid']))])]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('✗ The Stripe webhook to ' . route('cashier.webhook') . ' does not send invoice.paid.');
});

test('an endpoint that sends every event passes', function () {
    billingCheckStripe(endpoints: [billingCheckEndpoint(['enabled_events' => ['*']])]);

    [$code] = billingCheck(['--live' => true]);

    expect($code)->toBe(0);
});

test('an endpoint on another api version is named', function () {
    billingCheckStripe(endpoints: [billingCheckEndpoint(['api_version' => '2024-06-20'])]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('✗ The Stripe webhook to ' . route('cashier.webhook') . ' uses API version 2024-06-20, but Coresmith expects ' . Cashier::STRIPE_VERSION . '.');
});

test('a panel with no endpoint is told how to make one', function () {
    billingCheckStripe(endpoints: [billingCheckEndpoint(['url' => 'https://elsewhere.example.com/stripe/webhook'])]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('✗ No Stripe webhook sends to ' . route('cashier.webhook') . '. Run php artisan cashier:webhook.');
});

test('a disabled endpoint is named', function () {
    billingCheckStripe(endpoints: [billingCheckEndpoint(['status' => 'disabled'])]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('✗ The Stripe webhook to ' . route('cashier.webhook') . ' is disabled. Turn it on in the Stripe dashboard.');
});

test('with STRIPE_TAX off the check fails, since checkout would charge no tax, and stripe is not asked about tax', function () {
    config(['coresmith.billing.tax' => false]);
    billingCheckStripe(['price_test_pro' => billingCheckPrice('price_test_pro', 1900, ['tax_behavior' => 'inclusive'])]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('✗ STRIPE_TAX is off, so checkout charges no tax. Turn it on once Stripe Tax is set up.')
        ->and($output)->toContain('✓ Pro costs $19 a month in Stripe.')
        ->and($output)->not->toContain('✓ Stripe Tax')
        ->and($output)->not->toContain('✗ Stripe Tax');

    Http::assertNotSent(fn($request): bool => str_contains($request->url(), '/v1/tax/'));
});

test('stripe tax that is not set up fails the live check and names what stripe still needs', function () {
    billingCheckStripe(taxSettings: billingCheckTaxSettings(['status' => 'pending', 'status_details' => ['pending' => ['missing_fields' => ['head_office', 'defaults.tax_code']]]]));

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain("✗ Stripe Tax isn't set up yet. Stripe still needs your head office and tax code, under Tax in its dashboard.");
});

test('stripe tax with no registrations fails the live check, since it would collect tax nowhere', function () {
    billingCheckStripe(registrations: []);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain("✗ Stripe Tax has no tax registrations, so it collects tax nowhere. Add the places you're registered under Tax, Registrations in Stripe's dashboard.");
});

test('stripe tax counts every registration', function () {
    billingCheckStripe(registrations: [billingCheckRegistration('GB'), billingCheckRegistration('IE')]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('✓ Stripe Tax is set up, with 2 tax registrations.');
});

test('a price that does not exclude tax is named, since checkout adds tax on top', function (string $behavior) {
    billingCheckStripe(['price_test_pro' => billingCheckPrice('price_test_pro', 1900, ['tax_behavior' => $behavior])]);

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain("✗ Pro's price in Stripe doesn't exclude tax, but checkout adds tax on top. Set Include tax in price to No.");
})->with(['inclusive', 'unspecified']);

test('self-hosted is not set up for billing', function () {
    config(['coresmith.edition' => 'self-hosted']);
    FakeStripe::fake();

    [$code, $output] = billingCheck(['--live' => true]);

    expect($code)->toBe(1)
        ->and($output)->toContain('✗ CORESMITH_EDITION is not cloud, so billing is off.');

    Http::assertNothingSent();
});
