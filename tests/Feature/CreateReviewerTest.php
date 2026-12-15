<?php

use App\Models\CreditTransaction;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('creates a verified admin with ten dollars of starting credits', function () {
    $this->artisan('imagegen:reviewer', ['email' => 'reviewer@example.com'])
        ->expectsQuestion('Password for the reviewer account', 'a-long-reviewer-password')
        ->assertSuccessful();

    $user = User::sole();
    expect($user->is_admin)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(Hash::check('a-long-reviewer-password', $user->password))->toBeTrue()
        ->and($user->balance_nanos)->toBe(10_000_000_000)
        ->and(CreditTransaction::sole()->type)->toBe(CreditTransaction::PURCHASE);
});

it('resets the password of an existing reviewer without adding credits again', function () {
    $user = User::factory()->withBalance(2_000_000_000)->create(['email' => 'reviewer@example.com']);

    $this->artisan('imagegen:reviewer', ['email' => 'reviewer@example.com'])
        ->expectsQuestion('Password for the reviewer account', 'another-long-password')
        ->assertSuccessful();

    expect(Hash::check('another-long-password', $user->fresh()->password))->toBeTrue()
        ->and($user->fresh()->is_admin)->toBeTrue()
        ->and($user->fresh()->balance_nanos)->toBe(2_000_000_000)
        ->and(CreditTransaction::count())->toBe(0);
});

it('refuses a short password', function () {
    $this->artisan('imagegen:reviewer', ['email' => 'reviewer@example.com'])
        ->expectsQuestion('Password for the reviewer account', 'short')
        ->assertFailed();

    expect(User::count())->toBe(0);
});
