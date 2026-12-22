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
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeachingAssignmentService
{
    public function __construct(
        private TeacherMembershipLockService $membershipLocks,
        private TeacherScheduleConflictService $teacherScheduleConflicts,
    ) {}

    /**
     * Assign a teacher at the course scope (course_instructor).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function assignCourseTeacher(
        Center $center,
        Course $course,
        User $teacher,
        User $actor,
        array $attributes = [],
    ): TeachingAssignment {
        return $this->createAssignment(
            center: $center,
            course: $course,
            cohort: null,
            teacher: $teacher,
            actor: $actor,
            scope: TeachingAssignment::SCOPE_COURSE,
            role: TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
            attributes: $attributes,
        );
    }

    /**
     * Assign a teacher at the cohort scope (lead, co_teacher, or assistant).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function assignCohortTeacher(
        Center $center,
        Cohort $cohort,
        User $teacher,
        User $actor,
        string $role = TeachingAssignment::ROLE_LEAD,
        array $attributes = [],
    ): TeachingAssignment {
        $course = Course::query()
            ->forCenter($center->id)
            ->whereKey($cohort->course_id)
            ->firstOrFail();

        return $this->createAssignment(
            center: $center,
            course: $course,
            cohort: $cohort,
            teacher: $teacher,
            actor: $actor,
            scope: TeachingAssignment::SCOPE_COHORT,
            role: $role,
            attributes: $attributes,
        );
    }

    /**
     * Assign a teacher at the schedule-slot scope within a mutable Draft schedule version.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function assignScheduleTeacher(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $version,
        CohortSchedule $slot,
        User $teacher,
        User $actor,
        string $role = TeachingAssignment::ROLE_LEAD,
        array $attributes = [],
    ): TeachingAssignment {
        $course = Course::query()
            ->forCenter($center->id)
            ->whereKey($cohort->course_id)
            ->firstOrFail();

        return $this->createAssignment(
            center: $center,
            course: $course,
            cohort: $cohort,
            teacher: $teacher,
            actor: $actor,
            scope: TeachingAssignment::SCOPE_SCHEDULE,
            role: $role,
            attributes: array_merge($attributes, [
                'schedule_version' => $version,
                'cohort_schedule' => $slot,
            ]),
        );
    }

    /**
     * Create a course- or cohort-scoped teaching assignment atomically with row-level locks.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createAssignment(
        Center $center,
        Course $course,
        ?Cohort $cohort,
        User $teacher,
        User $actor,
        string $scope,
        string $role,
        array $attributes = [],
    ): TeachingAssignment {
        if (! in_array($scope, [TeachingAssignment::SCOPE_COURSE, TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE], true)) {
            throw ValidationException::withMessages([
                'assignment_scope' => ['Invalid assignment scope.'],
            ]);
        }

        if ($scope === TeachingAssignment::SCOPE_COURSE && $role !== TeachingAssignment::ROLE_COURSE_INSTRUCTOR) {
            throw ValidationException::withMessages([
                'role' => ['Course-scoped assignments must use the course_instructor role.'],
            ]);
        }

        if (
            in_array($scope, [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE], true)
            && ! in_array($role, [
                TeachingAssignment::ROLE_LEAD,
                TeachingAssignment::ROLE_CO_TEACHER,
                TeachingAssignment::ROLE_ASSISTANT,
            ], true)
        ) {
            throw ValidationException::withMessages([
                'role' => ['Cohort- and schedule-scoped assignments must use lead, co_teacher, or assistant.'],
            ]);
        }

        if ((int) $course->center_id !== (int) $center->id) {
            throw ValidationException::withMessages([
                'course_id' => ['Selected course does not belong to this center.'],
            ]);
        }

        if ($scope === TeachingAssignment::SCOPE_COURSE && $cohort !== null) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Course-scoped assignments cannot specify a cohort.'],
            ]);
        }

        if (in_array($scope, [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE], true)) {
            if (! $cohort || (int) $cohort->center_id !== (int) $center->id || (int) $cohort->course_id !== (int) $course->id) {
                throw ValidationException::withMessages([
                    'cohort_id' => ['Selected class group does not belong to this course and center.'],
                ]);
            }

            if (in_array($cohort->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'cohort_id' => ['A teacher cannot be assigned to a completed or cancelled group.'],
                ]);
            }
        }

        $scheduleParam = $attributes['cohort_schedule'] ?? null;
        $scheduleId = $scheduleParam instanceof CohortSchedule
            ? (int) $scheduleParam->id
            : (isset($attributes['cohort_schedule_id']) ? (int) $attributes['cohort_schedule_id'] : null);
        $versionParam = $attributes['schedule_version'] ?? null;
        $expectedVersionId = $versionParam instanceof CohortScheduleVersion
            ? (int) $versionParam->id
            : (isset($attributes['schedule_version_id']) ? (int) $attributes['schedule_version_id'] : null);
        $expectedLockVersion = isset($attributes['lock_version']) && is_numeric($attributes['lock_version'])
            ? (int) $attributes['lock_version']
            : null;
        if (
            $scope === TeachingAssignment::SCOPE_SCHEDULE
            && $expectedLockVersion === null
        ) {
            throw ValidationException::withMessages([
                'lock_version' => [
                    'lock_version is required for schedule assignment mutations.',
                ],
            ]);
        }
        if ($scope === TeachingAssignment::SCOPE_SCHEDULE && ($scheduleId === null || $scheduleId < 1)) {
            throw ValidationException::withMessages([
                'cohort_schedule_id' => ['A valid cohort_schedule_id is required for schedule-scoped assignments.'],
            ]);
        }

        $today = now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
        [$effectiveFrom, $effectiveUntil] = $this->normalizeDateBoundaries(
            $attributes['effective_from'] ?? $today,
            $attributes['effective_until'] ?? null,
        );

        $notes = isset($attributes['notes']) ? trim((string) $attributes['notes']) : null;
        $notes = $notes === '' ? null : $notes;

        $targetStatus = ($effectiveFrom !== null && $effectiveFrom > $today)
            ? TeachingAssignment::STATUS_SCHEDULED
            : TeachingAssignment::STATUS_ACTIVE;

        return DB::transaction(function () use (
            $center,
            $course,
            $cohort,
            $teacher,
            $actor,
            $scope,
            $role,
            $effectiveFrom,
            $effectiveUntil,
            $notes,
            $targetStatus,
            $scheduleId,
            $expectedVersionId,
            $expectedLockVersion,
        ): TeachingAssignment {
            // Lock course (and cohort when present) in consistent order to serialize concurrent writes.
            Course::query()->forCenter($center->id)->whereKey($course->id)->lockForUpdate()->firstOrFail();

            if ($cohort !== null) {
                Cohort::query()->forCenter($center->id)->whereKey($cohort->id)->lockForUpdate()->firstOrFail();
            }

            /** @var ?CohortSchedule $lockedSchedule */
            $lockedSchedule = null;
            /** @var ?CohortScheduleVersion $lockedVersion */
            $lockedVersion = null;

            if ($scope === TeachingAssignment::SCOPE_SCHEDULE && $cohort !== null && $scheduleId !== null) {
                $lockedSchedule = CohortSchedule::query()
                    ->where('center_id', $center->id)
                    ->where('cohort_id', $cohort->id)
                    ->whereKey($scheduleId)
                    ->lockForUpdate()
                    ->first();

                if ($lockedSchedule === null || ($expectedVersionId !== null && (int) $lockedSchedule->schedule_version_id !== $expectedVersionId)) {
                    throw ValidationException::withMessages([
                        'cohort_schedule_id' => ['Selected schedule slot does not belong to this center, cohort, and schedule version.'],
                    ]);
                }

                $lockedVersion = CohortScheduleVersion::query()
                    ->where('center_id', $center->id)
                    ->where('cohort_id', $cohort->id)
                    ->whereKey($lockedSchedule->schedule_version_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedVersion->status !== CohortScheduleVersion::STATUS_DRAFT) {
                    throw new ScheduleVersionConflictException(
                        'invalid_lifecycle_state',
                        'Schedule-level assignments can only be created on a draft schedule version.',
                        409
                    );
                }

                if ($expectedLockVersion !== null && (int) $lockedVersion->lock_version !== $expectedLockVersion) {
                    throw new ScheduleVersionConflictException(
                        'stale_version',
                        'The draft schedule version has been modified by another request.',
                        409,
                        ['current_lock_version' => (int) $lockedVersion->lock_version]
                    );
                }
            }

            if ($cohort !== null) {
                $targetAssignmentCandidates = TeachingAssignment::query()
                    ->forCenter($center->id)
                    ->where('cohort_id', $cohort->id)
                    ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
                    ->whereIn('status', [TeachingAssignment::STATUS_SCHEDULED, TeachingAssignment::STATUS_ACTIVE])
                    ->get();

                $candidateTeacherIds = $targetAssignmentCandidates
                    ->pluck('teacher_user_id')
                    ->map(static fn ($teacherId): int => (int) $teacherId)
                    ->push((int) $teacher->id)
                    ->unique()
                    ->values()
                    ->all();

                $this->membershipLocks->assertActiveTeachers($center, $candidateTeacherIds);
                $lockedAssignments = $this->teacherScheduleConflicts
                    ->lockAssignmentsForTeacherIds($center, $candidateTeacherIds);

                $scopeAssignments = $lockedAssignments
                    ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->course_id === (int) $course->id)
                    ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->cohort_id === (int) $cohort->id)
                    ->values();
            } else {
                $this->membershipLocks->assertActiveTeachers($center, [(int) $teacher->id]);
                $lockedAssignments = collect();
                $scopeAssignments = TeachingAssignment::query()
                    ->forCenter($center->id)
                    ->where('course_id', $course->id)
                    ->whereNull('cohort_id')
                    ->whereIn('status', [TeachingAssignment::STATUS_SCHEDULED, TeachingAssignment::STATUS_ACTIVE])
                    ->orderBy('teacher_user_id')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            // Idempotent match for repeated identical assignment requests.
            $existingSame = $scopeAssignments->first(function (TeachingAssignment $row) use (
                $teacher,
                $scope,
                $role,
                $effectiveFrom,
                $effectiveUntil,
                $lockedSchedule,
            ): bool {
                $sameSchedule = $scope !== TeachingAssignment::SCOPE_SCHEDULE
                    || (int) $row->cohort_schedule_id === (int) $lockedSchedule?->id;

                return (int) $row->teacher_user_id === (int) $teacher->id
                    && $row->assignment_scope === $scope
                    && $sameSchedule
                    && $row->role === $role
                    && ($row->effective_from?->toDateString() ?? null) === $effectiveFrom
                    && ($row->effective_until?->toDateString() ?? null) === $effectiveUntil;
            });

            if ($existingSame instanceof TeachingAssignment) {
                $this->syncLegacyCompatibility($center, $course, $cohort);

                return $existingSame;
            }

            // Prevent overlapping duplicate active/scheduled assignment for the same teacher, scope, and role.
            $overlappingSameRole = $scopeAssignments->first(function (TeachingAssignment $row) use (
                $teacher,
                $scope,
                $role,
                $effectiveFrom,
                $effectiveUntil,
                $lockedSchedule,
            ): bool {
                $sameSchedule = $scope !== TeachingAssignment::SCOPE_SCHEDULE
                    || (int) $row->cohort_schedule_id === (int) $lockedSchedule?->id;

                return (int) $row->teacher_user_id === (int) $teacher->id
                    && $row->assignment_scope === $scope
                    && $sameSchedule
                    && $row->role === $role
                    && $this->datesOverlap(
                        $effectiveFrom,
                        $effectiveUntil,
                        $row->effective_from?->toDateString(),
                        $row->effective_until?->toDateString(),
                    );
            });

            if ($overlappingSameRole instanceof TeachingAssignment) {
                throw ValidationException::withMessages([
                    'teacher_user_id' => ['This teacher already has an overlapping assignment with the same role.'],
                ]);
            }

            // Enforce at most one Lead per cohort (or per slot) for any overlapping effective period.
            if ($scope === TeachingAssignment::SCOPE_COHORT && $role === TeachingAssignment::ROLE_LEAD) {
                $conflictingLead = $scopeAssignments->first(function (TeachingAssignment $row) use (
                    $effectiveFrom,
                    $effectiveUntil,
                ): bool {
                    return $row->assignment_scope === TeachingAssignment::SCOPE_COHORT
                        && $row->role === TeachingAssignment::ROLE_LEAD
                        && $this->datesOverlap(
                            $effectiveFrom,
                            $effectiveUntil,
                            $row->effective_from?->toDateString(),
                            $row->effective_until?->toDateString(),
                        );
                });

                if ($conflictingLead instanceof TeachingAssignment) {
                    throw ValidationException::withMessages([
                        'teacher_user_id' => ['This class group already has a lead teacher for the selected period.'],
                    ]);
                }
            }

            if ($scope === TeachingAssignment::SCOPE_SCHEDULE && $role === TeachingAssignment::ROLE_LEAD && $lockedSchedule !== null) {
                $conflictingSlotLead = $scopeAssignments->first(function (TeachingAssignment $row) use (
                    $effectiveFrom,
                    $effectiveUntil,
                    $lockedSchedule,
                ): bool {
                    return $row->assignment_scope === TeachingAssignment::SCOPE_SCHEDULE
                        && (int) $row->cohort_schedule_id === (int) $lockedSchedule->id
                        && $row->role === TeachingAssignment::ROLE_LEAD
                        && $this->datesOverlap(
                            $effectiveFrom,
                            $effectiveUntil,
                            $row->effective_from?->toDateString(),
                            $row->effective_until?->toDateString(),
                        );
                });

                if ($conflictingSlotLead instanceof TeachingAssignment) {
                    throw ValidationException::withMessages([
                        'teacher_user_id' => ['This schedule slot already has a lead teacher for the selected period.'],
                    ]);
                }
            }

            $assignmentAttributes = [
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort?->id,
                'cohort_schedule_id' => $lockedSchedule?->id,
                'assignment_scope' => $scope,
                'role' => $role,
                'status' => $targetStatus,
                'effective_from' => $effectiveFrom,
                'effective_until' => $effectiveUntil,
                'assigned_by_user_id' => $actor->id,
                'notes' => $notes,
            ];

            if ($scope === TeachingAssignment::SCOPE_SCHEDULE && $cohort !== null && $lockedVersion !== null && $lockedSchedule !== null) {
                $this->teacherScheduleConflicts->assertScheduleAssignmentWithinVersionBounds(
                    $center,
                    $cohort,
                    $lockedVersion,
                    $effectiveFrom,
                    $effectiveUntil,
                );
                $this->teacherScheduleConflicts->assertScheduleAssignmentHasNoConflicts(
                    $center,
                    $cohort,
                    $lockedVersion,
                    $lockedSchedule,
                    new TeachingAssignment($assignmentAttributes),
                    $lockedAssignments,
                );
            } elseif ($cohort !== null) {
                $this->teacherScheduleConflicts->assertCohortAssignmentHasNoConflicts(
                    $center,
                    $cohort,
                    new TeachingAssignment($assignmentAttributes),
                    $lockedAssignments,
                );
            }

            $assignment = TeachingAssignment::create($assignmentAttributes);

            if ($lockedVersion !== null) {
                $lockedVersion->update([
                    'lock_version' => ((int) $lockedVersion->lock_version) + 1,
                ]);
            }

            $this->syncLegacyCompatibility($center, $course, $cohort);

            return $assignment->fresh(['teacher:id,name,email', 'course:id,title,slug', 'cohort:id,name,status']);
        }, 3);
    }

    /**
     * Replace (or clear) a cohort's active lead teacher while preserving historical records.
     */
    public function replaceCohortLead(
        Center $center,
        Cohort $cohort,
        ?User $teacher,
        User $actor,
        ?string $reason = null,
    ): ?TeachingAssignment {
        if ((int) $cohort->center_id !== (int) $center->id) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Selected class group does not belong to this center.'],
            ]);
        }

        if (in_array($cohort->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages([
                'cohort_id' => ['A teacher cannot be assigned to a completed or cancelled group.'],
            ]);
        }

        $course = Course::query()
            ->forCenter($center->id)
            ->whereKey($cohort->course_id)
            ->firstOrFail();

        $centerDate = now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();

        return DB::transaction(function () use ($center, $course, $cohort, $teacher, $actor, $reason, $centerDate): ?TeachingAssignment {
            Course::query()->forCenter($center->id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            Cohort::query()->forCenter($center->id)->whereKey($cohort->id)->lockForUpdate()->firstOrFail();

            $assignmentCandidates = TeachingAssignment::query()
                ->forCenter($center->id)
                ->where('course_id', $course->id)
                ->where('cohort_id', $cohort->id)
                ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
                ->whereIn('status', [TeachingAssignment::STATUS_SCHEDULED, TeachingAssignment::STATUS_ACTIVE])
                ->get();

            $affectedTeacherIds = $assignmentCandidates
                ->pluck('teacher_user_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            if ($teacher !== null) {
                $affectedTeacherIds[] = (int) $teacher->id;
            }
            $this->membershipLocks->assertActiveTeachers($center, $affectedTeacherIds);
            $lockedAssignments = $this->teacherScheduleConflicts
                ->lockAssignmentsForTeacherIds($center, $affectedTeacherIds);

            $leadAssignments = $lockedAssignments
                ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->course_id === (int) $course->id)
                ->filter(fn (TeachingAssignment $assignment): bool => (int) $assignment->cohort_id === (int) $cohort->id)
                ->filter(fn (TeachingAssignment $assignment): bool => $assignment->assignment_scope === TeachingAssignment::SCOPE_COHORT)
                ->filter(fn (TeachingAssignment $assignment): bool => $assignment->role === TeachingAssignment::ROLE_LEAD)
                ->values();

            $hasFutureLead = $leadAssignments->contains(
                fn (TeachingAssignment $assignment): bool => $assignment->effective_from?->toDateString() > $centerDate
            );
            if ($teacher !== null && $hasFutureLead) {
                throw ValidationException::withMessages([
                    'teacher_user_id' => ['A future lead assignment already exists for this group. Cancel it explicitly before replacing the current lead.'],
                ]);
            }

            $activeLeads = $leadAssignments->filter(function (TeachingAssignment $assignment) use ($centerDate): bool {
                $startsOnOrBeforeToday = $assignment->effective_from === null
                    || $assignment->effective_from->toDateString() <= $centerDate;
                $endsAfterToday = $assignment->effective_until === null
                    || $assignment->effective_until->toDateString() > $centerDate;

                return $startsOnOrBeforeToday && $endsAfterToday;
            });

            if ($teacher !== null) {
                $alreadyLead = $activeLeads->first(
                    fn (TeachingAssignment $row): bool => (int) $row->teacher_user_id === (int) $teacher->id
                        && $row->effective_from?->toDateString() === $centerDate
                        && $row->effective_until === null
                );

                if ($alreadyLead instanceof TeachingAssignment && $activeLeads->count() === 1) {
                    $this->syncLegacyCompatibility($center, $course, $cohort);

                    return $alreadyLead;
                }

                $this->teacherScheduleConflicts->assertCohortAssignmentHasNoConflicts(
                    $center,
                    $cohort,
                    new TeachingAssignment([
                        'center_id' => $center->id,
                        'teacher_user_id' => $teacher->id,
                        'course_id' => $course->id,
                        'cohort_id' => $cohort->id,
                        'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                        'role' => TeachingAssignment::ROLE_LEAD,
                        'status' => TeachingAssignment::STATUS_ACTIVE,
                        'effective_from' => $centerDate,
                        'assigned_by_user_id' => $actor->id,
                    ]),
                    $lockedAssignments,
                    $activeLeads->modelKeys(),
                );
            }

            foreach ($activeLeads as $lead) {
                $lead->update([
                    'status' => TeachingAssignment::STATUS_ENDED,
                    'ended_at' => now(),
                    'ended_by_user_id' => $actor->id,
                    'end_reason' => $reason ?: 'Replaced cohort lead teacher',
                ]);
            }

            $created = null;
            if ($teacher !== null) {
                $created = TeachingAssignment::create([
                    'center_id' => $center->id,
                    'teacher_user_id' => $teacher->id,
                    'course_id' => $course->id,
                    'cohort_id' => $cohort->id,
                    'cohort_schedule_id' => null,
                    'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'status' => TeachingAssignment::STATUS_ACTIVE,
                    'effective_from' => $centerDate,
                    'assigned_by_user_id' => $actor->id,
                ]);
            }

            $this->syncLegacyCompatibility($center, $course, $cohort);

            return $created?->fresh(['teacher:id,name,email', 'course:id,title,slug', 'cohort:id,name,status']);
        }, 3);
    }

    /**
     * End an assignment without deleting its historical record.
     */
    public function endAssignment(
        Center $center,
        TeachingAssignment $assignment,
        User $actor,
        ?string $endReason = null,
        ?int $expectedLockVersion = null,
    ): TeachingAssignment {
        return $this->closeAssignment(
            center: $center,
            assignment: $assignment,
            actor: $actor,
            targetStatus: TeachingAssignment::STATUS_ENDED,
            endReason: $endReason,
            expectedLockVersion: $expectedLockVersion,
        );
    }

    /**
     * Cancel an assignment without deleting its historical record.
     */
    public function cancelAssignment(
        Center $center,
        TeachingAssignment $assignment,
        User $actor,
        ?string $endReason = null,
        ?int $expectedLockVersion = null,
    ): TeachingAssignment {
        return $this->closeAssignment(
            center: $center,
            assignment: $assignment,
            actor: $actor,
            targetStatus: TeachingAssignment::STATUS_CANCELLED,
            endReason: $endReason,
            expectedLockVersion: $expectedLockVersion,
        );
    }

    private function closeAssignment(
        Center $center,
        TeachingAssignment $assignment,
        User $actor,
        string $targetStatus,
        ?string $endReason = null,
        ?int $expectedLockVersion = null,
    ): TeachingAssignment {
        if ((int) $assignment->center_id !== (int) $center->id) {
            abort(404, 'Teaching assignment not found.');
        }

        return DB::transaction(function () use ($center, $assignment, $actor, $targetStatus, $endReason, $expectedLockVersion): TeachingAssignment {
            Course::query()->forCenter($center->id)->whereKey($assignment->course_id)->lockForUpdate()->firstOrFail();
            if ($assignment->cohort_id !== null) {
                Cohort::query()->forCenter($center->id)->whereKey($assignment->cohort_id)->lockForUpdate()->firstOrFail();
            }

            // First consistent read occurs after Course/Cohort locks, so it sees the latest assignment row.
            $current = TeachingAssignment::query()
                ->forCenter($center->id)
                ->whereKey($assignment->id)
                ->firstOrFail();

            /** @var ?CohortScheduleVersion $lockedVersion */
            $lockedVersion = null;
            if ($current->assignment_scope === TeachingAssignment::SCOPE_SCHEDULE && $current->cohort_schedule_id !== null) {
                $lockedSchedule = CohortSchedule::query()
                    ->where('center_id', $center->id)
                    ->where('cohort_id', $current->cohort_id)
                    ->whereKey($current->cohort_schedule_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedVersion = CohortScheduleVersion::query()
                    ->where('center_id', $center->id)
                    ->where('cohort_id', $current->cohort_id)
                    ->whereKey($lockedSchedule->schedule_version_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedVersion->status !== CohortScheduleVersion::STATUS_DRAFT) {
                    throw new ScheduleVersionConflictException(
                        'invalid_lifecycle_state',
                        'Published or finalized schedule-level assignments are immutable.',
                        409
                    );
                }

                if ($expectedLockVersion === null || $expectedLockVersion < 1) {
                    throw ValidationException::withMessages([
                        'lock_version' => ['A valid lock_version is required to modify a schedule-level assignment.'],
                    ]);
                }

                if ((int) $lockedVersion->lock_version !== $expectedLockVersion) {
                    throw new ScheduleVersionConflictException(
                        'stale_version',
                        'The draft schedule version has been modified by another request.',
                        409,
                        ['current_lock_version' => (int) $lockedVersion->lock_version]
                    );
                }
            }

            $this->membershipLocks->lockTeacherRows($center, [(int) $current->teacher_user_id]);

            $locked = TeachingAssignment::query()
                ->forCenter($center->id)
                ->whereKey($assignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === $targetStatus) {
                return $locked;
            }

            if ($locked->status === TeachingAssignment::STATUS_CANCELLED && $targetStatus === TeachingAssignment::STATUS_ENDED) {
                throw ValidationException::withMessages([
                    'status' => ['A cancelled teaching assignment cannot be ended.'],
                ]);
            }

            if ($locked->status === TeachingAssignment::STATUS_ENDED && $targetStatus === TeachingAssignment::STATUS_CANCELLED) {
                throw ValidationException::withMessages([
                    'status' => ['An ended teaching assignment cannot be cancelled.'],
                ]);
            }

            $locked->update([
                'status' => $targetStatus,
                'ended_at' => now(),
                'ended_by_user_id' => $actor->id,
                'end_reason' => $endReason !== null && trim($endReason) !== '' ? trim($endReason) : null,
            ]);

            if ($lockedVersion !== null) {
                $lockedVersion->update([
                    'lock_version' => ((int) $lockedVersion->lock_version) + 1,
                ]);
            }

            $course = Course::query()->forCenter($center->id)->whereKey($locked->course_id)->first();
            $cohort = $locked->cohort_id !== null
                ? Cohort::query()->forCenter($center->id)->whereKey($locked->cohort_id)->first()
                : null;

            if ($course !== null) {
                $this->syncLegacyCompatibility($center, $course, $cohort);
            }

            return $locked->fresh();
        }, 3);
    }

    /**
     * Reconcile legacy course_teachers and cohorts.teacher_user_id mirrors against
     * effective teaching assignments for the center's current local date.
     *
     * Legacy mirrors are updated inline on assignment writes, and can be reconciled
     * on a schedule or before rollback via `teaching-assignments:reconcile-legacy`.
     */
    public function reconcileLegacyCompatibility(Center $center, ?Course $course = null, ?Cohort $cohort = null): void
    {
        if ($course !== null) {
            $this->syncLegacyCompatibility($center, $course, $cohort);

            return;
        }

        $center->courses()
            ->with('cohorts')
            ->orderBy('id')
            ->chunkById(100, function ($courses) use ($center): void {
                foreach ($courses as $courseItem) {
                    if ($courseItem->cohorts->isEmpty()) {
                        $this->syncLegacyCompatibility($center, $courseItem, null);

                        continue;
                    }

                    foreach ($courseItem->cohorts as $cohortItem) {
                        $this->syncLegacyCompatibility($center, $courseItem, $cohortItem);
                    }
                }
            });
    }

    /**
     * Keep legacy course_teachers and cohorts.teacher_user_id synchronized for rollback compatibility.
     */
    private function syncLegacyCompatibility(Center $center, Course $course, ?Cohort $cohort): void
    {
        $centerDate = $this->centerDate($center);

        $activeCourseTeacherIds = TeachingAssignment::query()
            ->forCenter($center->id)
            ->where('course_id', $course->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
            ->effectiveOn($centerDate)
            ->pluck('teacher_user_id')
            ->unique()
            ->values()
            ->all();

        $existingPivotIds = DB::table('course_teachers')
            ->where('center_id', $center->id)
            ->where('course_id', $course->id)
            ->pluck('teacher_user_id')
            ->all();

        $toDelete = array_diff($existingPivotIds, $activeCourseTeacherIds);
        if ($toDelete !== []) {
            DB::table('course_teachers')
                ->where('center_id', $center->id)
                ->where('course_id', $course->id)
                ->whereIn('teacher_user_id', $toDelete)
                ->delete();
        }

        foreach ($activeCourseTeacherIds as $teacherId) {
            if (! in_array($teacherId, $existingPivotIds, true)) {
                DB::table('course_teachers')->insert([
                    'center_id' => $center->id,
                    'course_id' => $course->id,
                    'teacher_user_id' => $teacherId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if ($cohort !== null) {
            $activeLeadId = TeachingAssignment::query()
                ->forCenter($center->id)
                ->where('course_id', $course->id)
                ->where('cohort_id', $cohort->id)
                ->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                ->where('role', TeachingAssignment::ROLE_LEAD)
                ->effectiveOn($centerDate)
                ->orderByDesc('id')
                ->value('teacher_user_id');

            if ((int) ($cohort->teacher_user_id ?? 0) !== (int) ($activeLeadId ?? 0)) {
                DB::table('cohorts')
                    ->where('id', $cohort->id)
                    ->where('center_id', $center->id)
                    ->update(['teacher_user_id' => $activeLeadId]);
            }
        }
    }

    private function centerDate(Center $center): string
    {
        return now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function normalizeDateBoundaries(mixed $from, mixed $until): array
    {
        $fromDate = $this->toDateStringOrNull($from);
        $untilDate = $this->toDateStringOrNull($until);

        if ($fromDate !== null && $untilDate !== null && $untilDate <= $fromDate) {
            throw ValidationException::withMessages([
                'effective_until' => ['Effective end date must be strictly after the start date.'],
            ]);
        }

        return [$fromDate, $untilDate];
    }

    private function toDateStringOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        return Carbon::parse((string) $value)->toDateString();
    }

    private function datesOverlap(?string $aFrom, ?string $aUntil, ?string $bFrom, ?string $bUntil): bool
    {
        $leftOk = $aFrom === null || $bUntil === null || $aFrom < $bUntil;
        $rightOk = $bFrom === null || $aUntil === null || $bFrom < $aUntil;

        return $leftOk && $rightOk;
    }
}
