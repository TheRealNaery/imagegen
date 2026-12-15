<?php

namespace App\Credits;

use App\Support\Money;
use RuntimeException;

/** The user's available credits do not cover the most a generation could cost. */
final class InsufficientCredits extends RuntimeException
{
    public function __construct(public readonly int $neededNanos, public readonly int $availableNanos)
    {
        parent::__construct(sprintf(
            'This could cost up to %s, but you have %s available. Buy credits to continue.',
            Money::format($neededNanos),
            Money::format($availableNanos),
        ));
    }
}
