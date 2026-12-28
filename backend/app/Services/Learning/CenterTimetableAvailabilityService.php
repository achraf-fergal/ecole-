<?php

namespace App\Services\Learning;

use App\Exceptions\ScheduleVersionConflictException;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CenterTimetableAvailabilityService
{
    public function __construct(
        private EffectiveCohortScheduleResolver $scheduleResolver,
    ) {}

    public function normalize(array $payload): array
    {
        $version = (int) ($payload['version'] ?? 1);

        if ($version !== 1) {
            throw ValidationException::withMessages([
                'version' => ['Unsupported timetable availability version.'],
            ]);
        }

        $rawDays = $payload['days'] ?? [];

        if (! is_array($rawDays)) {
            throw ValidationException::withMessages([
                'days' => ['Days must be an object containing weekly periods.'],
            ]);
        }

        $days = [];

        for ($day = 1; $day <= 7; $day++) {
            $rows = $rawDays[(string) $day] ?? $rawDays[$day] ?? [];

            if (! is_array($rows)) {
                throw ValidationException::withMessages([
                    "days.{$day}" => ['Daily periods must be an array.'],
                ]);
            }

            if (count($rows) > 8) {
                throw ValidationException::withMessages([
                    "days.{$day}" => ['A day cannot contain more than 8 periods.'],
                ]);
            }

            $normalized = [];

            foreach (array_values($rows) as $index => $row) {
                if (! is_array($row)) {
                    throw ValidationException::withMessages([
                        "days.{$day}.{$index}" => ['Each period must be an object.'],
                    ]);
                }

                $start = $this->normalizeTime(
                    $row['start'] ?? null,
                    "days.{$day}.{$index}.start"
                );

                $end = $this->normalizeTime(
                    $row['end'] ?? null,
                    "days.{$day}.{$index}.end"
                );

                if ($end <= $start) {
                    throw ValidationException::withMessages([
                        "days.{$day}.{$index}.end" => [
                            'Period end must be after its start.',
                        ],
                    ]);
                }

                $normalized[] = [
                    'start' => $start,
                    'end' => $end,
                ];
            }

            usort(
                $normalized,
                static fn (array $a, array $b): int =>
                    strcmp($a['start'], $b['start'])
            );

            $previous = null;

            foreach ($normalized as $period) {
                if (
                    $previous !== null
                    && $period['start'] < $previous['end']
                ) {
                    throw ValidationException::withMessages([
                        "days.{$day}" => [
                            'Daily availability periods cannot overlap.',
                        ],
                    ]);
                }

                $previous = $period;
            }

            $days[(string) $day] = $normalized;
        }

        return [
            'version' => 1,
            'days' => $days,
        ];
    }

    /**
     * A lesson must fit completely inside one availability period.
     *
     * @param array<string, mixed> $availability
     */
    public function slotFits(
        CohortSchedule $slot,
        array $availability
    ): bool {
        $day = (string) $slot->day_of_week;

        $periods = $availability['days'][$day] ?? [];

        $start = substr((string) $slot->start_time, 0, 5);
        $end = substr((string) $slot->end_time, 0, 5);

        foreach ($periods as $period) {
            if (
                $start >= $period['start']
                && $end <= $period['end']
            ) {
                return true;
            }
        }

        return false;
    }

    public function assertSlotsFit(
        Center $center,
        iterable $slots
    ): void {
        $availability = $center->timetable_availability;

        // Backward compatibility for centers not configured yet.
        if (! is_array($availability)) {
            return;
        }

        foreach ($slots as $slot) {
            if ($slot->delivery_mode === 'online') {
                // The center's physical opening hours do not constrain online lessons.
                continue;
            }

            if (! $this->slotFits($slot, $availability)) {
                throw new ScheduleVersionConflictException(
                    'center_timetable_availability_conflict',
                    'The lesson is outside the center timetable availability.',
                    409,
                    [
                        'cohort_id' => (int) $slot->cohort_id,
                        'schedule_slot_id' => (int) $slot->id,
                        'day_of_week' => (int) $slot->day_of_week,
                        'start_time' => substr((string) $slot->start_time, 0, 5),
                        'end_time' => substr((string) $slot->end_time, 0, 5),
                    ]
                );
            }
        }
    }

    /**
     * Return every active or future published in-person slot that would fall
     * outside the proposed center opening windows.
     *
     * The resolver is evaluated at the later of "now" and the cohort start.
     * This includes cohorts that have not started yet but already have a
     * published schedule version.
     *
     * @param array<string, mixed> $availability
     * @return array<int, array<string, mixed>>
     */
    public function findPublishedSlotConflicts(
        Center $center,
        array $availability,
    ): array {
        $nowUtc = Carbon::now('UTC');
        $cohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->whereNotIn('status', [
                Cohort::STATUS_COMPLETED,
                Cohort::STATUS_CANCELLED,
            ])
            ->orderBy('id')
            ->get();

        $conflicts = [];

        foreach ($cohorts as $cohort) {
            $cohortStartsAt = $cohort->starts_at?->copy()->setTimezone('UTC');
            $cohortEndsAt = $cohort->ends_at?->copy()->setTimezone('UTC');

            if ($cohortEndsAt !== null && $cohortEndsAt->lte($nowUtc)) {
                continue;
            }

            $evaluationInstant = $cohortStartsAt !== null && $cohortStartsAt->gt($nowUtc)
                ? $cohortStartsAt
                : $nowUtc;

            $current = $this->scheduleResolver->resolveCurrent(
                $center,
                $cohort,
                $evaluationInstant,
            );
            $upcoming = $this->scheduleResolver->resolveUpcoming(
                $center,
                $cohort,
                $evaluationInstant,
            );

            // Avoid loading drafts and historical versions: only active/future
            // published schedules can constrain new physical opening hours.
            $versions = collect([$current])
                ->filter()
                ->merge($upcoming)
                ->unique('id')
                ->values();

            foreach ($versions as $version) {
                foreach ($version->schedules as $slot) {
                    // Center opening hours reserve physical premises only.
                    if ($slot->delivery_mode === 'online') {
                        continue;
                    }

                    if ($this->slotFits($slot, $availability)) {
                        continue;
                    }

                    $conflicts[] = [
                        'cohort_id' => (int) $cohort->id,
                        'cohort_name' => (string) $cohort->name,
                        'schedule_version_id' => (int) $version->id,
                        'schedule_version_number' => (int) $version->version_number,
                        'schedule_slot_id' => (int) $slot->id,
                        'day_of_week' => (int) $slot->day_of_week,
                        'start_time' => substr((string) $slot->start_time, 0, 5),
                        'end_time' => substr((string) $slot->end_time, 0, 5),
                        'reason' => 'outside_new_availability',
                    ];
                }
            }
        }

        return $conflicts;
    }

    private function normalizeTime(mixed $value, string $field): string
    {
        if (
            ! is_string($value)
            || ! preg_match(
                '/^(?:[01]\d|2[0-3]):[0-5]\d$/',
                $value
            )
        ) {
            throw ValidationException::withMessages([
                $field => ['Time must use HH:mm format.'],
            ]);
        }

        return $value;
    }
}