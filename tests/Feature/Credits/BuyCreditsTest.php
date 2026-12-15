<?php

use App\Generations\GenerationStateMachine;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\GenerationSnapshot;
use Tests\Fixtures\Pixelforge;

it('adds a pack to the balance with one purchase row in the ledger', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('credits.index'))->post(route('credits.store'), ['pack' => 10])
        ->assertRedirect(route('credits.index'))
        ->assertSessionHasNoErrors();

    $purchase = CreditTransaction::sole();
    expect($user->fresh()->balance_nanos)->toBe(10_000_000_000)
        ->and($purchase->type)->toBe(CreditTransaction::PURCHASE)
        ->and($purchase->amount_nanos)->toBe(10_000_000_000)
        ->and($purchase->balance_after_nanos)->toBe(10_000_000_000);
});

it('returns to the generate page when bought from there', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('dashboard'))->post(route('credits.store'), ['pack' => 5])
        ->assertRedirect(route('dashboard'));

    expect($user->fresh()->balance_nanos)->toBe(5_000_000_000);
});

it('starts a new account at $0.00', function () {
    $this->post(route('register.store'), [
        'name' => 'New Reviewer',
        'email' => 'new@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    expect(User::sole()->balance_nanos)->toBe(0)
        ->and(CreditTransaction::count())->toBe(0);
});

it('only sells the listed packs', function (mixed $pack) {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('credits.store'), ['pack' => $pack])->assertSessionHasErrors('pack');

    expect($user->fresh()->balance_nanos)->toBe(0)
        ->and(CreditTransaction::count())->toBe(0);
})->with([0, 1, -5, 1000, 'ten', null]);

it('keeps the balance equal to the ledger total through purchases, charges and failures', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('credits.store'), ['pack' => 5]);
    $this->actingAs($user)->post(route('credits.store'), ['pack' => 25]);

    $machine = app(GenerationStateMachine::class);
    $won = Generation::factory()->for($user)->create(['estimate_max_nanos' => 500_000_000]);
    $lost = Generation::factory()->for($user)->create();
    $machine->apply($won, GenerationSnapshot::fromArray(Pixelforge::generation('succeeded')));
    $machine->apply($lost, GenerationSnapshot::fromArray(Pixelforge::generation('failed', ['id' => 'gen_other'])));

    $balance = $user->fresh()->balance_nanos;
    expect($balance)->toBe(30_000_000_000 - 381_887_500)
        ->and((int) CreditTransaction::where('user_id', $user->id)->sum('amount_nanos'))->toBe($balance)
        ->and(CreditTransaction::where('user_id', $user->id)->latest('id')->first()?->balance_after_nanos)->toBe($balance);
});

it('keeps guests out', function () {
    $this->post(route('credits.store'), ['pack' => 10])->assertRedirect(route('login'));
    $this->get(route('credits.index'))->assertRedirect(route('login'));
});
