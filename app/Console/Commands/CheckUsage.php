<?php

namespace App\Console\Commands;

use App\Pixelforge\Exceptions\PixelforgeException;
use App\Pixelforge\PixelforgeClient;
use App\Reports\SpendReport;
use App\Reports\UsageComparison;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The admin report's reconciliation, as text: our provider cost per UTC day against
 * GET /v1/usage. The last line is "ALL DAYS MATCH" or names the days that differ.
 */
#[Signature('pixelforge:usage-check {from? : First UTC day, YYYY-MM-DD (default: 29 days before the last)} {to? : Last UTC day, YYYY-MM-DD (default: today)}')]
#[Description('Compare our provider costs per day with what Pixelforge billed')]
final class CheckUsage extends Command
{
    private const MAX_DAYS = 92;

    public function handle(PixelforgeClient $pixelforge): int
    {
        $to = $this->day('to');
        $from = $this->day('from');

        if ($to === false || $from === false) {
            $this->error('Dates must be real UTC days written as YYYY-MM-DD.');

            return self::INVALID;
        }

        $to ??= CarbonImmutable::now('UTC')->startOfDay();
        $from ??= $to->subDays(29);

        if ($from->greaterThan($to) || $from->diffInDays($to) + 1 > self::MAX_DAYS) {
            $this->error('Give a range of 1 to '.self::MAX_DAYS.' days, start before end, as YYYY-MM-DD.');

            return self::INVALID;
        }

        $report = SpendReport::build($from, $to);

        try {
            $comparison = UsageComparison::of($report, $pixelforge->usage($from, $to));
        } catch (PixelforgeException $exception) {
            $this->error('Could not read Pixelforge usage: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['Day (UTC)', 'Ours', 'Pixelforge', 'Difference', 'Tokens', 'Images'],
            array_map(fn (array $day): array => [
                $day['date'],
                Money::toUsd($day['ours']->providerCostNanos),
                Money::toUsd($day['theirs']->costNanos),
                Money::toUsd($day['ours']->providerCostNanos - $day['theirs']->costNanos),
                $day['tokens_match'] ? 'same' : 'DIFFERENT',
                $day['ours']->succeeded.' / '.$day['theirs']->generations,
            ], array_values(array_filter(
                $comparison->days,
                fn (array $day): bool => $day['theirs']->costNanos !== 0 || $day['ours']->providerCostNanos !== 0 || ! $day['tokens_match'],
            ))),
        );

        $this->line('Range '.$from->toDateString().' to '.$to->toDateString().'; total provider cost '.Money::toUsd($report->total->providerCostNanos).' over '.$report->total->succeeded.' images.');

        if ($report->inFlight > 0) {
            $this->warn("{$report->inFlight} generation(s) are still in flight; a day can differ until they finish.");
        }

        if ($comparison->allMatch()) {
            $this->info('ALL DAYS MATCH');

            return self::SUCCESS;
        }

        $this->error('MISMATCH on '.implode(', ', $comparison->mismatchedDays()));

        return self::FAILURE;
    }

    /** The day an argument names, null when it was not given, false when it is not a real day. */
    private function day(string $argument): CarbonImmutable|false|null
    {
        $value = $this->argument($argument);

        if (! is_string($value) || $value === '') {
            return null;
        }

        $day = rescue(fn () => CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC'), null, report: false);

        return $day instanceof CarbonImmutable && $day->toDateString() === $value ? $day : false;
    }
}
