<?php

use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Jobs\SendPasswordResetLink;
use App\Models\User;
use App\Notifications\ResetPasswordQueued;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Forgot password must not tell anyone which addresses have an account here, either by
// what it says or by how long it takes. So every address gets the same answer at once,
// and the worker looks the account up afterwards.

it('gives the same answer whether or not the address has an account', function () {
    Notification::fake();
    $this->freezeTime();
    $user = User::factory()->create(['email' => 'has-account@example.com']);

    foreach ([
        'has-account@example.com', // sends a link
        'has-account@example.com', // again within a minute, when the password broker waits
        'no-account@example.com',
    ] as $email) {
        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', PasswordResetLinkController::ANSWER);
    }

    Notification::assertSentToTimes($user, ResetPasswordQueued::class, 1);
});

it('gives JSON callers the same answer too', function () {
    User::factory()->create(['email' => 'has-account@example.com']);

    foreach (['has-account@example.com', 'no-account@example.com'] as $email) {
        $this->postJson(route('password.email'), ['email' => $email])
            ->assertOk()
            ->assertExactJson(['message' => PasswordResetLinkController::ANSWER]);
    }
});

it('only queues the request, so the answer takes as long for every address', function () {
    Queue::fake();
    User::factory()->create(['email' => 'has-account@example.com']);
    DB::enableQueryLog();

    $this->post(route('password.email'), ['email' => 'Has-Account@Example.com'])->assertSessionHasNoErrors();

    Queue::assertPushed(SendPasswordResetLink::class, fn (SendPasswordResetLink $job) => $job->email === 'has-account@example.com');
    $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    expect($queries)->not->toContain('users')->not->toContain('password_reset_tokens');
});

it('still rejects an address that is not an email address', function () {
    Queue::fake();

    $this->from(route('password.request'))
        ->post(route('password.email'), ['email' => 'not-an-address'])
        ->assertSessionHasErrors('email');

    Queue::assertNothingPushed();
});

it('emails the link from the worker when the address has an account', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'has-account@example.com']);

    SendPasswordResetLink::dispatchSync('has-account@example.com');

    Notification::assertSentToTimes($user, ResetPasswordQueued::class, 1);
});

it('sends nothing, and does not fail, when the address has no account', function () {
    Notification::fake();

    SendPasswordResetLink::dispatchSync('no-account@example.com');

    Notification::assertNothingSent();
});

it('keeps the address encrypted while it waits in the queue, and tries 3 times', function () {
    $job = new SendPasswordResetLink('has-account@example.com');

    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff())->toBe([10, 60]);
});
