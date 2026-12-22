<?php

namespace App\Services\Learning;

use App\Models\Center;
use Illuminate\Support\Carbon;

class CenterReportingPeriodResolver
{
    /**
     * Resolve a rolling period using the Center's local calendar.
     *
     * @return array{
     *     key:string,
     *     label:string,
     *     timezone:string,
     *     starts_at:Carbon,
     *     ends_at:Carbon,
     *     local_start_date:string,
     *     local_end_date:string
     * }
     */
    public function resolve(
        Center $center,
        string $period,
        ?Carbon $referenceUtc = null
    ): array {
        $days = match ($period) {
            '7d' => 7,
            '90d' => 90,
            default => 30,
        };

        $label = match ($period) {
            '7d' => 'Last 7 days',
            '90d' => 'Last 90 days',
            default => 'Last 30 days',
        };

        $timezone = $center->timezone ?: config('app.timezone', 'UTC');
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            abort(500, 'Center timezone configuration is invalid.');
        }

        $endLocal = ($referenceUtc?->copy() ?? Carbon::now('UTC'))
            ->setTimezone($timezone);
        $startLocal = $endLocal->copy()->subDays($days);

        return [
            'key' => $period,
            'label' => $label,
            'timezone' => $timezone,
            'starts_at' => $startLocal->copy()->utc(),
            'ends_at' => $endLocal->copy()->utc(),
            'local_start_date' => $startLocal->toDateString(),
            'local_end_date' => $endLocal->toDateString(),
        ];
    }
}
