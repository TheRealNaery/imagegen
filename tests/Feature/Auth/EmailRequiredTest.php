<?php

use App\Models\User;
use App\Notifications\VerifyEmailQueued;
use Illuminate\Support\Facades\Notification;

// Until an account confirms its email, the app stays shut: its pages send the person to
// "check your email", and the requests the Generate page makes itself answer 403.

it('sends an unconfirmed account from an app page to "check your email"', function (string $method, string $route) {
    $user = User::factory()->unverified()->admin()->create();

    $this->actingAs($user)->{$method}(route($route))->assertRedirect(route('verification.notice'));
})->with([
    'Generate' => ['get', 'dashboard'],
    'generating' => ['post', 'generations.store'],
    'Credits' => ['get', 'credits.index'],
    'buying credits' => ['post', 'credits.store'],
    'the admin report' => ['get', 'admin.report'],
]);

it('answers 403 to the Generate page\'s own requests from an unconfirmed account', function (string $route) {
    $this->actingAs(User::factory()->unverified()->create())
        ->postJson(route($route), [])
        ->assertForbidden();
})->with(['generations.estimate', 'references.store']);

it('keeps Profile open, so an unconfirmed account can fix a mistyped email', function () {
    Notification::fake();
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get(route('profile.edit'))->assertOk();
    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => $user->name, 'email' => 'fixed@example.com'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email)->toBe('fixed@example.com');
    Notification::assertSentTo($user, VerifyEmailQueued::class);
});
