<?php

use App\Models\User;
use App\Notifications\ResetPasswordQueued;
use App\Notifications\VerifyEmailQueued;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

// These emails go out through a mail account shared with another app, so nobody may use
// the forms to send mail in bulk: that would use up its quota and its good name with
// inboxes. Each limit is named, so it never shares a count with another.

it('puts its own named limit on Forgot password', function () {
    expect(Route::getRoutes()->getByName('password.email')->gatherMiddleware())
        ->toContain('throttle:password-reset-emails');
});

it('sends at most 3 reset emails an hour to one address, however it is spelled', function () {
    Notification::fake();
    $this->freezeTime();
    $user = User::factory()->create(['email' => 'reset-me@example.com']);

    foreach (range(1, 3) as $ignored) {
        $this->post(route('password.email'), ['email' => 'reset-me@example.com'])->assertSessionHasNoErrors();
        $this->travel(61)->seconds(); // the password broker's own wait between two links
    }

    $this->post(route('password.email'), ['email' => 'Reset-Me@Example.com'])->assertTooManyRequests();
    Notification::assertSentToTimes($user, ResetPasswordQueued::class, 3);

    $this->travel(1)->hour();
    $this->post(route('password.email'), ['email' => 'reset-me@example.com'])->assertSessionHasNoErrors();
});

it('sends at most 5 reset emails an hour from one network', function () {
    Notification::fake();
    $this->freezeTime();

    foreach (range(1, 5) as $n) {
        $this->post(route('password.email'), ['email' => "person{$n}@example.com"])->assertRedirect();
    }

    $this->post(route('password.email'), ['email' => 'person6@example.com'])->assertTooManyRequests();
    // Another network is not affected.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.2'])
        ->post(route('password.email'), ['email' => 'person6@example.com'])
        ->assertRedirect();
});

it('sends at most 5 confirmation emails an hour to one account', function () {
    Notification::fake();
    $this->freezeTime();
    $user = User::factory()->unverified()->create();

    foreach (range(1, 5) as $ignored) {
        $this->actingAs($user)->post(route('verification.send'))->assertRedirect();
    }

    $this->actingAs($user)->post(route('verification.send'))->assertTooManyRequests();
    Notification::assertSentToTimes($user, VerifyEmailQueued::class, 5);

    $this->travel(1)->hour();
    $this->actingAs($user)->post(route('verification.send'))->assertRedirect();
});

it('counts opening confirmation links apart from sending them, at 6 a minute', function () {
    Notification::fake();
    $this->freezeTime();
    $user = User::factory()->unverified()->create();
    foreach (range(1, 5) as $ignored) {
        $this->actingAs($user)->post(route('verification.send'));
    }
    $link = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);

    foreach (range(1, 6) as $ignored) {
        $this->actingAs($user)->get($link)->assertRedirect(route('dashboard', absolute: false).'?verified=1');
    }

    $this->actingAs($user)->get($link)->assertTooManyRequests();
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});
