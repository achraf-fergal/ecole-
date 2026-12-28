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
    public function __construct(
        private CohortScheduleVersionService $versionService,
        private TeacherMembershipLockService $membershipLocks,
        private TeacherScheduleConflictService $teacherScheduleConflicts,
        private CenterTimetableAvailabilityService $timetableAvailability,
        private CohortLocationConflictService $locationConflicts,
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

        // Lock order:
        // Center, Course, Cohort, User IDs, CenterUser rows,
        // TeachingAssignment rows, then published Version rows.
        return DB::transaction(function () use ($center, $cohort, $version, $actor, $payload): CohortScheduleVersion {
            $lockedCenter = Center::query()
                ->whereKey($center->id)
                ->lockForUpdate()
                ->firstOrFail();

            Course::query()
                ->forCenter($lockedCenter->id)
                ->whereKey($cohort->course_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Cohort $lockedCohort */
            $lockedCohort = Cohort::query()
                ->forCenter($lockedCenter->id)
                ->whereKey($cohort->id)
                ->lockForUpdate()
                ->firstOrFail();

            $candidateTeacherIds = TeachingAssignment::query()
                ->where('center_id', $lockedCenter->id)
                ->where('cohort_id', $lockedCohort->id)
                ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
                ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
                ->orderBy('teacher_user_id')
                ->pluck('teacher_user_id')
                ->map(static fn ($teacherId): int => (int) $teacherId)
                ->unique()
                ->values()
                ->all();

            $this->membershipLocks->assertActiveTeachers($lockedCenter, $candidateTeacherIds);
            $lockedAssignments = $this->teacherScheduleConflicts
                ->lockAssignmentsForTeacherIds($lockedCenter, $candidateTeacherIds);

            /** @var CohortScheduleVersion $lockedVersion */
            $lockedVersion = CohortScheduleVersion::query()
                ->where('center_id', $lockedCenter->id)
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

            $timezone = $this->resolveValidatedTimezone($lockedCenter, $lockedVersion);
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
                    ->where('center_id', $lockedCenter->id)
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

            $currentBaseAtAnchor = $this->findEffectivePublishedAt($lockedCenter, $lockedCohort, $effectiveFromAtUtc);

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
                ->where('center_id', $lockedCenter->id)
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
            $this->timetableAvailability->assertSlotsFit(
                $lockedCenter,
                $slots
            );
            $this->locationConflicts->assertNoConflicts(
                $lockedCenter,
                $lockedCohort,
                $lockedVersion,
                $slots,
                $effectiveFromAtUtc
            );
            $this->teacherScheduleConflicts->assertPublicationHasNoConflicts(
                $lockedCenter,
                $lockedCohort,
                $lockedVersion,
                $slots,
                $timezone,
                $lockedAssignments,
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
