<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Enums\Edition;
use App\Http\Responses\TeamHomeResponse;
use App\Notifications\Mail\CoresmithMail;
use App\Services\Sso\SsoConnections;
use App\Services\Teams\PasswordLinks;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponse::class, TeamHomeResponse::class);
        $this->app->singleton(TwoFactorLoginResponse::class, TeamHomeResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();

        VerifyEmail::createUrlUsing(fn(object $notifiable): string => URL::temporarySignedRoute(
            'verification.confirm',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            ['hash' => sha1((string) $notifiable->getEmailForVerification())],
        ));

        VerifyEmail::toMailUsing(fn(object $notifiable, string $url): CoresmithMail => (new CoresmithMail)
            ->subject('Confirm your email for Coresmith')
            ->headline('Confirm your email')
            ->line('Confirm this address to finish setting up your Coresmith account.')
            ->fact('Address', $notifiable->getEmailForVerification())
            ->fact('Link works for', config('auth.verification.expire', 60) . ' minutes')
            ->action('Confirm your email', $url)
            ->line("If you didn't create an account, you can ignore this email."));

        ResetPassword::toMailUsing(fn(object $notifiable, string $token): CoresmithMail => (new CoresmithMail)
            ->subject('Reset your Coresmith password')
            ->headline('Reset your password')
            ->line('Someone asked to reset the password for your Coresmith account.')
            ->fact('Account', $notifiable->getEmailForPasswordReset())
            ->fact('Link works for', PasswordLinks::minutes() . ' minutes')
            ->action('Choose a new password', url(route('password.reset', ['token' => $token, 'email' => $notifiable->getEmailForPasswordReset()], false)))
            ->line("If it wasn't you, you can ignore this email. Your password stays the same."));
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn(Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'canRegister' => Features::enabled(Features::registration()),
            'status' => $request->session()->get('status'),
            'sso' => app(SsoConnections::class)->loginOptions($request),
        ]));

        Fortify::resetPasswordView(fn(Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]));

        Fortify::requestPasswordResetLinkView(fn(Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
            'serverCommand' => PasswordLinks::offers() ? PasswordLinks::command('you@example.com') : null,
        ]));

        Fortify::verifyEmailView(fn(Request $request) => Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn() => Inertia::render('auth/Register', [
            'trial' => Edition::current()->isCloud() ? ['days' => (int) config('coresmith.billing.trial_days', 14)] : null,
        ]));

        Fortify::twoFactorChallengeView(fn() => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn() => Inertia::render('auth/ConfirmPassword'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('verification', function (Request $request) {
            return Limit::perMinute(6)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        RateLimiter::for('confirm-password', function (Request $request) {
            return Limit::perMinute(6)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())) . '|' . $request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });
    }
}
