<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Laravel's password reset message, sent from the worker for the same reasons as
 * VerifyEmailQueued. The reset link points at APP_URL.
 */
class ResetPasswordQueued extends ResetPassword implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> seconds to wait before the second and third try */
    public function backoff(): array
    {
        return [10, 60];
    }
}
