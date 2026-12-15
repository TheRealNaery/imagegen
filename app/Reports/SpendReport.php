<?php

namespace App\Reports;

use App\Generations\GenerationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Credit spend, provider cost and profit per UTC day, per user, and per day for each user.
 *
 * Everything is bucketed by the UTC day Pixelforge says a generation COMPLETED, because
 * that is the day GET /v1/usage bills it on. A generation created at 23:59 and finished
 * at 00:01 belongs to the second day here and there. The charge goes in the same bucket
 * as the cost it was derived from, so each day's profit is the margin on that day's
 * images. Failed generations are counted but are free on both sides.
 */
final readonly class SpendReport
{
    /**
     * @param  array<string, SpendLine>  $days  every UTC day of the range, newest first, keyed by YYYY-MM-DD
     * @param  list<array{user: ReportUser, line: SpendLine}>  $users  users with activity, biggest spenders first
     * @param  list<array{date: string, user: ReportUser, line: SpendLine}>  $dayUsers  newest day first
     * @param  int  $inFlight  generations Pixelforge may still finish and bill (accepted or possibly accepted)
     */
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $days,
        public array $users,
        public array $dayUsers,
        public SpendLine $total,
        public int $inFlight,
    ) {}

    /** Both dates are UTC calendar days and inclusive, like GET /v1/usage. */
    public static function build(CarbonImmutable $from, CarbonImmutable $to): self
    {
        $from = $from->utc()->startOfDay();
        $to = $to->utc()->startOfDay();

        $rows = DB::table('generations')
            ->join('users', 'users.id', '=', 'generations.user_id')
            ->whereIn('generations.status', [GenerationStatus::Succeeded->value, GenerationStatus::Failed->value])
            ->where('generations.completed_at', '>=', $from)
            ->where('generations.completed_at', '<', $to->addDay())
            ->selectRaw("to_char(generations.completed_at, 'YYYY-MM-DD') as day")
            ->selectRaw('users.id as user_id, users.name as user_name, users.email as user_email')
            ->selectRaw('count(*) filter (where generations.status = ?) as succeeded', [GenerationStatus::Succeeded->value])
            ->selectRaw('count(*) filter (where generations.status = ?) as failed', [GenerationStatus::Failed->value])
            ->selectRaw('coalesce(sum(generations.charge_nanos), 0) as charged_nanos')
            ->selectRaw('coalesce(sum(generations.provider_cost_nanos), 0) as provider_cost_nanos')
            ->selectRaw('coalesce(sum(generations.input_text_tokens), 0) as input_text_tokens')
            ->selectRaw('coalesce(sum(generations.input_image_tokens), 0) as input_image_tokens')
            ->selectRaw('coalesce(sum(generations.output_tokens), 0) as output_tokens')
            ->selectRaw('coalesce(sum(generations.reasoning_tokens), 0) as reasoning_tokens')
            ->groupByRaw("to_char(generations.completed_at, 'YYYY-MM-DD'), users.id, users.name, users.email")
            ->orderByDesc('day')
            ->orderBy('user_id')
            ->get();

        $days = [];
        for ($day = $to; $day->greaterThanOrEqualTo($from); $day = $day->subDay()) {
            $days[$day->toDateString()] = new SpendLine;
        }

        /** @var array<int, array{user: ReportUser, line: SpendLine}> $users */
        $users = [];
        $dayUsers = [];
        $total = new SpendLine;

        foreach ($rows as $row) {
            $line = SpendLine::fromRow($row);
            $user = new ReportUser((int) $row->user_id, (string) $row->user_name, (string) $row->user_email);

            $days[$row->day] = ($days[$row->day] ?? new SpendLine)->plus($line);
            $users[$user->id] = [
                'user' => $user,
                'line' => ($users[$user->id]['line'] ?? new SpendLine)->plus($line),
            ];
            $dayUsers[] = ['date' => (string) $row->day, 'user' => $user, 'line' => $line];
            $total = $total->plus($line);
        }

        $users = array_values($users);
        usort($users, fn (array $a, array $b): int => [$b['line']->chargedNanos, $a['user']->id] <=> [$a['line']->chargedNanos, $b['user']->id]);

        $inFlight = DB::table('generations')
            ->whereIn('status', [GenerationStatus::Queued->value, GenerationStatus::Processing->value])
            ->orWhere(fn ($query) => $query
                ->where('status', GenerationStatus::Pending->value)
                ->where('submit_outcome_unknown', true))
            ->count();

        return new self($from, $to, $days, $users, $dayUsers, $total, $inFlight);
    }
}
