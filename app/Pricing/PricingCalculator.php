<?php

namespace App\Pricing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The only place prices are worked out. Pure: no database, no HTTP.
 *
 * Rule: provider cost = sum(tokens x rate per 1M), exact in nanodollars; the user pays
 * that plus 25%, rounded half-up to the nanodollar. With Pixelforge's published rates
 * every token costs a multiple of 4 nanodollars, so the 25% is always whole and the
 * rounding never actually changes an amount.
 */
final class PricingCalculator
{
    public const int MARKUP_PERCENT = 25;

    /** Nanodollars per dollar-per-1M-tokens: 10^9 / 10^6. */
    private const int NANOS_PER_TOKEN_AT_ONE_DOLLAR = 1000;

    /** What Pixelforge charges us for this usage at these rates, in nanodollars. */
    public function providerCost(TokenUsage $usage, Rates $rates): int
    {
        $total = BigDecimal::of(0)
            ->plus(BigDecimal::of($rates->inputText)->multipliedBy($usage->inputText))
            ->plus(BigDecimal::of($rates->inputImage)->multipliedBy($usage->inputImage))
            ->plus(BigDecimal::of($rates->output)->multipliedBy($usage->output))
            ->plus(BigDecimal::of($rates->reasoning)->multipliedBy($usage->reasoning))
            ->multipliedBy(self::NANOS_PER_TOKEN_AT_ONE_DOLLAR);

        // Exact today; rounded once, at the end, only if a future rate is finer than
        // a nanodollar per token.
        return $total->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    /** What the user pays for a provider cost: cost + 25%, half-up to the nanodollar. */
    public function userPrice(int $providerCostNanos): int
    {
        return BigDecimal::of($providerCostNanos)
            ->multipliedBy(100 + self::MARKUP_PERCENT)
            ->dividedBy(100, 0, RoundingMode::HalfUp)
            ->toInt();
    }

    /**
     * The cheapest and dearest outcome for a request, before it is sent.
     *
     * Text tokens are about ceil(characters / 4) and land within the published variance
     * (15%) either way, so the range is rounded outwards: the maximum is never too low,
     * which matters because the maximum is what gets held from the user's balance.
     */
    public function estimate(
        string $prompt,
        ImageSize $size,
        ImageQuality $quality,
        int $referenceImageCount,
        PricingTable $table,
    ): Estimate {
        $characters = mb_strlen($prompt, 'UTF-8');
        $textTokens = BigDecimal::of($characters)
            ->dividedBy($table->charactersPerTextToken, 0, RoundingMode::Ceiling);
        $variance = BigDecimal::of($table->textTokenVariance);

        $minText = $textTokens->multipliedBy(BigDecimal::one()->minus($variance))->toScale(0, RoundingMode::Floor)->toInt();
        $maxText = $textTokens->multipliedBy(BigDecimal::one()->plus($variance))->toScale(0, RoundingMode::Ceiling)->toInt();

        $imageTokens = $referenceImageCount * $table->perReferenceImage;
        $outputTokens = $table->outputTokens($quality, $size);
        [$minReasoning, $maxReasoning] = $table->reasoningRange($quality);

        $min = new TokenUsage($minText, $imageTokens, $outputTokens, $minReasoning);
        $max = new TokenUsage($maxText, $imageTokens, $outputTokens, $maxReasoning);

        $minCost = $this->providerCost($min, $table->rates);
        $maxCost = $this->providerCost($max, $table->rates);

        return new Estimate(
            min: $min,
            max: $max,
            minCost: $minCost,
            maxCost: $maxCost,
            minPrice: $this->userPrice($minCost),
            maxPrice: $this->userPrice($maxCost),
        );
    }
}
