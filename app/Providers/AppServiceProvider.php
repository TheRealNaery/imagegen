<?php

namespace App\Providers;

use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PixelforgeClient::class, fn (): PixelforgeClient => new PixelforgeClient(
            baseUrl: config()->string('services.pixelforge.base_url'),
            apiKey: config('services.pixelforge.api_key'),
            timeoutSeconds: config()->integer('services.pixelforge.timeout'),
            connectTimeoutSeconds: config()->integer('services.pixelforge.connect_timeout'),
            requestsPerMinute: config()->integer('services.pixelforge.requests_per_minute'),
        ));

        $this->app->bind(WebhookSignature::class, fn (): WebhookSignature => new WebhookSignature(
            secret: config('services.pixelforge.webhook_secret'),
            toleranceSeconds: config()->integer('services.pixelforge.webhook_tolerance'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // Operators only: the admin report shows every user's spend and our margins.
        Gate::define('view-admin-report', fn (User $user): bool => $user->is_admin);

        $this->trustProxies();
    }

    /**
     * Behind CapRover's nginx, which terminates TLS. Trust only the ranges it sends
     * from, so URLs come out as https and a client cannot pick its own IP (which the
     * rate limits key on) with a forged X-Forwarded-For.
     */
    protected function trustProxies(): void
    {
        $proxies = config('app.trusted_proxies');

        if (is_string($proxies) && trim($proxies) !== '') {
            TrustProxies::at(array_values(array_filter(array_map('trim', explode(',', $proxies)))));
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
