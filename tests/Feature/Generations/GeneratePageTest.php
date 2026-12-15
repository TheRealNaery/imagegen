<?php

use App\Credits\CreditLedger;
use App\Generations\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('shows the user their own generations, newest first, with what each one costs', function () {
    $user = User::factory()->withBalance(1_000_000_000)->create();
    $older = Generation::factory()->for($user)->succeeded(costNanos: 305_510_000)->create([
        'estimate_min_nanos' => 300_000_000,
        'estimate_max_nanos' => 467_343_750,
    ]);
    $newer = Generation::factory()->for($user)->create(['status' => GenerationStatus::Processing]);
    Generation::factory()->create(['prompt' => 'Someone else’s secret']);

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Generate')
            ->has('generations.data', 2)
            ->where('generations.data.0.id', $newer->ulid)
            ->where('generations.data.0.in_flight', true)
            ->where('generations.data.0.charge', null)
            ->where('generations.data.1.id', $older->ulid)
            ->where('generations.data.1.charge', ['usd' => '0.381887500', 'display' => '$0.3819'])
            ->where('generations.data.1.estimate.max.display', '$0.4673')
            ->missing('generations.data.1.provider_cost')
            ->has('options.sizes', 3)
            ->has('packs', 3));
});

it('shares the balance, what in-flight generations hold, and what is left to spend', function () {
    $user = User::factory()->withBalance(1_000_000_000)->create();
    Generation::factory()->for($user)->create(['status' => GenerationStatus::Queued, 'estimate_max_nanos' => 90_000_000]);
    Generation::factory()->for($user)->failed()->create(['estimate_max_nanos' => 90_000_000]);

    $this->actingAs($user)->get(route('credits.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Credits')
            ->where('credits.balance.display', '$1.0000')
            ->where('credits.held.usd', '0.090000000')
            ->where('credits.available.usd', '0.910000000'));
});

it('lists the ledger newest first, twenty to a page', function () {
    $user = User::factory()->create();

    foreach (range(1, 21) as $i) {
        app(CreditLedger::class)->purchase($user, 5_000_000_000, "Test credits {$i}");
    }

    $this->actingAs($user)->get(route('credits.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('transactions.data', 20)
            ->where('transactions.data.0.balance_after.display', '$105.0000')
            ->where('transactions.meta.total', 21));
});
