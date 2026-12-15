<?php

namespace App\Generations;

use App\Pixelforge\Exceptions\LocalRateLimitReached;
use App\Pixelforge\Exceptions\PixelforgeApiError;
use App\Pixelforge\Exceptions\PixelforgeException;

/**
 * What went wrong when sending a generation to Pixelforge, sorted by the one question
 * that matters for money: could Pixelforge have created (and billed) it anyway?
 */
enum SubmissionProblem
{
    /** Pixelforge said no and nothing was created. Fail it, free. */
    case Refused;

    /** Pixelforge is busy (overloaded, per-minute limit); nothing was created. Retry a few times with backoff. */
    case Busy;

    /** All of the account's generation slots are taken. Wait for one; this is not counted as a failed try. */
    case NoFreeSlot;

    /** We held the request back ourselves, to stay under the per-minute limit. Nothing was sent. */
    case HeldBack;

    /** No usable answer (timeout, dropped connection, a 5xx). It may have been created: never fail it on our own. */
    case OutcomeUnknown;

    /**
     * Refusals that depend only on what we sent. The same body is sent on every try, so
     * if Pixelforge refuses it now it refused it every time: nothing can exist, even if
     * an earlier try timed out.
     */
    private const array REFUSED_FOR_THE_REQUEST_ITSELF = [
        'content_policy_violation',
        'validation_failed',
        'idempotency_key_reused',
    ];

    public static function of(PixelforgeException $exception): self
    {
        if ($exception instanceof LocalRateLimitReached) {
            return self::HeldBack;
        }

        if (! $exception instanceof PixelforgeApiError) {
            return self::OutcomeUnknown;
        }

        return match (true) {
            $exception->errorCode === 'concurrency_limit_exceeded' => self::NoFreeSlot,
            in_array($exception->errorCode, ['overloaded', 'rate_limit_exceeded'], true) => self::Busy,
            $exception->status >= 500 => self::OutcomeUnknown,
            default => self::Refused,
        };
    }

    /** Is this refusal final even when an earlier try may have created the generation? */
    public static function refusesTheRequestItself(PixelforgeApiError $error): bool
    {
        return in_array($error->errorCode, self::REFUSED_FOR_THE_REQUEST_ITSELF, true);
    }

    /** What the user reads on a generation Pixelforge refused. */
    public static function refusalMessage(PixelforgeApiError $error): string
    {
        $reason = match ($error->errorCode) {
            'content_policy_violation' => "Pixelforge's content policy blocked this prompt.",
            'validation_failed' => 'Pixelforge rejected the request: '.rtrim($error->getMessage(), '.').'.',
            'daily_limit_exceeded' => 'Today\'s image quota is used up. It resets at 00:00 UTC.',
            'invalid_api_key', 'missing_api_key' => 'Image generation is not set up correctly right now.',
            default => "Pixelforge could not take this request ({$error->errorCode}).",
        };

        return $reason.' You were not charged.';
    }
}
