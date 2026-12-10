<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

const TWO_FACTOR_REFUSED_CODE = "That code isn't right. Type the one your authenticator app shows now.";

const TWO_FACTOR_REFUSED_RECOVERY = "That recovery code isn't right or has already been used. Try another one you saved.";

function twoFactorRefusedUser(bool $confirmed = true): User
{
    return User::factory()->create([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['first-recovery', 'second-recovery'])),
        'two_factor_confirmed_at' => $confirmed ? now() : null,
    ]);
}

beforeEach(function () {
    $this->mock(TwoFactorAuthenticationProvider::class, fn($mock) => $mock->shouldReceive('verify')->andReturnFalse());
});

test('a refused sign-in code says what to do next', function () {
    $user = twoFactorRefusedUser();

    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));

    $this->post(route('two-factor.login.store'), ['code' => '000000'])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHasErrors(['code' => TWO_FACTOR_REFUSED_CODE]);
});

test('a refused recovery code says it may be used up and to try another', function () {
    $user = twoFactorRefusedUser();

    $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'not-one-of-them'])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHasErrors(['recovery_code' => TWO_FACTOR_REFUSED_RECOVERY]);
});

test('a refused code while turning on two-factor says what to do next', function () {
    $user = twoFactorRefusedUser(confirmed: false);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('two-factor.confirm'), ['code' => '000000'])
        ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', ['code' => TWO_FACTOR_REFUSED_CODE]);

    expect($user->fresh()->two_factor_confirmed_at)->toBeNull();
});

test("Laravel's own messages still load beside Coresmith's wording", function () {
    expect(__('auth.failed'))->not->toBe('auth.failed')
        ->and(__('validation.required', ['attribute' => 'code']))->not->toBe('validation.required');
});
