<?php

use App\Credits\CreditLedger;
use App\Generations\GenerationStateMachine;
use App\Generations\GenerationStatus;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\GenerationSnapshot;
use Tests\Fixtures\Pixelforge;

beforeEach(function () {
    $this->ledger = app(CreditLedger::class);
});

it('adds a purchase to the balance and records the balance after it', function () {
    $user = User::factory()->create();

    $transaction = $this->ledger->purchase($user, 5_000_000_000, 'Test purchase: $5.00');

    expect($user->fresh()->balance_nanos)->toBe(5_000_000_000)
        ->and($transaction->amount_nanos)->toBe(5_000_000_000)
        ->and($transaction->balance_after_nanos)->toBe(5_000_000_000)
        ->and($transaction->type)->toBe('purchase');
});

it('refuses a purchase that is not positive', function () {
    $this->ledger->purchase(User::factory()->create(), 0, 'nothing');
})->throws(InvalidArgumentException::class);

it('holds the maximum price of every generation still in flight', function () {
    $user = User::factory()->withBalance(1_000_000_000)->create();
    Generation::factory()->for($user)->create(['status' => GenerationStatus::Pending, 'estimate_max_nanos' => 100_000_000]);
    Generation::factory()->for($user)->create(['status' => GenerationStatus::Queued, 'estimate_max_nanos' => 200_000_000]);
    Generation::factory()->for($user)->create(['status' => GenerationStatus::Processing, 'estimate_max_nanos' => 300_000_000]);
    Generation::factory()->for($user)->succeeded()->create(['estimate_max_nanos' => 400_000_000]);
    Generation::factory()->for($user)->failed()->create(['estimate_max_nanos' => 500_000_000]);
    Generation::factory()->create(['status' => GenerationStatus::Queued, 'estimate_max_nanos' => 999_000_000]); // someone else

    expect($this->ledger->held($user))->toBe(600_000_000)
        ->and($this->ledger->available($user))->toBe(400_000_000);
});

it('always keeps the balance equal to the sum of the ledger', function () {
    $user = User::factory()->create();
    $machine = app(GenerationStateMachine::class);

    $this->ledger->purchase($user, 10_000_000_000, 'Test purchase: $10.00');
    foreach (['succeeded', 'failed', 'succeeded'] as $i => $status) {
        $generation = Generation::factory()->for($user)->create();
        $machine->apply($generation, GenerationSnapshot::fromArray(Pixelforge::generation($status, ['id' => "gen_{$i}"])));
    }
    $this->ledger->purchase($user, 5_000_000_000, 'Test purchase: $5.00');

    $sum = (int) CreditTransaction::where('user_id', $user->id)->sum('amount_nanos');
    $last = CreditTransaction::where('user_id', $user->id)->orderByDesc('id')->first();

    expect($user->fresh()->balance_nanos)->toBe($sum)
        ->and($last?->balance_after_nanos)->toBe($sum)
        ->and($sum)->toBe(15_000_000_000 - 2 * 381_887_500);
});
