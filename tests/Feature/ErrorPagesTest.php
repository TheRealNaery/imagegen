<?php

use App\Models\CreditTransaction;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\Images;

// Inertia sends this header with every visit and form submit made inside the app. Without
// handling, it shows any error response that is not an Inertia page raw in a pop-up.
$fromTheApp = ['X-Inertia' => 'true'];

it('keeps a rate-limited sign-in on the form and says when to try again', function () use ($fromTheApp) {
    $user = User::factory()->create();
    RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 5);

    $response = $this->from(route('login'))->withHeaders($fromTheApp)
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password']);

    $response->assertRedirect(route('login'))->assertInertiaFlash('toast.type', 'error');
    expect(session(SessionKey::FLASH_DATA)['toast']['message'])
        ->toMatch('/^Too many attempts\. Please try again in \d+ seconds\.$/');
    $this->assertGuest();
});

it('stops at the limit on a signed-in form without leaving the page', function () use ($fromTheApp) {
    $user = User::factory()->create();
    foreach (range(1, 10) as $ignored) {
        $this->actingAs($user)->post(route('credits.store'), ['pack' => 5])->assertRedirect();
    }

    $this->actingAs($user)->from(route('credits.index'))->withHeaders($fromTheApp)
        ->post(route('credits.store'), ['pack' => 5])
        ->assertRedirect(route('credits.index'))
        ->assertInertiaFlash('toast.type', 'error');

    expect(CreditTransaction::query()->where('user_id', $user->id)->count())->toBe(10);
    // A request from outside the app still gets the plain 429.
    $this->flushHeaders()->actingAs($user)->post(route('credits.store'), ['pack' => 5])->assertTooManyRequests();
});

it('says minutes when the wait is long, as on Forgot password', function () use ($fromTheApp) {
    $this->freezeTime();
    foreach (range(1, 5) as $n) {
        $this->post(route('password.email'), ['email' => "person{$n}@example.com"]);
    }

    $this->from(route('password.request'))->withHeaders($fromTheApp)
        ->post(route('password.email'), ['email' => 'person6@example.com'])
        ->assertRedirect(route('password.request'))
        ->assertInertiaFlash('toast.message', 'Too many attempts. Please try again in 60 minutes.');
});

it('turns an expired form into a message instead of a bare 419', function () use ($fromTheApp) {
    Route::post('/_test/expired', fn () => abort(419))->middleware('web');

    $this->from(route('home'))->withHeaders($fromTheApp)
        ->post('/_test/expired')
        ->assertRedirect(route('home'))
        ->assertInertiaFlash('toast.message', 'This page expired. Please try again.');
});

it('shows a forbidden page inside the app', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('admin.report'))
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 403)->where('reason', null));
});

it('says an expired or cut-short image link has expired, instead of that the page is for admins', function () {
    $url = Images::uploadAs($this, User::factory()->create());

    // Cut short: copied without the end of its signature.
    $this->get(substr($url, 0, -6))
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 403)->where('reason', 'expired_link'));

    $this->travel(25)->hours();
    $this->get($url)
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 403)->where('reason', 'expired_link'));
});

it('says an email confirmation link has expired, not that the page is for admins', function () {
    $user = User::factory()->unverified()->create();
    $link = URL::temporarySignedRoute('verification.verify', now()->subMinute(), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);

    $this->actingAs($user)->get($link)
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 403)->where('reason', 'expired_confirmation_link'));
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('says an email confirmation link belongs to another account, when opened while signed in as someone else', function () {
    $owner = User::factory()->unverified()->create();
    $link = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $owner->id,
        'hash' => sha1($owner->email),
    ]);

    $this->actingAs(User::factory()->unverified()->create())->get($link)
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 403)->where('reason', 'other_account_link'));
    expect($owner->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('shows a missing page inside the app', function () {
    $this->get('/no-such-page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 404));
});

it('loads the session on a missing page, so a signed-in user keeps the app around it', function () {
    // Without a fallback route, Laravel answers an unknown address before the web
    // middleware runs, so the page cannot tell who is signed in.
    $this->get('/no-such-page')
        ->assertNotFound()
        ->assertCookie(config()->string('session.cookie'));
});

it('shows a server error page inside the app when debugging is off', function () {
    config(['app.debug' => false]);
    Route::get('/_test/broken', fn () => throw new RuntimeException('Broken on purpose'))->middleware('web');

    $this->get('/_test/broken')
        ->assertStatus(500)
        ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 500));
});

it('keeps JSON errors for JSON callers', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('admin.report'))
        ->assertForbidden()
        ->assertJsonStructure(['message']);
});
