<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Password;

/**
 * Sends a reset link for an address typed into Forgot password, if it has an account.
 *
 * It runs on the worker, so the visitor's answer never depends on whether the account
 * exists: not its words, and not its timing (making the link hashes a token with bcrypt,
 * which only happens for a real account). An unknown address, or a second request within
 * the password broker's one-minute wait, ends here quietly.
 *
 * The address may belong to nobody, so it stays encrypted in the jobs tables.
 */
final class SendPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $email) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(): void
    {
        Password::broker(config()->string('fortify.passwords'))->sendResetLink(['email' => $this->email]);
    }
}
