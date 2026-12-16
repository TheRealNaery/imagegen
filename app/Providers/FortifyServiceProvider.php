<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Responses\RegisterResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(RegisterResponseContract::class, RegisterResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configureForgotPassword();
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
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/ResetPassword', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/Register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/TwoFactorChallenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/ConfirmPassword'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });

        // The emails go out through a mail account shared with other apps on the same host,
        // so the forms that send them are limited: nobody may use them to send mail in bulk.
        RateLimiter::for('password-reset-emails', function (Request $request) {
            $email = $request->input(Fortify::email());

            return [
                Limit::perHour(5)->by('network|'.$request->ip()),
                Limit::perHour(3)->by('address|'.(is_string($email) ? Str::lower($email) : '')),
            ];
        });

        // Fortify gives sending a confirmation email and opening its link one limiter, so
        // each gets its own key: opening links never uses up the emails, nor the reverse.
        RateLimiter::for('verification', function (Request $request) {
            $who = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return $request->routeIs('verification.send')
                ? Limit::perHour(5)->by("send|{$who}")
                : Limit::perMinute(6)->by("open|{$who}");
        });
    }

    /**
     * Fortify's Forgot password route has no rate limit and no setting for one, and its
     * answer says whether the address has an account. So once every route is loaded, add
     * the limit and point the route at our own action, which answers the same for every
     * address. `route:cache` boots the app the same way, so the cached routes carry both;
     * with cached routes the route already has them.
     */
    private function configureForgotPassword(): void
    {
        $this->app->booted(function () {
            $routes = Route::getRoutes();
            $routes->refreshNameLookups();
            $route = $routes->getByName('password.email');

            if ($route === null) {
                return;
            }

            if (! in_array('throttle:password-reset-emails', $route->middleware(), true)) {
                $route->middleware('throttle:password-reset-emails');
            }

            $route->uses([PasswordResetLinkController::class, 'store']);
        });
    }
}
