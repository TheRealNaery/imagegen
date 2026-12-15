<?php

namespace App\Pricing;

/**
 * What a generation could cost before it runs. Text and reasoning tokens are only known
 * afterwards, so this is a range: the cheapest and the dearest possible outcome. All
 * amounts are nanodollars; "price" is what the user pays (cost + 25%).
 */
final readonly class Estimate
{
    public function __construct(
        public TokenUsage $min,
        public TokenUsage $max,
        public int $minCost,
        public int $maxCost,
        public int $minPrice,
        public int $maxPrice,
    ) {}
}
