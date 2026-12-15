<?php

namespace App\Http\Requests\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * The UTC days an admin report covers, both inclusive. Defaults to the last 30 days
 * ending today, and allows at most 92, the same as GET /v1/usage, so every report
 * can be checked against Pixelforge in one call.
 */
class ReportRangeRequest extends FormRequest
{
    public const DEFAULT_DAYS = 30;

    public const MAX_DAYS = 92;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                [$from, $to] = $this->range();

                if ($from->greaterThan($to)) {
                    $validator->errors()->add('from', 'The start date must be on or before the end date.');
                } elseif ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
                    $validator->errors()->add('from', 'Pick at most '.self::MAX_DAYS.' days, the most Pixelforge reports at once.');
                }
            },
        ];
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    public function range(): array
    {
        $to = $this->filled('to')
            ? CarbonImmutable::createFromFormat('!Y-m-d', $this->string('to')->toString(), 'UTC')
            : CarbonImmutable::now('UTC')->startOfDay();

        $from = $this->filled('from')
            ? CarbonImmutable::createFromFormat('!Y-m-d', $this->string('from')->toString(), 'UTC')
            : $to->subDays(self::DEFAULT_DAYS - 1);

        return [$from, $to];
    }
}
