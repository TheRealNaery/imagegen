<?php

namespace App\Providers;

use App\Models\User;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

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

        $this->configureErrorPages();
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
     * Errors inside the app look like the app. Inertia shows any response that is not an
     * Inertia page raw in a pop-up, so without this a rate limit, an expired form or a
     * forbidden page appeared as Laravel's bare error page over the screen.
     *
     * - A form submitted in the app that hits a rate limit (429) or an expired session
     *   (419) stays on its page with a message.
     * - 403, 404 and 429 pages, and 500 and 503 when debugging is off, render the Error page.
     *   An expired signed link says so, instead of calling the page admin-only.
     * - Webhooks and other JSON callers keep Laravel's JSON errors.
     */
    protected function configureErrorPages(): void
    {
        Inertia::handleExceptionsUsing(function (ExceptionResponse $error): ExceptionResponse|Response|null {
            $request = $error->request;
            $status = $error->statusCode();

            if ($request->expectsJson() || $request->is('api/*', 'webhooks/*')) {
                return null;
            }

            if (in_array($status, [419, 429], true) && $request->hasHeader('X-Inertia') && ! $request->isMethod('GET')) {
                Inertia::flash('toast', ['type' => 'error', 'message' => $status === 429
                    ? __('Too many attempts. Please try again in :seconds seconds.', [
                        'seconds' => (int) ($error->response->headers->get('Retry-After') ?? 60),
                    ])
                    : __('This page expired. Please try again.')]);

                return back();
            }

            if (in_array($status, [403, 404, 429], true) || (in_array($status, [500, 503], true) && ! config('app.debug'))) {
                return $error->render('Error', [
                    'status' => $status,
                    // A signed link (an uploaded image's) that has expired or was copied
                    // short is a 403 too, but not one about who may see the page.
                    'reason' => $error->exception instanceof InvalidSignatureException ? 'expired_link' : null,
                ])->withSharedData();
            }

            return null;
        });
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
