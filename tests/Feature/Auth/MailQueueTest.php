<?php

use App\Jobs\SendPasswordResetLink;
use App\Models\User;
use App\Notifications\ResetPasswordQueued;
use App\Notifications\VerifyEmailQueued;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;

// Emails go out from the worker, so a slow or unreachable mail server never holds up or
// breaks sign-up or Forgot password. A send that fails is tried twice more.
$queuedWithRetries = fn (string $notification) => fn (SendQueuedNotifications $job): bool => $job->notification instanceof $notification
    && $job->tries === 3
    && $job->backoff() === [10, 60];

it('sends the confirmation email from the worker, trying 3 times', function () use ($queuedWithRetries) {
    Queue::fake();

    $this->post(route('register.store'), [
        'name' => 'Tester One',
        'email' => 'tester1@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('dashboard', absolute: false));

    Queue::assertPushed(SendQueuedNotifications::class, $queuedWithRetries(VerifyEmailQueued::class));
});

it('sends the password reset email from the worker, trying 3 times', function () use ($queuedWithRetries) {
    // Forgot password only queues the lookup (see ForgotPasswordAnswerTest); let it run,
    // so the email it queues in turn can be checked.
    Queue::fakeExcept(SendPasswordResetLink::class);
    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();

    Queue::assertPushed(SendQueuedNotifications::class, $queuedWithRetries(ResetPasswordQueued::class));
});
