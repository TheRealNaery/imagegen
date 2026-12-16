<?php

use App\Models\User;
use App\Notifications\VerifyEmailQueued;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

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

it('sends a new account a verification email, and opens the app once it is confirmed', function () {
    Notification::fake();

    $user = registerThroughTheForm();

    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentToTimes($user, VerifyEmailQueued::class, 1);

    // Until then, every app page sends them to "check your email".
    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
    $this->get(route('verification.notice'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/VerifyEmail'));

    // The link in the email confirms the address and goes back to the page they tried: Generate.
    $link = Notification::sent($user, VerifyEmailQueued::class)->first()->toMail($user)->actionUrl;
    $this->get($link)->assertRedirect(route('dashboard'));

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get(route('dashboard'))->assertOk();
});

it('lets a new account open its security settings and delete itself', function () {
    $user = registerThroughTheForm();
    $user->markEmailAsVerified(); // as the link in its verification email does
    $this->actingAs($user);

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk();

    $this->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();
    expect($user->fresh())->toBeNull();
});

it('sends a new account to Generate, not to an admin page it tried to open while signed out', function () {
    // Opening the report while signed out stores it as the page to return to after login.
    $this->get(route('admin.report'))->assertRedirect(route('login'));

    registerThroughTheForm(); // asserts the redirect to Generate (the dashboard route)

    expect(session()->has('url.intended'))->toBeFalse();
});

it('limits new accounts from one network to 5 an hour and 10 a day', function () {
    // Sign-up is open to anyone with an inbox, so without a limit one person could make
    // accounts by the dozen, for example to fill the shared upload storage.
    $this->freezeTime();
    $signUp = function (int $n, string $ip = '203.0.113.7') {
        $this->post(route('logout'));

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('register.store'), [
            'name' => "Tester {$n}",
            'email' => "tester{$n}@example.com",
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);
    };

    foreach (range(1, 5) as $n) {
        $signUp($n)->assertRedirect(route('dashboard', absolute: false));
    }
    $signUp(6)->assertSessionHasErrors(['email' => 'Too many new accounts from your network. Try again in 60 minutes.']);
    // Another network is not affected.
    $signUp(6, '198.51.100.2')->assertRedirect(route('dashboard', absolute: false));

    $this->travel(61)->minutes();
    foreach (range(7, 11) as $n) {
        $signUp($n)->assertRedirect(route('dashboard', absolute: false));
    }
    $signUp(12)->assertSessionHasErrors(['email' => 'Too many new accounts from your network. Try again in about 23 hours.']);

    expect(User::query()->count())->toBe(11);
});
