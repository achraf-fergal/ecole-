<?php

namespace App\Services\Learning;

use App\Exceptions\ScheduleVersionConflictException;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class CohortLocationConflictService
{
    public function __construct(
        private LocalOccurrenceResolver $occurrenceResolver,
    ) {}

    /**
     * Prevent two in-person lessons from reserving the same room at overlapping times.
     *
     * @param  Collection<int, CohortSchedule>  $slots
     */
    public function assertNoConflicts(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $targetVersion,
        Collection $slots,
        Carbon $effectiveFromAtUtc,
    ): void {
        $targetRooms = $slots
            ->filter(fn (CohortSchedule $slot): bool => $slot->delivery_mode === 'in_person')
            ->mapWithKeys(function (CohortSchedule $slot) use ($cohort): array {
                $room = trim((string) ($slot->location_label ?: $cohort->location_label));

                return $room === '' ? [] : [(int) $slot->id => mb_strtolower($room)];
            });

        if ($targetRooms->isEmpty()) {
            return;
        }

        $targetInterval = $this->versionInterval(
            $center,
            $cohort,
            $targetVersion,
            $effectiveFromAtUtc->copy()->setTimezone('UTC'),
        );
        if ($targetInterval === null) {
            return;
        }

        $competingVersions = CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->where('cohort_id', '!=', $cohort->id)
            ->whereNotNull('effective_from_at_utc')
            ->orderBy('cohort_id')
            ->orderBy('effective_from_at_utc')
            ->orderBy('version_number')
            ->orderBy('id')
            ->lockForUpdate()
            ->with('schedules')
            ->get()
            ->groupBy('cohort_id');

        if ($competingVersions->isEmpty()) {
            return;
        }

        $cohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->whereIn('id', $competingVersions->keys())
            ->whereNotIn('status', [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED])
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        foreach ($competingVersions as $cohortId => $versions) {
            /** @var Cohort|null $otherCohort */
            $otherCohort = $cohorts->get($cohortId);
            if ($otherCohort === null) {
                continue;
            }

            foreach ($versions as $index => $otherVersion) {
                $otherInterval = $this->publishedVersionInterval($otherCohort, $versions, $index);
                $overlap = $this->intersectIntervals($targetInterval, $otherInterval);
                if ($overlap === null) {
                    continue;
                }

                $otherTimezone = $this->resolveTimezone($otherVersion, $center);
                foreach ($otherVersion->schedules as $otherSlot) {
                    if ($otherSlot->delivery_mode !== 'in_person') {
                        continue;
                    }

                    $otherRoom = trim((string) ($otherSlot->location_label ?: $otherCohort->location_label));
                    if ($otherRoom === '') {
                        continue;
                    }

                    $normalizedOtherRoom = mb_strtolower($otherRoom);
                    foreach ($slots as $slot) {
                        if (($targetRooms->get((int) $slot->id) ?? null) !== $normalizedOtherRoom) {
                            continue;
                        }

                        $targetTimezone = $this->resolveTimezone($targetVersion, $center);
                        if ($this->recurrencesOverlap($slot, $targetTimezone, $otherSlot, $otherTimezone, $overlap)) {
                            throw new ScheduleVersionConflictException(
                                'cohort_location_conflict',
                                "Room {$otherRoom} conflicts with cohort '{$otherCohort->name}'.",
                                409,
                                [
                                    'location' => $otherRoom,
                                    'schedule_slot_id' => (int) $slot->id,
                                    'conflicting_schedule_slot_id' => (int) $otherSlot->id,
                                    'conflicting_cohort_id' => (int) $otherCohort->id,
                                    'day_of_week' => (int) $slot->day_of_week,
                                ]
                            );
                        }
                    }
                }
            }
        }
    }

    /** @return ?array{from: ?Carbon, until: ?Carbon} */
    private function versionInterval(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $version,
        Carbon $effectiveFromAtUtc,
    ): ?array {
        $nextEffectiveFrom = CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->where('id', '!=', $version->id)
            ->where('effective_from_at_utc', '>', $effectiveFromAtUtc->format('Y-m-d H:i:s.u'))
            ->orderBy('effective_from_at_utc')
            ->orderBy('id')
            ->lockForUpdate()
            ->value('effective_from_at_utc');

        $until = $version->effective_until_at_utc?->copy()->setTimezone('UTC');
        if ($nextEffectiveFrom !== null) {
            $next = Carbon::parse($nextEffectiveFrom, 'UTC');
            if ($until === null || $next->lt($until)) {
                $until = $next;
            }
        }

        return $this->intersectIntervals(
            ['from' => $effectiveFromAtUtc, 'until' => $until],
            $this->cohortInterval($cohort),
        );
    }

    /**
     * @param  Collection<int, CohortScheduleVersion>  $versions
     * @return array{from: ?Carbon, until: ?Carbon}
     */
    private function publishedVersionInterval(Cohort $cohort, Collection $versions, int $index): array
    {
        /** @var CohortScheduleVersion $version */
        $version = $versions[$index];
        $from = $version->effective_from_at_utc?->copy()->setTimezone('UTC');
        $until = $version->effective_until_at_utc?->copy()->setTimezone('UTC');

        if (isset($versions[$index + 1])) {
            $nextFrom = $versions[$index + 1]->effective_from_at_utc?->copy()->setTimezone('UTC');
            if ($nextFrom !== null && ($until === null || $nextFrom->lt($until))) {
                $until = $nextFrom;
            }
        }

        return $this->intersectIntervals(
            ['from' => $from, 'until' => $until],
            $this->cohortInterval($cohort),
        ) ?? ['from' => $from, 'until' => $from];
    }

    /** @return array{from: ?Carbon, until: ?Carbon} */
    private function cohortInterval(Cohort $cohort): array
    {
        return [
            'from' => $cohort->starts_at?->copy()->setTimezone('UTC'),
            'until' => $cohort->ends_at?->copy()->setTimezone('UTC'),
        ];
    }

    /**
     * @param  array{from: ?Carbon, until: ?Carbon}  $first
     * @param  array{from: ?Carbon, until: ?Carbon}  $second
     * @return ?array{from: ?Carbon, until: ?Carbon}
     */
    private function intersectIntervals(array $first, array $second): ?array
    {
        $from = $first['from'];
        if ($second['from'] !== null && ($from === null || $second['from']->gt($from))) {
            $from = $second['from']->copy();
        } elseif ($from !== null) {
            $from = $from->copy();
        }

        $until = $first['until'];
        if ($second['until'] !== null && ($until === null || $second['until']->lt($until))) {
            $until = $second['until']->copy();
        } elseif ($until !== null) {
            $until = $until->copy();
        }

        if ($from !== null && $until !== null && $until->lte($from)) {
            return null;
        }

        return ['from' => $from, 'until' => $until];
    }

    /**
     * @param  array{from: ?Carbon, until: ?Carbon}  $interval
     */
    private function recurrencesOverlap(
        CohortSchedule $first,
        string $firstTimezone,
        CohortSchedule $second,
        string $secondTimezone,
        array $interval,
    ): bool {
        $from = $interval['from'];
        $until = $interval['until'];
        if ($from === null) {
            return false;
        }

        if ($until === null) {
            if ($firstTimezone !== $secondTimezone) {
                throw new ScheduleVersionConflictException(
                    'unbounded_location_conflict_window',
                    'Room schedule conflicts cannot be proven across differing timezones without a finite cohort end date.',
                    409,
                    ['cohort_end_date_required_for_location_conflict_check' => true],
                );
            }

            return (int) $first->day_of_week === (int) $second->day_of_week
                && substr((string) $first->start_time, 0, 5) < substr((string) $second->end_time, 0, 5)
                && substr((string) $second->start_time, 0, 5) < substr((string) $first->end_time, 0, 5);
        }

        $cursor = $from->copy()->subDay()->setTimezone($firstTimezone)->startOfDay();
        $end = $until->copy()->setTimezone($firstTimezone)->startOfDay()->addDay();

        while ($cursor->lte($end)) {
            if ((int) $cursor->dayOfWeekIso === (int) $first->day_of_week) {
                $date = $cursor->toDateString();
                $firstStart = $this->occurrenceResolver->resolve($date, (string) $first->start_time, $firstTimezone);
                $firstEnd = $this->occurrenceResolver->resolve($date, (string) $first->end_time, $firstTimezone);

                if ($firstStart !== null && $firstEnd !== null && $firstEnd->gt($firstStart)) {
                    $clippedStart = $firstStart->gt($from) ? $firstStart : $from;
                    $clippedEnd = $firstEnd->lt($until) ? $firstEnd : $until;

                    if ($clippedStart->lt($clippedEnd)) {
                        $candidateStart = $clippedStart->copy()->subDay()->setTimezone($secondTimezone)->startOfDay();
                        $candidateEnd = $clippedEnd->copy()->setTimezone($secondTimezone)->startOfDay();

                        while ($candidateStart->lte($candidateEnd)) {
                            if ((int) $candidateStart->dayOfWeekIso === (int) $second->day_of_week) {
                                $secondDate = $candidateStart->toDateString();
                                $secondStart = $this->occurrenceResolver->resolve($secondDate, (string) $second->start_time, $secondTimezone);
                                $secondEnd = $this->occurrenceResolver->resolve($secondDate, (string) $second->end_time, $secondTimezone);

                                if (
                                    $secondStart !== null
                                    && $secondEnd !== null
                                    && $secondEnd->gt($secondStart)
                                    && $clippedStart->lt($secondEnd)
                                    && $secondStart->lt($clippedEnd)
                                ) {
                                    return true;
                                }
                            }

                            $candidateStart->addDay();
                        }
                    }
                }
            }

            $cursor->addDay();
        }

        return false;
    }

    private function resolveTimezone(CohortScheduleVersion $version, Center $center): string
    {
        $timezone = trim((string) ($version->timezone_snapshot ?: $center->timezone));
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new ScheduleVersionConflictException(
                'corrupted_timezone_snapshot',
                "Published schedule version {$version->id} has an invalid timezone snapshot.",
                409,
                ['schedule_version_id' => (int) $version->id],
            );
        }

        return $timezone;
    }
}
