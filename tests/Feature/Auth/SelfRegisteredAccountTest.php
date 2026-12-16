<?php

use App\Models\User;
use Illuminate\Support\Facades\Notification;

/** Sign up the way a visitor does, through Fortify's own registration route. */
function registerThroughTheForm(): User
{
    test()->post(route('register.store'), [
        'name' => 'Tester One',
        'email' => 'tester1@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    return User::query()->where('email', 'tester1@example.com')->firstOrFail();
}

it('counts a new account as verified, because this site sends no email', function () {
    Notification::fake();

    $user = registerThroughTheForm();

    expect($user->hasVerifiedEmail())->toBeTrue();
    // A verification link would only reach the log, never the person.
    Notification::assertNothingSent();
});

it('lets a new account open its security settings and delete itself', function () {
    $user = registerThroughTheForm();

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk();

    $this->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();
    expect($user->fresh())->toBeNull();
});
