<?php

namespace App\Http\Middleware;

use App\Credits\CreditLedger;
use App\Support\Money;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'credits' => fn () => $this->credits($request),
        ];
    }

    /**
     * The signed-in user's balance, what their generations in flight are holding, and
     * what is left to spend.
     *
     * @return array{balance: array{usd: string, display: string}, held: array{usd: string, display: string}, available: array{usd: string, display: string}}|null
     */
    private function credits(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $held = app(CreditLedger::class)->held($user);

        return [
            'balance' => Money::present($user->balance_nanos),
            'held' => Money::present($held),
            'available' => Money::present($user->balance_nanos - $held),
        ];
    }
}
