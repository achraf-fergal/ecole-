<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\StudentProfile;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class LearningAccessService
{
    /**
     * Determine whether the user can preview unpublished content.
     *
     * Platform admins have global access.
     * Center admins are restricted to their active center membership.
     */
    public function isAdministrativeViewer(
        User $user,
        Center $center
    ): bool {
        if (! $user->isActive() || ! $center->isActive()) {
            return false;
        }

        if ($user->isPlatformAdmin()) {
            return true;
        }

        return $user->hasRoleInCenter(
            $center,
            'center_admin'
        );
    }

    public function isCenterOperationalAdmin(User $user, Center $center): bool
    {
        return $user->isActive()
            && $center->isActive()
            && $user->hasRoleInCenter($center, 'center_admin');
    }

    /**
     * Resolve an active student profile for a center.
     */
    public function findActiveStudentProfile(
        User $user,
        Center $center
    ): ?StudentProfile {
        if (! $user->isActive() || ! $center->isActive()) {
            return null;
        }

        $hasActiveStudentMembership = $user->centerMemberships()
            ->where('center_id', $center->id)
            ->where('status', 'active')
            ->whereHas('roles', static function (Builder $query): void {
                $query->where('key', 'student');
            })
            ->exists();

        if (! $hasActiveStudentMembership) {
            return null;
        }

        return StudentProfile::query()
            ->where('center_id', $center->id)
            ->where('user_id', $user->id)
            ->where('status', StudentProfile::STATUS_ACTIVE)
            ->first();
    }

    /**
     * Determine whether a user may access a course.
     *
     * Administrators can preview every course status.
     * Students require a published course and active enrollment.
     */
    public function canAccessCourse(
        User $user,
        Course $course,
        Center $center
    ): bool {
        if (
            ! $user->isActive()
            || ! $center->isActive()
            || (int) $course->center_id !== (int) $center->id
        ) {
            return false;
        }

        if ($this->isAdministrativeViewer($user, $center)) {
            return true;
        }

        if (! $course->isPublished()) {
            return false;
        }

        if ($this->canTeachCourse($user, $course, $center)) {
            return false;
        }

        $studentProfile = $this->findActiveStudentProfile(
            $user,
            $center
        );

        if (! $studentProfile) {
            return false;
        }

        return Enrollment::query()
            ->forCenter($center->id)
            ->forStudentProfile($studentProfile->id)
            ->forCourseAccess($course, $center->id)
            ->activeAt()
            ->exists();
    }

    /** Determine whether a teacher is assigned to this published course. */
    public function canTeachCourse(User $user, Course $course, Center $center): bool
    {
        if (
            ! $user->isActive()
            || ! $center->isActive()
            || ! $course->isPublished()
            || (int) $course->center_id !== (int) $center->id
            || ! $user->hasRoleInCenter($center, 'teacher')
        ) {
            return false;
        }

        $centerDate = $this->centerDate($center);

        return TeachingAssignment::query()
            ->forCenter($center->id)
            ->forTeacher($user->id)
            ->where('course_id', $course->id)
            ->effectiveOn($centerDate)
            ->where(function (Builder $query): void {
                $query->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
                    ->orWhere(function (Builder $cohortScope): void {
                        $cohortScope->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                            ->whereHas('cohort', function (Builder $cohorts): void {
                                $cohorts->whereIn('status', [
                                    Cohort::STATUS_OPEN,
                                    Cohort::STATUS_IN_PROGRESS,
                                    Cohort::STATUS_COMPLETED,
                                ]);
                            });
                    });
            })
            ->exists();
    }

    public function canViewCourseContent(User $user, Course $course, Center $center): bool
    {
        return $this->canAccessCourse($user, $course, $center);
    }

    public function canAccessCohort(User $user, Cohort $cohort, Center $center): bool
    {
        if (
            ! $user->isActive()
            || ! $center->isActive()
            || (int) $cohort->center_id !== (int) $center->id
        ) {
            return false;
        }

        if ($this->isAdministrativeViewer($user, $center)) {
            return true;
        }

        if (! $user->hasRoleInCenter($center, 'teacher')) {
            return false;
        }

        $centerDate = $this->centerDate($center);

        return TeachingAssignment::query()
            ->forCenter($center->id)
            ->forTeacher($user->id)
            ->where('course_id', $cohort->course_id)
            ->effectiveOn($centerDate)
            ->where(function (Builder $query) use ($cohort): void {
                $query->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
                    ->orWhere(function (Builder $cohortScope) use ($cohort): void {
                        $cohortScope->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                            ->where('cohort_id', $cohort->id)
                            ->whereHas('cohort', function (Builder $cohorts): void {
                                $cohorts->whereIn('status', [
                                    Cohort::STATUS_OPEN,
                                    Cohort::STATUS_IN_PROGRESS,
                                    Cohort::STATUS_COMPLETED,
                                ]);
                            });
                    });
            })
            ->exists();
    }

    public function canManageCohortLearning(User $user, Cohort $cohort, Center $center): bool
    {
        if (
            ! $user->isActive()
            || ! $center->isActive()
            || (int) $cohort->center_id !== (int) $center->id
        ) {
            return false;
        }

        if ($this->isCenterOperationalAdmin($user, $center)) {
            return true;
        }

        if (! $user->hasRoleInCenter($center, 'teacher')) {
            return false;
        }

        $centerDate = $this->centerDate($center);

        return TeachingAssignment::query()
            ->forCenter($center->id)
            ->forTeacher($user->id)
            ->where('course_id', $cohort->course_id)
            ->effectiveOn($centerDate)
            ->where(function (Builder $query) use ($cohort): void {
                $query->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
                    ->orWhere(function (Builder $cohortScope) use ($cohort): void {
                        $cohortScope->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                            ->where('cohort_id', $cohort->id)
                            ->whereIn('role', [
                                TeachingAssignment::ROLE_LEAD,
                                TeachingAssignment::ROLE_CO_TEACHER,
                            ])
                            ->whereHas('cohort', function (Builder $cohorts): void {
                                $cohorts->whereIn('status', [
                                    Cohort::STATUS_OPEN,
                                    Cohort::STATUS_IN_PROGRESS,
                                ]);
                            });
                    });
            })
            ->exists();
    }

    public function canViewSchedule(User $user, Cohort $cohort, Center $center): bool
    {
        if ($this->canAccessCohort($user, $cohort, $center)) {
            return true;
        }

        $studentProfile = $this->findActiveStudentProfile($user, $center);
        if (! $studentProfile) {
            return false;
        }

        return Enrollment::query()
            ->forCenter($center->id)
            ->forStudentProfile($studentProfile->id)
            ->where('cohort_id', $cohort->id)
            ->activeAt()
            ->exists();
    }

    public function canManageCourseSettings(User $user, Course $course, Center $center): bool
    {
        if ((int) $course->center_id !== (int) $center->id) {
            return false;
        }

        return $this->isCenterOperationalAdmin($user, $center);
    }

    public function canManageFinalExam(User $user, Course $course, Center $center): bool
    {
        if (
            ! $user->isActive()
            || ! $center->isActive()
            || (int) $course->center_id !== (int) $center->id
        ) {
            return false;
        }

        if ($this->isCenterOperationalAdmin($user, $center)) {
            return true;
        }

        if (! $user->hasRoleInCenter($center, 'teacher')) {
            return false;
        }

        $centerDate = $this->centerDate($center);

        return TeachingAssignment::query()
            ->forCenter($center->id)
            ->forTeacher($user->id)
            ->where('course_id', $course->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
            ->effectiveOn($centerDate)
            ->exists();
    }

    public function canManageCertificateSettings(User $user, Course $course, Center $center): bool
    {
        if ((int) $course->center_id !== (int) $center->id) {
            return false;
        }

        return $this->isCenterOperationalAdmin($user, $center);
    }

    public function canManageModuleAssessments(User $user, Course $course, Center $center): bool
    {
        if (
            ! $user->isActive()
            || ! $center->isActive()
            || (int) $course->center_id !== (int) $center->id
        ) {
            return false;
        }

        if ($this->isCenterOperationalAdmin($user, $center)) {
            return true;
        }

        if (! $user->hasRoleInCenter($center, 'teacher')) {
            return false;
        }

        $centerDate = $this->centerDate($center);

        return TeachingAssignment::query()
            ->forCenter($center->id)
            ->forTeacher($user->id)
            ->where('course_id', $course->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
            ->effectiveOn($centerDate)
            ->exists();
    }

    /**
     * Determine whether a user may access a lesson.
     *
     * Administrators can preview unpublished lessons and modules,
     * provided that they belong to the requested course and center.
     */
    public function canAccessLesson(
        User $user,
        Lesson $lesson,
        Course $course,
        Center $center
    ): bool {
        if (
            ! $user->isActive()
            || ! $center->isActive()
            || (int) $course->center_id !== (int) $center->id
            || (int) $lesson->center_id !== (int) $center->id
        ) {
            return false;
        }

        $moduleQuery = $lesson->courseModule()
            ->where('center_id', $center->id)
            ->where('course_id', $course->id);

        // Administrators can inspect draft and archived course content.
        if ($this->isAdministrativeViewer($user, $center)) {
            return $moduleQuery->exists();
        }

        // Students can only access published learning content.
        if (! $lesson->isPublished()) {
            return false;
        }

        if (! $this->canAccessCourse($user, $course, $center)) {
            return false;
        }

        return $moduleQuery
            ->published()
            ->exists();
    }

    private function centerDate(Center $center): string
    {
        return now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
    }
}
