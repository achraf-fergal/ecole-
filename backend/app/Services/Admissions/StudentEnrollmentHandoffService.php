<?php

namespace App\Services\Admissions;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentEnrollmentHandoffService
{
    /**
     * @return array{enrollment: Enrollment, already_enrolled: bool}
     */
    public function enrollStudent(
        Center $center,
        StudentProfile $studentProfile,
        Course $course,
        User $actor,
        ?int $cohortId = null,
        bool $financialConfirmed = false,
        ?string $financialNote = null,
        ?int $leadId = null,
    ): array {
        if (! $center->isActive()) {
            throw ValidationException::withMessages([
                'center' => ['This learning center is currently inactive and cannot activate enrollments.'],
            ]);
        }

        if ((int) $studentProfile->center_id !== (int) $center->id || (int) $course->center_id !== (int) $center->id) {
            abort(404, 'Student or course not found in this center.');
        }

        if (! $course->isPublished()) {
            throw ValidationException::withMessages([
                'course_id' => ['Course must be published before activating student enrollment.'],
            ]);
        }

        $pricingMode = $course->pricing_mode ?? Course::PRICING_UPON_REQUEST;
        $trimmedNote = $financialNote !== null ? trim($financialNote) : null;
        if ($pricingMode !== Course::PRICING_FREE) {
            if (! $financialConfirmed || $trimmedNote === null || $trimmedNote === '') {
                throw ValidationException::withMessages([
                    'financial_confirmation' => ['Paid and quote-based courses require explicit financial authorization and a confirmation note before activating enrollment.'],
                ]);
            }
        }

        if ($course->enrollment_mode === 'cohort_based' && $cohortId === null) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Select an eligible class group for this cohort-based course.'],
            ]);
        }

        if ($course->enrollment_mode === 'individual' && $cohortId !== null) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Individual courses do not accept a class group.'],
            ]);
        }

        return DB::transaction(function () use (
            $center,
            $studentProfile,
            $course,
            $actor,
            $cohortId,
            $pricingMode,
            $financialConfirmed,
            $trimmedNote,
            $leadId
        ): array {
            $lockedProfile = StudentProfile::query()
                ->forCenter($center->id)
                ->whereKey($studentProfile->id)
                ->with('user')
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedProfile->isActive()) {
                throw ValidationException::withMessages([
                    'student_profile' => ['Student profile must be active to enroll in a course.'],
                ]);
            }

            if (! $lockedProfile->user || ! $lockedProfile->user->isActive()) {
                throw ValidationException::withMessages([
                    'student_profile' => ['The student user account is disabled or suspended.'],
                ]);
            }

            $membership = CenterUser::query()
                ->where('center_id', $center->id)
                ->where('user_id', $lockedProfile->user_id)
                ->lockForUpdate()
                ->first();

            if (! $membership || ! $membership->isActive()) {
                throw ValidationException::withMessages([
                    'membership' => ['Student must have an active membership in this center.'],
                ]);
            }

            $studentRole = Role::query()->where('key', 'student')->firstOrFail();
            $roleNow = now();
            DB::table('center_user_role')->insertOrIgnore([
                'center_user_id' => $membership->id,
                'role_id' => $studentRole->id,
                'created_at' => $roleNow,
                'updated_at' => $roleNow,
            ]);

            $lockedCohort = null;
            if ($cohortId !== null) {
                $lockedCohort = Cohort::query()
                    ->forCenter($center->id)
                    ->where('course_id', $course->id)
                    ->whereKey($cohortId)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedCohort) {
                    throw ValidationException::withMessages([
                        'cohort_id' => ['Selected class group does not belong to this course and center.'],
                    ]);
                }

                if (! in_array($lockedCohort->status, [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS], true)) {
                    throw ValidationException::withMessages([
                        'cohort_id' => ['Selected class group is not open for enrollment.'],
                    ]);
                }
            }

            $existingActive = Enrollment::query()
                ->forCenter($center->id)
                ->where('course_id', $course->id)
                ->forStudentProfile($lockedProfile->id)
                ->activeAt()
                ->lockForUpdate()
                ->get();

            $sameTarget = $existingActive->first(function (Enrollment $item) use ($lockedCohort): bool {
                return $lockedCohort === null
                    ? $item->cohort_id === null
                    : (int) $item->cohort_id === (int) $lockedCohort->id;
            });

            if ($sameTarget instanceof Enrollment) {
                return [
                    'enrollment' => $sameTarget->fresh(['course:id,title,slug,status,pricing_mode,enrollment_mode', 'cohort:id,name,status']),
                    'already_enrolled' => true,
                ];
            }

            if ($existingActive->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'cohort_id' => ['Student already has an active enrollment in another group for this course.'],
                ]);
            }

            if ($lockedCohort !== null) {
                $activeCount = $lockedCohort->enrollments()->activeAt()->lockForUpdate()->count();
                if ($activeCount >= $lockedCohort->capacity) {
                    throw ValidationException::withMessages([
                        'cohort_id' => ['This class group has reached its capacity.'],
                    ]);
                }
            }

            $actorMembershipExists = CenterUser::query()
                ->where('center_id', $center->id)
                ->where('user_id', $actor->id)
                ->where('status', 'active')
                ->exists();
            $grantorId = $actorMembershipExists ? $actor->id : null;

            $enrollment = Enrollment::query()
                ->forCenter($center->id)
                ->where('course_id', $course->id)
                ->forStudentProfile($lockedProfile->id)
                ->when(
                    $lockedCohort === null,
                    fn ($q) => $q->whereNull('cohort_id'),
                    fn ($q) => $q->where('cohort_id', $lockedCohort->id)
                )
                ->lockForUpdate()
                ->first();

            if (! $enrollment) {
                $enrollment = new Enrollment([
                    'center_id' => $center->id,
                    'course_id' => $course->id,
                    'student_profile_id' => $lockedProfile->id,
                    'cohort_id' => $lockedCohort?->id,
                ]);
            }

            $now = now();
            $enrollment->fill([
                'granted_by_user_id' => $grantorId,
                'status' => Enrollment::STATUS_ACTIVE,
                'start_at' => $now,
                'end_at' => null,
                'financial_confirmed_at' => $financialConfirmed ? $now : ($pricingMode === Course::PRICING_FREE ? $now : null),
                'financial_confirmed_by_user_id' => $grantorId,
                'financial_authorization_note' => $trimmedNote ?: ($pricingMode === Course::PRICING_FREE ? 'Free course enrollment' : null),
            ])->save();

            // Audit on matching converted Lead(s) when actor has center membership.
            if ($actorMembershipExists) {
                $matchingLeads = Lead::query()
                    ->forCenter($center->id)
                    ->where('converted_student_profile_id', $lockedProfile->id)
                    ->when(
                        $leadId !== null,
                        fn ($q) => $q->whereKey($leadId),
                        fn ($q) => $q->where('course_id', $course->id)
                    )
                    ->get();

                foreach ($matchingLeads as $lead) {
                    LeadActivity::query()->create([
                        'center_id' => $center->id,
                        'lead_id' => $lead->id,
                        'actor_user_id' => $actor->id,
                        'type' => LeadActivity::TYPE_ENROLLMENT_ACTIVATED,
                        'body' => $lockedCohort
                            ? "Activated enrollment in {$course->title} (group: {$lockedCohort->name})."
                            : "Activated individual enrollment in {$course->title}.",
                        'metadata' => [
                            'enrollment_id' => $enrollment->id,
                            'course_id' => $course->id,
                            'cohort_id' => $lockedCohort?->id,
                            'pricing_mode' => $pricingMode,
                            'financial_authorization_note' => $enrollment->financial_authorization_note,
                        ],
                    ]);
                }
            }

            return [
                'enrollment' => $enrollment->fresh(['course:id,title,slug,status,pricing_mode,enrollment_mode', 'cohort:id,name,status']),
                'already_enrolled' => false,
            ];
        }, 3);
    }
}
