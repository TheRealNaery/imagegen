<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Every amount of money in this app is an integer number of nanodollars:
 * 1 dollar = 1,000,000,000. That is the precision Pixelforge bills in (nine decimal
 * places), so provider costs are stored exactly and nothing is ever a float.
 *
 * Rounding happens in exactly two places, both half-up to the nanodollar: when the
 * 25% markup is added (PricingCalculator::userPrice) and when an amount is shown to a
 * person (format). Neither changes what is stored.
 */
final class Money
{
    public const int SCALE = 9;

    /**
     * Parse a decimal dollar string such as "0.046125000" into nanodollars.
     *
     * @throws InvalidArgumentException when the string is not a plain decimal or is
     *                                  finer than a nanodollar
     */
    public static function fromUsd(string $usd): int
    {
        if (preg_match('/^-?\d+(\.\d+)?$/', $usd) !== 1) {
            throw new InvalidArgumentException("Not a decimal dollar amount: [{$usd}].");
        }

        try {
            return BigDecimal::of($usd)->toScale(self::SCALE)->getUnscaledValue()->toInt();
        } catch (MathException) {
            throw new InvalidArgumentException("Amount [{$usd}] is finer than a nanodollar.");
        }
    }

    /** Nanodollars as an exact nine-decimal string, e.g. "0.169080000". */
    public static function toUsd(int $nanos): string
    {
        return (string) BigDecimal::ofUnscaledValue($nanos, self::SCALE);
    }

    /** Nanodollars for people: "$0.0461", "$1,234.50", "-$2.50". */
    public static function format(int $nanos, int $decimals = 4): string
    {
        if ($decimals < 0 || $decimals > self::SCALE) {
            throw new InvalidArgumentException("Cannot show {$decimals} decimals.");
        }

        $rounded = BigDecimal::ofUnscaledValue($nanos, self::SCALE)->toScale($decimals, RoundingMode::HalfUp);
        $sign = $rounded->isNegative() ? '-' : '';
        $parts = explode('.', (string) $rounded->abs());

        $whole = number_format((int) $parts[0]);

        return $sign.'$'.$whole.(isset($parts[1]) ? '.'.$parts[1] : '');
    }

    /**
     * What the frontend gets for an amount: the exact value (for a tooltip) and the
     * display value. Nanodollars never travel as JavaScript numbers.
     *
     * @return array{usd: string, display: string}
     */
    public static function present(int $nanos, int $decimals = 4): array
    {
        return [
            'usd' => self::toUsd($nanos),
            'display' => self::format($nanos, $decimals),
        ];
    }
}
