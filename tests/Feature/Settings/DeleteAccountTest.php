<?php

use App\Credits\CreditLedger;
use App\Generations\GenerationStatus;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\ReferenceUpload;
use App\Models\User;
use Illuminate\Database\QueryException;
use Tests\Fixtures\Images;

it('keeps the billing records of a user who deletes their account, and removes who they were', function () {
    $user = User::factory()->create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $ledger = app(CreditLedger::class);
    $ledger->purchase($user, 5_000_000_000, 'Test credits');
    $billed = Generation::factory()->for($user)->succeeded()->create();
    $ledger->charge($billed, $billed->charge_nanos);
    $inFlight = Generation::factory()->for($user)->create(['status' => GenerationStatus::Processing, 'provider_id' => 'gen_inflight']);

    $this->actingAs($user)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();
    $closed = $user->fresh();
    expect($closed)->not->toBeNull()
        ->and($closed->name)->toBe('Deleted user')
        ->and($closed->email)->not->toContain('alice')
        ->and($closed->is_admin)->toBeFalse()
        // Pixelforge still bills what it made, so the report must still see it.
        ->and($billed->fresh())->not->toBeNull()
        ->and($inFlight->fresh())->not->toBeNull()
        ->and(CreditTransaction::where('user_id', $user->id)->count())->toBe(2);

    $this->post(route('login.store'), ['email' => 'alice@example.com', 'password' => 'password']);
    $this->assertGuest();
});

it('lets the email be used again for a new account after deletion', function () {
    $user = User::factory()->create(['email' => 'alice@example.com']);
    Generation::factory()->for($user)->failed()->create();

    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password']);

    expect(User::where('email', 'alice@example.com')->exists())->toBeFalse();
});

it('cannot remove money records from under a user at the database level', function () {
    $user = User::factory()->create();
    Generation::factory()->for($user)->create();

    expect(fn () => $user->delete())->toThrow(QueryException::class);
});

it('removes the images a user uploaded when they close their account, so the links stop working', function () {
    config()->set('app.reference_uploads', true);
    $user = User::factory()->create();
    // Someone with billing records keeps a renamed row, so nothing cascades on its own.
    Generation::factory()->for($user)->failed()->create();
    $url = Images::uploadAs($this, $user);

    $this->actingAs($user)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors();

    expect($user->fresh())->not->toBeNull()
        ->and(ReferenceUpload::count())->toBe(0);
    $this->get($url)->assertNotFound();
});
