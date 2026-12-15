<?php

namespace App\Pixelforge;

use App\Support\Money;
use InvalidArgumentException;

/**
 * GET /v1/usage: what Pixelforge billed this API key, per UTC day of COMPLETION.
 * The source of truth our own provider costs are reconciled against.
 */
final readonly class UsageReport
{
    /** @param  array<string, UsageDay>  $days  keyed by YYYY-MM-DD */
    public function __construct(
        public array $days,
        public int $totalCostNanos,
        public int $totalGenerations,
    ) {}

    /** @param  array<mixed>  $body */
    public static function fromArray(array $body): self
    {
        if (! is_array($body['data'] ?? null)) {
            throw new InvalidArgumentException('Not a Pixelforge usage report.');
        }

        $days = [];

        foreach ($body['data'] as $row) {
            if (! is_array($row) || ! is_string($row['date'] ?? null) || ! is_string($row['cost_usd'] ?? null)) {
                throw new InvalidArgumentException('A usage row has no date or cost.');
            }

            $days[$row['date']] = new UsageDay(
                date: $row['date'],
                generations: self::integer($row, 'generations'),
                inputTextTokens: self::integer($row, 'input_text_tokens'),
                inputImageTokens: self::integer($row, 'input_image_tokens'),
                outputTokens: self::integer($row, 'output_tokens'),
                reasoningTokens: self::integer($row, 'reasoning_tokens'),
                costNanos: Money::fromUsd($row['cost_usd']),
            );
        }

        return new self(
            days: $days,
            totalCostNanos: array_sum(array_map(fn (UsageDay $day) => $day->costNanos, $days)),
            totalGenerations: array_sum(array_map(fn (UsageDay $day) => $day->generations, $days)),
        );
    }

    /** @param  array<mixed>  $row */
    private static function integer(array $row, string $key): int
    {
        return is_int($row[$key] ?? null) ? $row[$key] : 0;
    }
}
