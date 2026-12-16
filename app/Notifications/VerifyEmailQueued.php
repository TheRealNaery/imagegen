<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Laravel's "confirm your email" message, sent from the worker. A slow or unreachable
 * mail server then never holds up or breaks sign-up, and a failed send is tried again.
 * The link is signed when the worker builds it, from APP_URL.
 */
class VerifyEmailQueued extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @return list<int> seconds to wait before the second and third try */
    public function backoff(): array
    {
        return [10, 60];
    }
}
