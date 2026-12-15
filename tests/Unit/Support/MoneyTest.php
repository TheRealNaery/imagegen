<?php

use App\Support\Money;

describe('parsing Pixelforge decimal strings', function () {
    it('reads a nine-decimal amount as exact nanodollars', function () {
        expect(Money::fromUsd('0.046125000'))->toBe(46_125_000)
            ->and(Money::fromUsd('0.169080000'))->toBe(169_080_000)
            ->and(Money::fromUsd('0.000000000'))->toBe(0);
    });

    it('reads whole dollars and short decimals', function () {
        expect(Money::fromUsd('10'))->toBe(10_000_000_000)
            ->and(Money::fromUsd('12.5'))->toBe(12_500_000_000);
    });

    it('accepts trailing zeros past nine decimals because they lose nothing', function () {
        expect(Money::fromUsd('0.4673437500000'))->toBe(467_343_750);
    });

    it('refuses an amount finer than a nanodollar instead of silently rounding it', function () {
        Money::fromUsd('0.0000000001');
    })->throws(InvalidArgumentException::class);

    it('refuses something that is not a decimal number', function () {
        Money::fromUsd('1e-3');
    })->throws(InvalidArgumentException::class);
});

describe('writing amounts', function () {
    it('writes the exact nine-decimal string Pixelforge uses', function () {
        expect(Money::toUsd(169_080_000))->toBe('0.169080000')
            ->and(Money::toUsd(10_000_000_000))->toBe('10.000000000')
            ->and(Money::toUsd(0))->toBe('0.000000000')
            ->and(Money::toUsd(-6_250))->toBe('-0.000006250');
    });

    it('formats for people to four decimals, rounding half up for display only', function () {
        expect(Money::format(46_125_000))->toBe('$0.0461')
            ->and(Money::format(467_343_750))->toBe('$0.4673')
            ->and(Money::format(150_000))->toBe('$0.0002')
            ->and(Money::format(149_999))->toBe('$0.0001');
    });

    it('formats with a chosen number of decimals and thousands separators', function () {
        expect(Money::format(10_000_000_000, 2))->toBe('$10.00')
            ->and(Money::format(1_234_567_000_000_000, 2))->toBe('$1,234,567.00');
    });

    it('puts the minus sign before the dollar sign', function () {
        expect(Money::format(-2_500_000_000, 2))->toBe('-$2.50');
    });

    it('presents an amount as exact and display strings for the frontend', function () {
        expect(Money::present(46_125_000))->toBe([
            'usd' => '0.046125000',
            'display' => '$0.0461',
        ]);
    });
});
