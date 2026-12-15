<?php

namespace App\Credits;

use App\Support\Money;

/** The test credit packs on sale, in whole US dollars. No payment is taken. */
enum CreditPack: int
{
    case Five = 5;
    case Ten = 10;
    case TwentyFive = 25;

    public function nanos(): int
    {
        return Money::fromUsd((string) $this->value);
    }

    public function label(): string
    {
        return Money::format($this->nanos(), 2);
    }

    /** @return list<array{value: int, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $pack) => ['value' => $pack->value, 'label' => $pack->label()], self::cases());
    }
}
