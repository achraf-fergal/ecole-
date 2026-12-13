<?php

namespace App\Services\Learning;

use App\Exceptions\ScheduleVersionConflictException;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\Course;
use App\Models\TeachingAssignment;
use App\Models\User;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PublishCohortScheduleVersionService
{
    private const MAX_SLOT_DURATION_MINUTES = 1440;

    public function __construct(
        private CohortScheduleVersionService $versionService,
        private LocalOccurrenceResolver $occurrenceResolver,
        private TeacherMembershipLockService $membershipLocks,
    ) {}

    /**
     * Atomically validate and publish a Draft schedule version.
     * Repeated publish calls on an already-published version return it idempotently.
     *
     * @param  array<string, mixed>  $payload
     */
    public function publish(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $version,
        User $actor,
        array $payload = [],
    ): CohortScheduleVersion {
        if ((int) $cohort->center_id !== (int) $center->id) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Cohort does not belong to this center.'],
            ]);
        }

        $candidateTeacherIds = TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->orderBy('teacher_user_id')
            ->pluck('teacher_user_id')
            ->map(static fn ($teacherId): int => (int) $teacherId)
            ->unique()
            ->values()
            ->all();

        // Lock order: Course, Cohort, target Version, User IDs, CenterUser rows,
        // TeachingAssignment rows, then competing published Version rows.
        return DB::transaction(function () use ($center, $cohort, $version, $actor, $payload, $candidateTeacherIds): CohortScheduleVersion {
            Course::query()
                ->forCenter($center->id)
                ->whereKey($cohort->course_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Cohort $lockedCohort */
            $lockedCohort = Cohort::query()
                ->forCenter($center->id)
                ->whereKey($cohort->id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var CohortScheduleVersion $lockedVersion */
            $lockedVersion = CohortScheduleVersion::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $lockedCohort->id)
                ->whereKey($version->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedVersion->status === CohortScheduleVersion::STATUS_PUBLISHED) {
                return $lockedVersion->load('schedules');
            }

            if ($lockedVersion->status !== CohortScheduleVersion::STATUS_DRAFT) {
                throw new ScheduleVersionConflictException(
                    'invalid_lifecycle_state',
                    'Only a draft schedule version can be published.',
                    409
                );
            }

            if (in_array($lockedCohort->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'cohort' => ['Schedule versions cannot be published for completed or cancelled cohorts.'],
                ]);
            }

            if (isset($payload['lock_version']) && (int) $payload['lock_version'] !== (int) $lockedVersion->lock_version) {
                throw new ScheduleVersionConflictException(
                    'stale_version',
                    'The draft schedule version has been modified by another request.',
                    409,
                    ['current_lock_version' => (int) $lockedVersion->lock_version]
                );
            }

            $timezone = $this->resolveValidatedTimezone($center, $lockedVersion);
            $nowUtc = Carbon::now('UTC');
            $todayLocal = $nowUtc->copy()->setTimezone($timezone)->toDateString();

            $rawEffectiveDate = $payload['effective_from_date']
                ?? $lockedVersion->getRawOriginal('effective_from_date')
                ?? $todayLocal;

            if (! is_string($rawEffectiveDate)) {
                throw ValidationException::withMessages([
                    'effective_from_date' => ['Effective date must be formatted as Y-m-d.'],
                ]);
            }

            $parsedDate = Carbon::createFromFormat('!Y-m-d', $rawEffectiveDate);
            if (! $parsedDate || $parsedDate->format('Y-m-d') !== $rawEffectiveDate) {
                throw ValidationException::withMessages([
                    'effective_from_date' => ['Effective date must be a valid Y-m-d calendar date.'],
                ]);
            }

            if ($rawEffectiveDate < $todayLocal) {
                throw ValidationException::withMessages([
                    'effective_from_date' => ['Effective date cannot be in the past relative to the center timezone.'],
                ]);
            }

            $effectiveFromAtUtc = $rawEffectiveDate === $todayLocal
                ? $nowUtc->copy()
                : Carbon::createFromFormat('!Y-m-d', $rawEffectiveDate, $timezone)->setTimezone('UTC');

            if ($lockedCohort->ends_at !== null && $effectiveFromAtUtc->greaterThanOrEqualTo($lockedCohort->ends_at->copy()->setTimezone('UTC'))) {
                throw ValidationException::withMessages([
                    'effective_from_date' => ['Effective date must be before the cohort end date.'],
                ]);
            }

            if ($rawEffectiveDate > $todayLocal) {
                $duplicateFutureExists = CohortScheduleVersion::query()
                    ->where('center_id', $center->id)
                    ->where('cohort_id', $lockedCohort->id)
                    ->where('id', '!=', $lockedVersion->id)
                    ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
                    ->whereDate('effective_from_date', $rawEffectiveDate)
                    ->lockForUpdate()
                    ->exists();

                if ($duplicateFutureExists) {
                    throw new ScheduleVersionConflictException(
                        'duplicate_future_effective_date',
                        "A published schedule version already exists for future effective date {$rawEffectiveDate}.",
                        409
                    );
                }
            }

            $currentBaseAtAnchor = $this->findEffectivePublishedAt($center, $lockedCohort, $effectiveFromAtUtc);

            if (array_key_exists('expected_base_version_id', $payload)) {
                $expectedBase = $payload['expected_base_version_id'] !== null
                    ? (int) $payload['expected_base_version_id']
                    : null;
                if ($expectedBase !== $currentBaseAtAnchor?->id) {
                    throw new ScheduleVersionConflictException(
                        'stale_base',
                        'A newer schedule version became effective since this draft was created.',
                        409,
                        ['current_base_version_id' => $currentBaseAtAnchor?->id]
                    );
                }
            } elseif (
                $lockedVersion->copied_from_version_id !== null
                && $currentBaseAtAnchor !== null
                && (int) $currentBaseAtAnchor->id !== (int) $lockedVersion->copied_from_version_id
            ) {
                throw new ScheduleVersionConflictException(
                    'stale_base',
                    'A newer schedule version was published after this draft was branched.',
                    409,
                    ['current_base_version_id' => $currentBaseAtAnchor->id]
                );
            }

            /** @var Collection<int, CohortSchedule> $slots */
            $slots = CohortSchedule::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $lockedCohort->id)
                ->where('schedule_version_id', $lockedVersion->id)
                ->orderBy('day_of_week')
                ->orderBy('start_time')
                ->orderBy('id')
                ->get();

            $slotArrays = $slots->map(static fn (CohortSchedule $slot): array => [
                'day_of_week' => (int) $slot->day_of_week,
                'start_time' => (string) $slot->start_time,
                'end_time' => (string) $slot->end_time,
            ])->all();

            $this->versionService->assertNoSlotOverlaps($slotArrays);
            $this->assertNoTeacherScheduleConflicts(
                $center,
                $lockedCohort,
                $lockedVersion,
                $slots,
                $timezone,
                $candidateTeacherIds,
                $effectiveFromAtUtc
            );

            $lockedVersion->update([
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                'effective_from_date' => $rawEffectiveDate,
                'effective_from_at_utc' => $effectiveFromAtUtc->format('Y-m-d H:i:s.u'),
                'published_at' => $nowUtc->format('Y-m-d H:i:s'),
                'published_by_user_id' => $actor->id,
                'lock_version' => ((int) $lockedVersion->lock_version) + 1,
            ]);

            return $lockedVersion->fresh(['schedules']);
        }, 3);
    }

    private function findEffectivePublishedAt(
        Center $center,
        Cohort $cohort,
        Carbon $instantUtc,
    ): ?CohortScheduleVersion {
        $instantKey = $instantUtc->format('Y-m-d H:i:s.u');

        return CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->where('effective_from_at_utc', '<=', $instantKey)
            ->where(function ($query) use ($instantKey): void {
                $query->whereNull('effective_until_at_utc')
                    ->orWhere('effective_until_at_utc', '>', $instantKey);
            })
            ->orderByDesc('effective_from_at_utc')
            ->orderByDesc('version_number')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Hard-block teacher schedule conflicts across other active cohorts in the center
     * by resolving each recurring slot's teacher team (schedule-level overrides replace
     * inherited cohort-level assignments) and intersecting [from, until) UTC intervals.
     *
     * @param  Collection<int, CohortSchedule>  $slots
     */
    private function assertNoTeacherScheduleConflicts(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $targetVersion,
        Collection $slots,
        string $timezone,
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

        // Course and Cohort locks prevent assignment writers from changing the target set.
        // Candidate IDs were read before the transaction so User and CenterUser locks come first.
        $this->membershipLocks->lockTeacherRows($center, $candidateTeacherIds);

        $targetAssignments = TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->orderBy('teacher_user_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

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

        $this->membershipLocks->assertActiveTeachers($center, $allTargetTeacherIds);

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

        $competingAssignments = TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', '!=', $cohort->id)
            ->whereIn('teacher_user_id', $allTargetTeacherIds)
            ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->orderBy('cohort_id')
            ->orderBy('teacher_user_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $otherCohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->whereIn('id', $competingAssignments->pluck('cohort_id')->unique()->values())
            ->whereNotIn('status', [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED])
            ->orderBy('id')
            ->get(['id', 'center_id', 'name', 'status', 'starts_at', 'ends_at']);

        if ($otherCohorts->isEmpty()) {
            return;
        }

        $otherCohortIds = $otherCohorts->pluck('id')->all();
        $otherAssignmentsByCohort = TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->whereIn('cohort_id', $otherCohortIds)
            ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->orderBy('cohort_id')
            ->orderBy('teacher_user_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->load('teacher:id,name')
            ->groupBy('cohort_id');

        foreach ($otherCohorts as $otherCohort) {
            $otherCohortAssignments = $otherAssignmentsByCohort->get($otherCohort->id, collect());
            if ($otherCohortAssignments->isEmpty()) {
                continue;
            }

            $versionEntries = $this->publishedVersionIntervals($center, $otherCohort);
            foreach ($versionEntries as $entry) {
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

                    if ($otherSlotTeachers === []) {
                        continue;
                    }

                    foreach ($slots as $slot) {
                        $slotTeachers = $targetSlotTeachers[(int) $slot->id] ?? [];
                        if ($slotTeachers === []) {
                            continue;
                        }

                        $sharedTeacherIds = array_intersect(array_keys($slotTeachers), array_keys($otherSlotTeachers));
                        foreach ($sharedTeacherIds as $teacherId) {
                            $matchingOverlaps = $this->findIntersectingIntervals(
                                $slotTeachers[$teacherId],
                                $otherSlotTeachers[$teacherId]
                            );

                            foreach ($matchingOverlaps as $matchingOverlap) {
                                if ($this->recurringOccurrencesOverlapInUtc(
                                    $slot,
                                    $timezone,
                                    $otherSlot,
                                    $otherTimezone,
                                    $matchingOverlap['from'],
                                    $matchingOverlap['until']
                                )) {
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
    }

    /**
     * Resolve effective [from, until) UTC intervals per teacher for a single recurring slot.
     * Schedule-level overrides replace the inherited Cohort-level team ONLY during intervals
     * where at least one eligible schedule override is effective; outside override coverage,
     * the Cohort-level teacher team is inherited.
     *
     * @param  Collection<int, TeachingAssignment>  $assignments
     * @param  array{from: ?Carbon, until: ?Carbon}  $versionInterval
     * @return array<int, array<int, array{from: ?Carbon, until: ?Carbon}>>
     */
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
        $effectiveFrom = $assignment->getRawOriginal('effective_from');
        $effectiveUntil = $assignment->getRawOriginal('effective_until');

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

    private function resolveValidatedTimezone(Center $center, CohortScheduleVersion $version): string
    {
        $timezone = $version->timezone_snapshot ?: $center->timezone;
        if (! is_string($timezone) || trim($timezone) === '') {
            throw ValidationException::withMessages([
                'timezone' => ['Center timezone is required to publish a schedule version.'],
            ]);
        }

        $timezone = trim($timezone);
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw ValidationException::withMessages([
                'timezone' => ["Invalid IANA timezone '{$timezone}'."],
            ]);
        }

        return $timezone;
    }
}
