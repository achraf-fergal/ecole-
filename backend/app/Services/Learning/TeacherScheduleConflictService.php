<?php

namespace App\Services\Learning;
use Illuminate\Validation\ValidationException;
use App\Exceptions\ScheduleVersionConflictException;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\TeachingAssignment;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TeacherScheduleConflictService
{
    private const MAX_SLOT_DURATION_MINUTES = 1440;

    public function __construct(
        private LocalOccurrenceResolver $occurrenceResolver,
    ) {}

    /**
     * Lock selected teachers' assignments and every assignment in their Cohorts.
     * This captures schedule-level overrides used to resolve a competing slot's
     * effective team. Callers lock User and CenterUser rows first; all assignment
     * rows are then acquired together in Cohort/teacher/id order.
     *
     * @param  array<int, int>  $teacherIds
     * @return Collection<int, TeachingAssignment>
     */
    public function lockAssignmentsForTeacherIds(Center $center, array $teacherIds): Collection
    {
        $teacherIds = array_values(array_unique(array_map('intval', $teacherIds)));
        sort($teacherIds, SORT_NUMERIC);

        if ($teacherIds === []) {
            return collect();
        }

        $cohortIds = TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->whereIn('teacher_user_id', $teacherIds)
            ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->whereNotNull('cohort_id')
            ->distinct()
            ->pluck('cohort_id');

        return TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->where(function ($query) use ($teacherIds, $cohortIds): void {
                $query->whereIn('teacher_user_id', $teacherIds);
                if ($cohortIds->isNotEmpty()) {
                    $query->orWhereIn('cohort_id', $cohortIds);
                }
            })
            ->orderBy('cohort_id')
            ->orderBy('teacher_user_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->load('teacher:id,name');
    }

    
    public function assertScheduleAssignmentWithinVersionBounds(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $draftVersion,
        ?string $effectiveFrom,
        ?string $effectiveUntil,
    ): void {
        if ($effectiveFrom === null) {
            throw ValidationException::withMessages([
                'effective_from' => [
                    'An effective start date is required for a schedule assignment.',
                ],
            ]);
        }
    
        $timezone = $this->resolveVersionTimezone($draftVersion, $center);
    
        $versionStartDate = $draftVersion->getRawOriginal('effective_from_date');
        $versionStartDate = is_string($versionStartDate) ? $versionStartDate : null;
    
        if ($versionStartDate === null) {
            throw new ScheduleVersionConflictException(
                'invalid_version_boundary',
                'The draft schedule version has no effective start date.',
                409
            );
        }
    
        if ($effectiveFrom < $versionStartDate) {
            throw ValidationException::withMessages([
                'effective_from' => [
                    'Assignment cannot start before its parent schedule version.',
                ],
            ]);
        }
    
        $nowUtc = Carbon::now('UTC');
    
        $todayLocal = $nowUtc
            ->copy()
            ->setTimezone($timezone)
            ->toDateString();
    
        // For a future version, use its local-midnight UTC anchor.
        // For a version taking effect today, retain the actual current instant.
        $versionAnchorUtc = $versionStartDate > $todayLocal
            ? Carbon::createFromFormat(
                '!Y-m-d',
                $versionStartDate,
                $timezone
            )->setTimezone('UTC')
            : $nowUtc;
    
        // Reuse the same effective-version interval logic used by conflict checks.
        $versionInterval = $this->computeTargetVersionInterval(
            $center,
            $cohort,
            $draftVersion,
            $versionAnchorUtc
        );
    
        if ($versionInterval === null) {
            throw ValidationException::withMessages([
                'effective_from' => [
                    'The schedule assignment is outside the Cohort or Version lifetime.',
                ],
            ]);
        }
    
        $assignmentStartUtc = Carbon::createFromFormat(
            '!Y-m-d',
            $effectiveFrom,
            $timezone
        )->setTimezone('UTC');
    
        if (
            $versionInterval['until'] !== null
            && $assignmentStartUtc->greaterThanOrEqualTo($versionInterval['until'])
        ) {
            throw ValidationException::withMessages([
                'effective_from' => [
                    'Assignment must begin before the parent version ends.',
                ],
            ]);
        }
    
        if ($effectiveUntil !== null && $versionInterval['until'] !== null) {
            $assignmentEndUtc = Carbon::createFromFormat(
                '!Y-m-d',
                $effectiveUntil,
                $timezone
            )->setTimezone('UTC');
    
            if ($assignmentEndUtc->greaterThan($versionInterval['until'])) {
                throw ValidationException::withMessages([
                    'effective_until' => [
                        'Assignment cannot extend beyond the parent version boundary.',
                    ],
                ]);
            }
        }
    }
    

    /**
     * Hard-block teacher schedule conflicts across other active cohorts in the center
     * by resolving each recurring slot's teacher team (schedule-level overrides replace
     * inherited cohort-level assignments) and intersecting [from, until) UTC intervals.
     *
     * @param  Collection<int, CohortSchedule>  $slots
     */
    public function assertPublicationHasNoConflicts(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $targetVersion,
        Collection $slots,
        string $timezone,
        Collection $lockedAssignments,
        array $candidateTeacherIds,
        Carbon $effectiveFromAtUtc,
    ): void {
        if ($slots->isEmpty()) {
            return;
        }

        $targetInterval = $this->computeTargetVersionInterval($center, $cohort, $targetVersion, $effectiveFromAtUtc);
        if ($targetInterval === null) {
            return;
        }

        $targetAssignments = $lockedAssignments
            ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->cohort_id === (int) $cohort->id)
            ->values();

        $allTargetTeacherIds = $targetAssignments
            ->pluck('teacher_user_id')
            ->map(static fn ($teacherId): int => (int) $teacherId)
            ->unique()
            ->values()
            ->all();

        if (array_diff($allTargetTeacherIds, $candidateTeacherIds) !== []) {
            throw new ScheduleVersionConflictException(
                'teacher_assignments_changed',
                'Teacher assignments changed while the schedule was being published. Retry publication.',
                409
            );
        }

        // Resolve every slot from the final, locked assignment set.
        $targetSlotTeachers = [];
        foreach ($slots as $slot) {
            $resolved = $this->resolveSlotTeacherIntervals($slot, $targetAssignments, $targetInterval, $timezone);
            if ($resolved !== []) {
                $targetSlotTeachers[(int) $slot->id] = $resolved;
            }
        }

        if ($allTargetTeacherIds === []) {
            return;
        }

        $competingAssignments = $lockedAssignments
            ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->cohort_id !== (int) $cohort->id)
            ->filter(fn (TeachingAssignment $assignment): bool => in_array((int) $assignment->teacher_user_id, $allTargetTeacherIds, true))
            ->values();

        $otherCohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->whereIn('id', $competingAssignments->pluck('cohort_id')->unique()->values())
            ->whereNotIn('status', [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED])
            ->orderBy('id')
            ->get(['id', 'center_id', 'name', 'status', 'starts_at', 'ends_at']);

        if ($otherCohorts->isEmpty()) {
            return;
        }

        $otherAssignmentsByCohort = $lockedAssignments
            ->filter(fn (TeachingAssignment $assignment): bool => $otherCohorts->contains('id', $assignment->cohort_id))
            ->values()
            ->load('teacher:id,name')
            ->groupBy('cohort_id');

        $this->assertSlotsAgainstCohorts(
            $center,
            $slots,
            $targetSlotTeachers,
            $timezone,
            $targetInterval,
            $otherCohorts,
            $otherAssignmentsByCohort,
        );
    }

    /**
     * Validate the future team after a Cohort assignment is added or replaced.
     * The caller supplies all current assignments locked in the deterministic order.
     *
     * @param  Collection<int, TeachingAssignment>  $lockedAssignments
     * @param  array<int, int>  $excludedAssignmentIds
     */
    public function assertCohortAssignmentHasNoConflicts(
        Center $center,
        Cohort $cohort,
        TeachingAssignment $proposedAssignment,
        Collection $lockedAssignments,
        array $excludedAssignmentIds = [],
    ): void {
        $teacherId = (int) $proposedAssignment->teacher_user_id;
        $excludedAssignmentIds = array_map('intval', $excludedAssignmentIds);

        $targetAssignments = $lockedAssignments
            ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->cohort_id === (int) $cohort->id)
            ->reject(fn (TeachingAssignment $assignment): bool => in_array((int) $assignment->id, $excludedAssignmentIds, true))
            ->values();
        $targetAssignments->push($proposedAssignment);

        $competingAssignments = $lockedAssignments
            ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->cohort_id !== (int) $cohort->id)
            ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->teacher_user_id === $teacherId)
            ->values();

        if ($competingAssignments->isEmpty()) {
            return;
        }

        $otherCohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->whereIn('id', $competingAssignments->pluck('cohort_id')->unique()->values())
            ->whereNotIn('status', [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED])
            ->orderBy('id')
            ->get(['id', 'center_id', 'name', 'status', 'starts_at', 'ends_at']);

        if ($otherCohorts->isEmpty()) {
            return;
        }

        $otherAssignmentsByCohort = $lockedAssignments
            ->filter(fn (TeachingAssignment $assignment): bool => $otherCohorts->contains('id', $assignment->cohort_id))
            ->values()
            ->load('teacher:id,name')
            ->groupBy('cohort_id');
        $targetVersions = $this->publishedVersionIntervals($center, $cohort);

        foreach ($targetVersions as $targetEntry) {
            /** @var CohortScheduleVersion $targetVersion */
            $targetVersion = $targetEntry['version'];
            $targetInterval = $targetEntry['interval'];
            $timezone = $this->resolveVersionTimezone($targetVersion, $center);
            $targetVersion->loadMissing('schedules');

            $slots = $targetVersion->schedules;
            $targetSlotTeachers = [];
            foreach ($slots as $slot) {
                $resolved = $this->resolveSlotTeacherIntervals($slot, $targetAssignments, $targetInterval, $timezone);
                if (isset($resolved[$teacherId])) {
                    $targetSlotTeachers[(int) $slot->id] = [$teacherId => $resolved[$teacherId]];
                }
            }

            if ($targetSlotTeachers === []) {
                continue;
            }

            $this->assertSlotsAgainstCohorts(
                $center,
                $slots,
                $targetSlotTeachers,
                $timezone,
                $targetInterval,
                $otherCohorts,
                $otherAssignmentsByCohort,
            );
        }
    }

    /**
     * Validate the future team after a Draft schedule-scoped assignment is added.
     * The caller supplies all current assignments locked in deterministic order.
     *
     * @param  Collection<int, TeachingAssignment>  $lockedAssignments
     */
    public function assertScheduleAssignmentHasNoConflicts(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $draftVersion,
        CohortSchedule $slot,
        TeachingAssignment $proposedAssignment,
        Collection $lockedAssignments,
    ): void {
        $teacherId = (int) $proposedAssignment->teacher_user_id;
        $timezone = $this->resolveVersionTimezone($draftVersion, $center);

        $nowUtc = Carbon::now('UTC');
        $todayLocal = $nowUtc->copy()->setTimezone($timezone)->toDateString();
        $rawEffectiveDate = $draftVersion->getRawOriginal('effective_from_date');

        if ($draftVersion->effective_from_at_utc !== null) {
            $draftFromUtc = $draftVersion->effective_from_at_utc->copy()->setTimezone('UTC');
        } elseif (is_string($rawEffectiveDate) && $rawEffectiveDate > $todayLocal) {
            $draftFromUtc = Carbon::createFromFormat('!Y-m-d', $rawEffectiveDate, $timezone)->setTimezone('UTC');
        } else {
            $draftFromUtc = $nowUtc;
        }

        $targetInterval = $this->computeTargetVersionInterval($center, $cohort, $draftVersion, $draftFromUtc);
        if ($targetInterval === null) {
            return;
        }

        $targetAssignments = $lockedAssignments
            ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->cohort_id === (int) $cohort->id)
            ->values();
        $targetAssignments->push($proposedAssignment);

        $resolved = $this->resolveSlotTeacherIntervals($slot, $targetAssignments, $targetInterval, $timezone);
        if (! isset($resolved[$teacherId])) {
            return;
        }

        $competingAssignments = $lockedAssignments
            ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->cohort_id !== (int) $cohort->id)
            ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->teacher_user_id === $teacherId)
            ->values();

        if ($competingAssignments->isEmpty()) {
            return;
        }

        $otherCohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->whereIn('id', $competingAssignments->pluck('cohort_id')->unique()->values())
            ->whereNotIn('status', [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED])
            ->orderBy('id')
            ->get(['id', 'center_id', 'name', 'status', 'starts_at', 'ends_at']);

        if ($otherCohorts->isEmpty()) {
            return;
        }

        $otherAssignmentsByCohort = $lockedAssignments
            ->filter(fn (TeachingAssignment $assignment): bool => $otherCohorts->contains('id', $assignment->cohort_id))
            ->values()
            ->load('teacher:id,name')
            ->groupBy('cohort_id');

        $this->assertSlotsAgainstCohorts(
            $center,
            collect([$slot]),
            [(int) $slot->id => [$teacherId => $resolved[$teacherId]]],
            $timezone,
            $targetInterval,
            $otherCohorts,
            $otherAssignmentsByCohort,
        );
    }

    /**
     * @param  Collection<int, CohortSchedule>  $slots
     * @param  array<int, array<int, array<int, array{from: ?Carbon, until: ?Carbon}>>>  $targetSlotTeachers
     * @param  array{from: ?Carbon, until: ?Carbon}  $targetInterval
     * @param  Collection<int, Cohort>  $otherCohorts
     * @param  Collection<int, Collection<int, TeachingAssignment>>  $otherAssignmentsByCohort
     */
    private function assertSlotsAgainstCohorts(
        Center $center,
        Collection $slots,
        array $targetSlotTeachers,
        string $timezone,
        array $targetInterval,
        Collection $otherCohorts,
        Collection $otherAssignmentsByCohort,
    ): void {
        foreach ($otherCohorts as $otherCohort) {
            $otherCohortAssignments = $otherAssignmentsByCohort->get($otherCohort->id, collect());
            if ($otherCohortAssignments->isEmpty()) {
                continue;
            }

            foreach ($this->publishedVersionIntervals($center, $otherCohort) as $entry) {
                /** @var CohortScheduleVersion $otherVersion */
                $otherVersion = $entry['version'];
                $otherVersionInterval = $entry['interval'];

                if ($this->intersectIntervals($targetInterval, $otherVersionInterval) === null) {
                    continue;
                }

                $otherTimezone = $this->resolveVersionTimezone($otherVersion, $center);
                $otherVersion->loadMissing('schedules');

                foreach ($otherVersion->schedules as $otherSlot) {
                    $otherSlotTeachers = $this->resolveSlotTeacherIntervals(
                        $otherSlot,
                        $otherCohortAssignments,
                        $otherVersionInterval,
                        $otherTimezone
                    );

                    foreach ($slots as $slot) {
                        // Teachers may overlap across cohorts only when both lessons are online.
                        if ($slot->delivery_mode === 'online' && $otherSlot->delivery_mode === 'online') {
                            continue;
                        }

                        $slotTeachers = $targetSlotTeachers[(int) $slot->id] ?? [];
                        if ($slotTeachers === []) {
                            continue;
                        }

                        $sharedTeacherIds = array_intersect(
                            array_keys($slotTeachers),
                            array_keys($otherSlotTeachers)
                        );

                        foreach ($sharedTeacherIds as $teacherId) {
                            foreach ($this->findIntersectingIntervals(
                                $slotTeachers[$teacherId],
                                $otherSlotTeachers[$teacherId]
                            ) as $overlap) {
                                if (! $this->recurringOccurrencesOverlapInUtc(
                                    $slot,
                                    $timezone,
                                    $otherSlot,
                                    $otherTimezone,
                                    $overlap['from'],
                                    $overlap['until']
                                )) {
                                    continue;
                                }

                                $teacherName = $otherCohortAssignments
                                    ->firstWhere('teacher_user_id', $teacherId)
                                    ?->teacher?->name ?? "Teacher #{$teacherId}";

                                throw new ScheduleVersionConflictException(
                                    'teacher_schedule_conflict',
                                    "Teacher {$teacherName} has a schedule conflict with cohort '{$otherCohort->name}' on day {$slot->day_of_week}.",
                                    409,
                                    [
                                        'teacher_user_id' => $teacherId,
                                        'conflicting_cohort_id' => $otherCohort->id,
                                        'day_of_week' => (int) $slot->day_of_week,
                                    ]
                                );
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * Resolve teachers using temporal override semantics:
     * schedule overrides replace inherited cohort teachers only
     * while at least one override assignment is effective.
     *
     * @param  Collection<int, TeachingAssignment>  $assignments
     * @param  array{from: ?Carbon, until: ?Carbon}  $versionInterval
     * @return array<int, array<int, array{from: ?Carbon, until: ?Carbon}>>
     */
    private function resolveSlotTeacherIntervals(
        CohortSchedule $slot,
        Collection $assignments,
        array $versionInterval,
        string $timezone,
    ): array {
        $overrides = [];
        $inherited = [];

        foreach ($assignments as $assignment) {
            $interval = $this->intersectIntervals(
                $versionInterval,
                $this->assignmentUtcInterval($assignment, $timezone)
            );

            if ($interval === null) {
                continue;
            }

            $teacherId = (int) $assignment->teacher_user_id;

            if (
                $assignment->assignment_scope === TeachingAssignment::SCOPE_SCHEDULE
                && (int) $assignment->cohort_schedule_id === (int) $slot->id
            ) {
                $overrides[$teacherId][] = $interval;
            } elseif (
                $assignment->assignment_scope === TeachingAssignment::SCOPE_COHORT
            ) {
                $inherited[$teacherId][] = $interval;
            }
        }

        if ($overrides === []) {
            return $inherited;
        }

        // Union of all periods during which any slot override is active.
        $overrideCoverage = $this->mergeIntervals(
            array_merge(...array_values($overrides))
        );

        // Overrides are authoritative during their coverage.
        $resolved = $overrides;

        // Outside override coverage, restore the inherited Cohort team.
        foreach ($inherited as $teacherId => $intervals) {
            foreach ($intervals as $inheritedInterval) {
                $remaining = $this->subtractIntervals(
                    $inheritedInterval,
                    $overrideCoverage
                );

                if ($remaining !== []) {
                    $resolved[$teacherId] = array_merge(
                        $resolved[$teacherId] ?? [],
                        $remaining
                    );
                }
            }
        }

        return $resolved;
    }

    /**
     * Evaluate whether two recurring weekly slots have any overlapping occurrence in UTC
     * within the half-open intersection [overlapFrom, overlapUntil).
     *
     * Unbounded interval strategy:
     * When overlapUntil is null, weekly recurrence (+7 days) is strictly periodic whenever
     * the pair of IANA timezone offsets (offsetA, offsetB) is constant. Evaluating across
     * 54 weeks (378 days) from overlapFrom visits every annual DST regime, and checking any
     * scheduled DateTimeZone::getTransitions() within a 2-year tzdb lookahead ensures every
     * distinct offset transition is covered without an arbitrary 30/365-day blind spot.
     */
    private function recurringOccurrencesOverlapInUtc(
        CohortSchedule $slotA,
        string $tzA,
        CohortSchedule $slotB,
        string $tzB,
        ?Carbon $overlapFrom,
        ?Carbon $overlapUntil,
    ): bool {
        if ($overlapFrom === null) {
            return false;
        }

        if ($overlapUntil === null) {
            throw new ScheduleVersionConflictException(
                'unbounded_teacher_conflict_window',
                'Teacher schedule conflicts cannot be proven for an unbounded interval. Set an end date on the cohort and assignment, or publish a version with a finite end before retrying.',
                409,
                ['cohort_end_date_required_for_conflict_check' => true],
            );
        }

        $cursorLocal = $overlapFrom->copy()->subDay()->setTimezone($tzA)->startOfDay();
        while ((int) $cursorLocal->dayOfWeekIso !== (int) $slotA->day_of_week) {
            $cursorLocal->addDay();
        }

        $endLocal = $overlapUntil->copy()->setTimezone($tzA)->startOfDay()->addDay();

        while ($cursorLocal->lte($endLocal)) {
            $dateA = $cursorLocal->toDateString();
            $occStartA = $this->occurrenceResolver->resolve($dateA, (string) $slotA->start_time, $tzA);
            $occEndA = $this->occurrenceResolver->resolve($dateA, (string) $slotA->end_time, $tzA);

            if ($occStartA === null || $occEndA === null || $occEndA->lessThanOrEqualTo($occStartA)) {
                $cursorLocal->addWeek();

                continue;
            }

            $clippedAStart = $occStartA->greaterThan($overlapFrom) ? $occStartA : $overlapFrom;
            $clippedAEnd = $occEndA->lessThan($overlapUntil) ? $occEndA : $overlapUntil;

            if ($clippedAStart->lessThan($clippedAEnd)) {
                $candidateBStart = $clippedAStart->copy()->subMinutes(self::MAX_SLOT_DURATION_MINUTES)->setTimezone($tzB)->startOfDay();
                $candidateBEnd = $clippedAEnd->copy()->setTimezone($tzB)->startOfDay();

                for ($bDate = $candidateBStart->copy(); $bDate->lte($candidateBEnd); $bDate->addDay()) {
                    if ((int) $bDate->dayOfWeekIso !== (int) $slotB->day_of_week) {
                        continue;
                    }

                    $dateB = $bDate->toDateString();
                    $occStartB = $this->occurrenceResolver->resolve($dateB, (string) $slotB->start_time, $tzB);
                    $occEndB = $this->occurrenceResolver->resolve($dateB, (string) $slotB->end_time, $tzB);

                    if ($occStartB === null || $occEndB === null || $occEndB->lessThanOrEqualTo($occStartB)) {
                        continue;
                    }

                    $clippedBStart = $occStartB->greaterThan($overlapFrom) ? $occStartB : $overlapFrom;
                    $clippedBEnd = $occEndB->lessThan($overlapUntil) ? $occEndB : $overlapUntil;

                    if ($clippedAStart->lessThan($clippedBEnd) && $clippedBStart->lessThan($clippedAEnd)) {
                        return true;
                    }
                }
            }

            $cursorLocal->addWeek();
        }

        return false;
    }

    /**
     * @param  array<int, array{from: ?Carbon, until: ?Carbon}>  $listA
     * @param  array<int, array{from: ?Carbon, until: ?Carbon}>  $listB
     * @return array<int, array{from: ?Carbon, until: ?Carbon}>
     */
    private function findIntersectingIntervals(array $listA, array $listB): array
    {
        $intersections = [];

        foreach ($listA as $a) {
            foreach ($listB as $b) {
                $hit = $this->intersectIntervals($a, $b);
                if ($hit !== null) {
                    $intersections[] = $hit;
                }
            }
        }

        return $this->mergeIntervals($intersections);
    }

    /**
     * @param  array<int, array{from: ?Carbon, until: ?Carbon}>  $intervals
     * @return array<int, array{from: ?Carbon, until: ?Carbon}>
     */
    private function mergeIntervals(array $intervals): array
    {
        usort($intervals, static function ($a, $b): int {
            if ($a['from'] === null) {
                return $b['from'] === null ? 0 : -1;
            }
            if ($b['from'] === null) {
                return 1;
            }

            if ($a['from']->lessThan($b['from'])) {
                return -1;
            }

            return $a['from']->greaterThan($b['from']) ? 1 : 0;
        });

        $merged = [];

        foreach ($intervals as $interval) {
            if ($merged === []) {
                $merged[] = $interval;

                continue;
            }

            $lastIndex = count($merged) - 1;
            $last = $merged[$lastIndex];

            $touches = $last['until'] === null
                || $interval['from'] === null
                || $interval['from']->lessThanOrEqualTo($last['until']);

            if (! $touches) {
                $merged[] = $interval;

                continue;
            }

            if (
                $last['until'] !== null
                && (
                    $interval['until'] === null
                    || $interval['until']->greaterThan($last['until'])
                )
            ) {
                $merged[$lastIndex]['until'] = $interval['until']?->copy();
            }
        }

        return $merged;
    }

    /**
     * Subtract a sorted, disjoint list of override intervals from a single base interval.
     *
     * @param  array{from: ?Carbon, until: ?Carbon}  $base
     * @param  array<int, array{from: ?Carbon, until: ?Carbon}>  $coverage
     * @return array<int, array{from: ?Carbon, until: ?Carbon}>
     */
    private function subtractIntervals(array $base, array $coverage): array
    {
        $remaining = [$base];

        foreach ($coverage as $cut) {
            $next = [];

            foreach ($remaining as $part) {
                $overlap = $this->intersectIntervals($part, $cut);

                if ($overlap === null) {
                    $next[] = $part;

                    continue;
                }

                // Left remainder: [part.from, overlap.from)
                if (
                    $overlap['from'] !== null
                    && (
                        $part['from'] === null
                        || $part['from']->lessThan($overlap['from'])
                    )
                ) {
                    $next[] = [
                        'from' => $part['from']?->copy(),
                        'until' => $overlap['from']->copy(),
                    ];
                }

                // Right remainder: [overlap.until, part.until)
                if (
                    $overlap['until'] !== null
                    && (
                        $part['until'] === null
                        || $overlap['until']->lessThan($part['until'])
                    )
                ) {
                    $next[] = [
                        'from' => $overlap['until']->copy(),
                        'until' => $part['until']?->copy(),
                    ];
                }
            }

            $remaining = $next;

            if ($remaining === []) {
                break;
            }
        }

        return $remaining;
    }

    private function resolveVersionTimezone(CohortScheduleVersion $version, Center $center): string
    {
        $timezone = $version->timezone_snapshot;
        if (! is_string($timezone) || trim($timezone) === '' || ! in_array(trim($timezone), DateTimeZone::listIdentifiers(), true)) {
            throw new ScheduleVersionConflictException(
                'corrupted_timezone_snapshot',
                "Published schedule version {$version->id} has an invalid timezone snapshot. Repair the stored version data before retrying publication.",
                409,
                ['schedule_version_id' => $version->id],
            );
        }

        return trim($timezone);
    }

    /**
     * @return ?array{from: ?Carbon, until: ?Carbon}
     */
    private function computeTargetVersionInterval(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $targetVersion,
        Carbon $effectiveFromAtUtc,
    ): ?array {
        $cohortBounds = $this->cohortUtcInterval($cohort);
        if ($cohortBounds === null) {
            return null;
        }

        $nextEffectiveFromRaw = CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->where('id', '!=', $targetVersion->id)
            ->where('effective_from_at_utc', '>', $effectiveFromAtUtc->format('Y-m-d H:i:s.u'))
            ->orderBy('effective_from_at_utc')
            ->lockForUpdate()
            ->value('effective_from_at_utc');

        /** @var Carbon|null $versionUntil */
        $versionUntil = $targetVersion->effective_until_at_utc?->copy()->setTimezone('UTC');
        if ($nextEffectiveFromRaw !== null) {
            $nextEffectiveFrom = Carbon::parse($nextEffectiveFromRaw, 'UTC');
            if ($versionUntil === null || $nextEffectiveFrom->lt($versionUntil)) {
                $versionUntil = $nextEffectiveFrom;
            }
        }

        return $this->intersectIntervals(
            ['from' => $effectiveFromAtUtc->copy()->setTimezone('UTC'), 'until' => $versionUntil],
            $cohortBounds
        );
    }

    /**
     * @return array<int, array{version: CohortScheduleVersion, interval: array{from: ?Carbon, until: ?Carbon}}>
     */
    private function publishedVersionIntervals(Center $center, Cohort $cohort): array
    {
        $cohortBounds = $this->cohortUtcInterval($cohort);
        if ($cohortBounds === null) {
            return [];
        }

        $versions = CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->whereNotNull('effective_from_at_utc')
            ->orderBy('effective_from_at_utc')
            ->orderBy('version_number')
            ->orderBy('id')
            ->lockForUpdate()
            ->with('schedules')
            ->get()
            ->values();

        $results = [];
        $count = $versions->count();

        for ($i = 0; $i < $count; $i++) {
            /** @var CohortScheduleVersion $current */
            $current = $versions[$i];
            $from = $current->effective_from_at_utc->copy()->setTimezone('UTC');
            /** @var Carbon|null $until */
            $until = $current->effective_until_at_utc?->copy()->setTimezone('UTC');

            // Any subsequent published version (or higher revision at the exact same instant) supersedes $current.
            if ($i + 1 < $count) {
                /** @var CohortScheduleVersion $next */
                $next = $versions[$i + 1];
                $nextFrom = $next->effective_from_at_utc->copy()->setTimezone('UTC');
                if ($until === null || $nextFrom->lt($until)) {
                    $until = $nextFrom;
                }
            }

            $interval = $this->intersectIntervals(['from' => $from, 'until' => $until], $cohortBounds);
            if ($interval !== null) {
                $results[] = [
                    'version' => $current,
                    'interval' => $interval,
                ];
            }
        }

        return $results;
    }

    /**
     * @return ?array{from: ?Carbon, until: ?Carbon}
     */
    private function cohortUtcInterval(Cohort $cohort): ?array
    {
        $from = $cohort->starts_at?->copy()->setTimezone('UTC');
        $until = $cohort->ends_at?->copy()->setTimezone('UTC');

        if ($from !== null && $until !== null && $until->lessThanOrEqualTo($from)) {
            return null;
        }

        return ['from' => $from, 'until' => $until];
    }

    /**
     * Aligns with TeachingAssignment::scopeEffectiveOn(): effective_from inclusive, effective_until exclusive.
     *
     * @return array{from: ?Carbon, until: ?Carbon}
     */
    private function assignmentUtcInterval(TeachingAssignment $assignment, string $timezone): array
    {
        // Proposed assignments are checked before they are persisted. Eloquent's
        // getRawOriginal() is empty for those new models, so fall back to their
        // raw attributes instead of treating an explicit start/end as unbounded.
        $attributes = $assignment->getAttributes();
        $effectiveFrom = $assignment->getRawOriginal('effective_from')
            ?? ($attributes['effective_from'] ?? null);
        $effectiveUntil = $assignment->getRawOriginal('effective_until')
            ?? ($attributes['effective_until'] ?? null);
        $effectiveFrom = is_string($effectiveFrom) ? $effectiveFrom : null;
        $effectiveUntil = is_string($effectiveUntil) ? $effectiveUntil : null;

        $from = $effectiveFrom !== null
            ? Carbon::createFromFormat('!Y-m-d', (string) $effectiveFrom, $timezone)->setTimezone('UTC')
            : null;
        $until = $effectiveUntil !== null
            ? Carbon::createFromFormat('!Y-m-d', (string) $effectiveUntil, $timezone)->setTimezone('UTC')
            : null;

        return ['from' => $from, 'until' => $until];
    }

    /**
     * @param  array{from: ?Carbon, until: ?Carbon}  $a
     * @param  array{from: ?Carbon, until: ?Carbon}  $b
     * @return ?array{from: ?Carbon, until: ?Carbon}
     */
    private function intersectIntervals(array $a, array $b): ?array
    {
        $from = $a['from'];
        if ($b['from'] !== null && ($from === null || $b['from']->gt($from))) {
            $from = $b['from']->copy();
        } elseif ($from !== null) {
            $from = $from->copy();
        }

        $until = $a['until'];
        if ($b['until'] !== null && ($until === null || $b['until']->lt($until))) {
            $until = $b['until']->copy();
        } elseif ($until !== null) {
            $until = $until->copy();
        }

        if ($from !== null && $until !== null && $until->lessThanOrEqualTo($from)) {
            return null;
        }

        return ['from' => $from, 'until' => $until];
    }
}
