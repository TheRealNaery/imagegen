<?php

namespace App\Pixelforge\Exceptions;

/** We held a request back ourselves to stay under Pixelforge's per-minute limit. Nothing was sent. */
final class LocalRateLimitReached extends PixelforgeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct("Holding Pixelforge requests back for {$retryAfter}s to stay under the rate limit.");
    }
}
