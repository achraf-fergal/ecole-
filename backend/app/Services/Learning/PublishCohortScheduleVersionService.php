<?php

namespace App\Services\Learning;

use App\Exceptions\ScheduleVersionConflictException;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\TeachingAssignment;
use App\Models\User;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PublishCohortScheduleVersionService
{
    public function __construct(
        private CohortScheduleVersionService $versionService,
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

        return DB::transaction(function () use ($center, $cohort, $version, $actor, $payload): CohortScheduleVersion {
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
                ?? $lockedVersion->effective_from_date?->format('Y-m-d')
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
        Carbon $effectiveFromAtUtc,
    ): void {
        if ($slots->isEmpty()) {
            return;
        }

        $targetInterval = $this->computeTargetVersionInterval($center, $cohort, $targetVersion, $effectiveFromAtUtc);
        if ($targetInterval === null) {
            return;
        }

        $targetAssignments = TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->get();

        // Map each target slot_id => [teacher_user_id => list of effective UTC intervals].
        $targetSlotTeachers = [];
        $allTargetTeacherIds = [];

        foreach ($slots as $slot) {
            $resolved = $this->resolveSlotTeacherIntervals($slot, $targetAssignments, $targetInterval, $timezone);
            if ($resolved !== []) {
                $targetSlotTeachers[(int) $slot->id] = $resolved;
                foreach (array_keys($resolved) as $tid) {
                    $allTargetTeacherIds[$tid] = true;
                }
            }
        }

        if ($allTargetTeacherIds === []) {
            return;
        }

        $otherCohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->where('id', '!=', $cohort->id)
            ->whereNotIn('status', [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED])
            ->whereHas('teachingAssignments', function ($query) use ($center, $allTargetTeacherIds): void {
                $query->where('center_id', $center->id)
                    ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
                    ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
                    ->whereIn('teacher_user_id', array_keys($allTargetTeacherIds));
            })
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
            ->with('teacher:id,name')
            ->get()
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

                        if ((int) $slot->day_of_week !== (int) $otherSlot->day_of_week) {
                            continue;
                        }

                        if (! ($slot->start_time < $otherSlot->end_time && $otherSlot->start_time < $slot->end_time)) {
                            continue;
                        }

                        $sharedTeacherIds = array_intersect(array_keys($slotTeachers), array_keys($otherSlotTeachers));
                        foreach ($sharedTeacherIds as $teacherId) {
                            if ($this->intervalsListIntersect($slotTeachers[$teacherId], $otherSlotTeachers[$teacherId])) {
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
     * Resolve effective [from, until) UTC intervals per teacher for a single recurring slot.
     * Schedule-level overrides on the slot replace the entire inherited Cohort-level team.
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
        $slotOverrides = [];
        $cohortInherited = [];

        foreach ($assignments as $assignment) {
            $assignmentInterval = $this->intersectIntervals(
                $versionInterval,
                $this->assignmentUtcInterval($assignment, $timezone)
            );

            if ($assignmentInterval === null) {
                continue;
            }

            if (
                $assignment->assignment_scope === TeachingAssignment::SCOPE_SCHEDULE
                && (int) $assignment->cohort_schedule_id === (int) $slot->id
            ) {
                $slotOverrides[(int) $assignment->teacher_user_id][] = $assignmentInterval;
            } elseif ($assignment->assignment_scope === TeachingAssignment::SCOPE_COHORT) {
                $cohortInherited[(int) $assignment->teacher_user_id][] = $assignmentInterval;
            }
        }

        return $slotOverrides !== [] ? $slotOverrides : $cohortInherited;
    }

    /**
     * @param  array<int, array{from: ?Carbon, until: ?Carbon}>  $listA
     * @param  array<int, array{from: ?Carbon, until: ?Carbon}>  $listB
     */
    private function intervalsListIntersect(array $listA, array $listB): bool
    {
        foreach ($listA as $a) {
            foreach ($listB as $b) {
                if ($this->intersectIntervals($a, $b) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    private function resolveVersionTimezone(CohortScheduleVersion $version, Center $center): string
    {
        $timezone = $version->timezone_snapshot ?: $center->timezone;
        if (! is_string($timezone) || trim($timezone) === '') {
            return 'UTC';
        }

        $timezone = trim($timezone);

        return in_array($timezone, DateTimeZone::listIdentifiers(), true) ? $timezone : 'UTC';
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
            ->value('effective_from_at_utc');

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
            ->with('schedules')
            ->get()
            ->values();

        $results = [];
        $count = $versions->count();

        for ($i = 0; $i < $count; $i++) {
            /** @var CohortScheduleVersion $current */
            $current = $versions[$i];
            $from = $current->effective_from_at_utc->copy()->setTimezone('UTC');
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
        $from = $assignment->effective_from !== null
            ? Carbon::createFromFormat('!Y-m-d', $assignment->effective_from->toDateString(), $timezone)->setTimezone('UTC')
            : null;
        $until = $assignment->effective_until !== null
            ? Carbon::createFromFormat('!Y-m-d', $assignment->effective_until->toDateString(), $timezone)->setTimezone('UTC')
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
