<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReportRangeRequest;
use App\Pixelforge\Exceptions\PixelforgeException;
use App\Pixelforge\PixelforgeClient;
use App\Reports\SpendLine;
use App\Reports\SpendReport;
use App\Reports\UsageComparison;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    /**
     * Credit spend, provider cost and profit per day and per user, with each day's
     * provider cost checked against Pixelforge's GET /v1/usage.
     */
    public function __invoke(ReportRangeRequest $request, PixelforgeClient $pixelforge): Response
    {
        [$from, $to] = $request->range();
        $report = SpendReport::build($from, $to);

        $comparison = null;
        $pixelforgeError = null;

        try {
            $comparison = UsageComparison::of($report, $pixelforge->usage($from, $to));
        } catch (PixelforgeException $exception) {
            Log::warning('Admin report: could not read Pixelforge usage.', ['exception' => $exception]);
            $pixelforgeError = 'Pixelforge usage could not be read just now, so this report shows only our own records. Reload to try again.';
        }

        $pixelforgeDays = $comparison?->toArray() ?? [];

        return Inertia::render('admin/Report', [
            'range' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'max_days' => ReportRangeRequest::MAX_DAYS,
            ],
            'total' => $report->total->toArray(),
            'days' => array_map(
                fn (string $date, SpendLine $line): array => [
                    'date' => $date,
                    ...$line->toArray(),
                    'pixelforge' => $pixelforgeDays[$date] ?? null,
                ],
                array_keys($report->days),
                array_values($report->days),
            ),
            'users' => array_map(
                fn (array $row): array => ['user' => $row['user']->toArray(), ...$row['line']->toArray()],
                $report->users,
            ),
            'day_users' => array_map(
                fn (array $row): array => ['date' => $row['date'], 'user' => $row['user']->toArray(), ...$row['line']->toArray()],
                $report->dayUsers,
            ),
            'in_flight' => $report->inFlight,
            'pixelforge' => [
                'available' => $comparison !== null,
                'error' => $pixelforgeError,
                'all_match' => $comparison?->allMatch(),
                'mismatched_days' => $comparison?->mismatchedDays() ?? [],
            ],
        ]);
    }
}
