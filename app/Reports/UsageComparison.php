<?php

namespace App\Reports;

use App\Pixelforge\UsageDay;
use App\Pixelforge\UsageReport;
use App\Support\Money;

/**
 * Our provider costs per UTC day next to what GET /v1/usage says Pixelforge billed.
 * A day matches when the cost is identical to the nanodollar and every token total
 * agrees. Both sides are exact integers, so there is no tolerance.
 */
final readonly class UsageComparison
{
    /** @param  list<array{date: string, ours: SpendLine, theirs: UsageDay, cost_matches: bool, tokens_match: bool}>  $days */
    public function __construct(
        public array $days,
    ) {}

    public static function of(SpendReport $ours, UsageReport $theirs): self
    {
        $days = [];

        foreach ($ours->days as $date => $line) {
            $billed = $theirs->days[$date] ?? new UsageDay($date, 0, 0, 0, 0, 0, 0);

            $days[] = [
                'date' => $date,
                'ours' => $line,
                'theirs' => $billed,
                'cost_matches' => $line->providerCostNanos === $billed->costNanos,
                'tokens_match' => $line->inputTextTokens === $billed->inputTextTokens
                    && $line->inputImageTokens === $billed->inputImageTokens
                    && $line->outputTokens === $billed->outputTokens
                    && $line->reasoningTokens === $billed->reasoningTokens,
            ];
        }

        return new self($days);
    }

    public function allMatch(): bool
    {
        return $this->mismatchedDays() === [];
    }

    /** @return list<string> */
    public function mismatchedDays(): array
    {
        return array_values(array_map(
            fn (array $day): string => $day['date'],
            array_filter($this->days, fn (array $day): bool => ! ($day['cost_matches'] && $day['tokens_match'])),
        ));
    }

    /** @return array<string, array{generations: int, cost: array{usd: string, display: string}, difference: array{usd: string, display: string}, cost_matches: bool, tokens_match: bool}> */
    public function toArray(): array
    {
        $rows = [];

        foreach ($this->days as $day) {
            $rows[$day['date']] = [
                'generations' => $day['theirs']->generations,
                'cost' => Money::present($day['theirs']->costNanos, 9),
                'difference' => Money::present($day['ours']->providerCostNanos - $day['theirs']->costNanos, 9),
                'cost_matches' => $day['cost_matches'],
                'tokens_match' => $day['tokens_match'],
            ];
        }

        return $rows;
    }
}
