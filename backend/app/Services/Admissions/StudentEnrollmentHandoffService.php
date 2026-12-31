<?php

namespace App\Services\Admissions;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentFinancialAuthorization;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Billing\EnrollmentMonthlyBillingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        if ((int) $studentProfile->center_id !== (int) $center->id || (int) $course->center_id !== (int) $center->id) {
            abort(404, 'Student or course not found in this center.');
        }
        $trimmedNote = $financialNote !== null ? trim($financialNote) : null;

        return DB::transaction(function () use (
            $center,
            $studentProfile,
            $course,
            $actor,
            $cohortId,
            $financialConfirmed,
            $trimmedNote,
            $leadId
        ): array {
            $lockedProfile = StudentProfile::query()
                ->forCenter($center->id)
                ->whereKey($studentProfile->id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedUsers = User::query()->whereIn('id', collect([$lockedProfile->user_id, $actor->id])->unique())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lockedUser = $lockedUsers->get($lockedProfile->user_id);
            $lockedActor = $lockedUsers->get($actor->id);

            if (! $lockedProfile->isActive()) {
                throw ValidationException::withMessages([
                    'student_profile' => ['Student profile must be active to enroll in a course.'],
                ]);
            }

            if (! $lockedUser || ! $lockedUser->isActive()) {
                throw ValidationException::withMessages([
                    'student_profile' => ['The student user account is disabled or suspended.'],
                ]);
            }
            if (! $lockedActor || ! $lockedActor->isActive()) {
                throw ValidationException::withMessages(['actor' => ['An active user account is required to change enrollment.']]);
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

            $actorMembership = CenterUser::query()->where('center_id', $center->id)
                ->where('user_id', $actor->id)->lockForUpdate()->first();
            $lockedCenter = Center::query()->whereKey($center->id)->lockForUpdate()->firstOrFail();
            if (! $lockedCenter->isActive()) {
                throw ValidationException::withMessages(['center' => ['This learning center is currently inactive and cannot activate enrollments.']]);
            }
            $course = Course::query()->forCenter($center->id)->whereKey($course->id)->lockForUpdate()->firstOrFail();
            if (! $course->isPublished()) {
                throw ValidationException::withMessages(['course_id' => ['Course must be published before activating student enrollment.']]);
            }

            $pricingMode = $course->pricing_mode ?? Course::PRICING_UPON_REQUEST;
            if ($pricingMode === Course::PRICING_FREE && ($financialConfirmed || ($trimmedNote !== null && $trimmedNote !== ''))) {
                throw ValidationException::withMessages(['financial_confirmation' => ['Free courses do not need or accept financial authorization.']]);
            }
            if ($pricingMode !== Course::PRICING_FREE) {
                $isCenterAdmin = $actorMembership?->isActive()
                    && $actorMembership->roles()->where('key', 'center_admin')->exists();
                if (! $financialConfirmed || $trimmedNote === null || $trimmedNote === '' || ! $isCenterAdmin) {
                    throw ValidationException::withMessages(['financial_confirmation' => ['Paid and quote-based courses require an active center administrator to provide explicit financial authorization and a confirmation note.']]);
                }
            }
            if ($course->enrollment_mode === 'cohort_based' && $cohortId === null) {
                throw ValidationException::withMessages(['cohort_id' => ['Select an eligible class group for this cohort-based course.']]);
            }
            if ($course->enrollment_mode === 'individual' && $cohortId !== null) {
                throw ValidationException::withMessages(['cohort_id' => ['Individual courses do not accept a class group.']]);
            }

            if ($leadId !== null) {
                $lead = Lead::query()->forCenter($center->id)->whereKey($leadId)->lockForUpdate()->firstOrFail();
                if ($lead->status !== Lead::STATUS_CONVERTED
                    || (int) $lead->converted_student_profile_id !== (int) $lockedProfile->id
                    || (int) $lead->course_id !== (int) $course->id) {
                    throw ValidationException::withMessages(['lead_id' => ['Lead must be converted to this student for the selected course.']]);
                }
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
                    'enrollment' => $sameTarget,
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

            $actorMembershipExists = $actorMembership?->isActive() ?? false;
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
            $isNewEnrollment = ! $enrollment->exists;
            $financialAttributes = $pricingMode === Course::PRICING_FREE
                ? [
                    'financial_confirmed_at' => $enrollment->financial_confirmed_at,
                    'financial_confirmed_by_user_id' => $enrollment->financial_confirmed_by_user_id,
                    'financial_authorization_note' => $enrollment->financial_authorization_note,
                ]
                : [
                    'financial_confirmed_at' => $now,
                    'financial_confirmed_by_user_id' => $actor->id,
                    'financial_authorization_note' => $trimmedNote,
                ];
            $billingSnapshot = app(EnrollmentMonthlyBillingService::class)
                ->newEnrollmentSnapshot($center, $course, $actor, $now, $isNewEnrollment);
            $enrollment->fill([
                'granted_by_user_id' => $grantorId,
                'status' => Enrollment::STATUS_ACTIVE,
                'start_at' => $now,
                'end_at' => null,
            ] + $financialAttributes + $billingSnapshot)->save();

            if ($pricingMode !== Course::PRICING_FREE) {
                EnrollmentFinancialAuthorization::query()->create([
                    'center_id' => $center->id,
                    'enrollment_id' => $enrollment->id,
                    'course_id' => $course->id,
                    'student_profile_id' => $lockedProfile->id,
                    'authorized_by_user_id' => $actor->id,
                    'pricing_mode' => $pricingMode,
                    'authorization_note' => $trimmedNote,
                    'authorized_at' => $now,
                ]);
            }

            // Audit on matching converted Lead(s) when actor has center membership.
            if ($actorMembershipExists) {
                $matchingLeads = Lead::query()
                    ->forCenter($center->id)
                    ->where('converted_student_profile_id', $lockedProfile->id)
                    ->when(
                        $leadId !== null,
                        fn ($q) => $q->whereKey($leadId),
                        fn ($q) => $q->where('course_id', $course->id)
                    )->where('status', Lead::STATUS_CONVERTED)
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
                'enrollment' => $enrollment->fresh([
                    'course:id,title,slug,status,pricing_mode,enrollment_mode,study_format,monthly_billing_enabled,monthly_fee_amount,currency',
                    'cohort:id,name,status',
                ]),
                'already_enrolled' => false,
            ];
        }, 3);
    }

    /** Resolve the legacy member assignment flow and delegate to the common policy. */
    public function enrollMember(
        Center $center,
        Course $course,
        User $student,
        User $actor,
        ?int $cohortId = null,
        bool $financialConfirmed = false,
        ?string $financialNote = null,
    ): array {
        return DB::transaction(function () use ($center, $course, $student, $actor, $cohortId, $financialConfirmed, $financialNote): array {
            $profile = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $student->id)->first();
            if ($profile) {
                return $this->enrollStudent($center, $profile, $course, $actor, $cohortId, $financialConfirmed, $financialNote);
            }

            $membership = CenterUser::query()->where('center_id', $center->id)
                ->where('user_id', $student->id)->lockForUpdate()->first();
            if (! $membership || ! $membership->isActive()) {
                throw ValidationException::withMessages(['user_id' => ['Select an active member of this center.']]);
            }

            $profile = StudentProfile::query()->where('center_id', $center->id)
                ->where('user_id', $student->id)->lockForUpdate()->first();
            if (! $profile) {
                $profile = StudentProfile::query()->create([
                    'center_id' => $center->id,
                    'user_id' => $student->id,
                    'student_code' => 'STU-'.Str::upper((string) Str::ulid()),
                    'status' => StudentProfile::STATUS_ACTIVE,
                ]);
            }

            return $this->enrollStudent($center, $profile, $course, $actor, $cohortId, $financialConfirmed, $financialNote);
        }, 3);
    }

    public function updateEnrollment(Center $center, int $enrollmentId, User $actor, string $status, ?int $targetCohortId = null, bool $cohortWasProvided = false): Enrollment
    {
        $snapshot = Enrollment::query()->forCenter($center->id)->whereKey($enrollmentId)->firstOrFail();

        return DB::transaction(function () use ($center, $enrollmentId, $snapshot, $actor, $status, $targetCohortId, $cohortWasProvided): Enrollment {
            $profile = StudentProfile::query()->forCenter($center->id)->whereKey($snapshot->student_profile_id)->lockForUpdate()->firstOrFail();
            $lockedUsers = User::query()->whereIn('id', collect([$profile->user_id, $actor->id])->unique())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $studentUser = $lockedUsers->get($profile->user_id);
            $lockedActor = $lockedUsers->get($actor->id);
            $studentMembership = CenterUser::query()->where('center_id', $center->id)->where('user_id', $profile->user_id)->lockForUpdate()->first();
            $actorMembership = CenterUser::query()->where('center_id', $center->id)->where('user_id', $actor->id)->lockForUpdate()->first();
            $lockedCenter = Center::query()->whereKey($center->id)->lockForUpdate()->firstOrFail();
            $course = Course::query()->forCenter($center->id)->whereKey($snapshot->course_id)->lockForUpdate()->firstOrFail();

            if ($cohortWasProvided && $targetCohortId === null && $snapshot->cohort_id !== null) {
                abort(422, 'A cohort enrollment cannot be moved without selecting a target class group.');
            }
            $cohortIds = collect([$snapshot->cohort_id, $targetCohortId])->filter()->unique()->sort()->values();
            $cohorts = $cohortIds->isEmpty() ? collect() : Cohort::query()->forCenter($center->id)
                ->where('course_id', $course->id)->whereIn('id', $cohortIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $rows = Enrollment::query()->forCenter($center->id)->where('course_id', $course->id)
                ->where('student_profile_id', $profile->id)->orderBy('id')->lockForUpdate()->get();
            $row = $rows->firstWhere('id', $enrollmentId);
            abort_unless($row, 404);

            if (! $lockedCenter->isActive() || ! $profile->isActive() || ! $studentUser?->isActive() || ! $lockedActor?->isActive() || ! $studentMembership?->isActive()) {
                throw ValidationException::withMessages(['enrollment' => ['Center, student profile, account, and membership must be active for enrollment changes.']]);
            }
            if ($status === Enrollment::STATUS_ACTIVE && ! $course->isPublished()) {
                throw ValidationException::withMessages(['course_id' => ['Course must be published before activating student enrollment.']]);
            }

            $moving = $cohortWasProvided && (int) $targetCohortId !== (int) $row->cohort_id;
            if ($moving) {
                abort_unless($status === Enrollment::STATUS_ACTIVE && $course->enrollment_mode === 'cohort_based', 422, 'This enrollment cannot be moved to a class group.');
                $target = $cohorts->get($targetCohortId);
                abort_unless($target && in_array($target->status, [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS], true), 422, 'The target class group is not accepting students.');
                if (Enrollment::query()->forCenter($center->id)->where('course_id', $course->id)->where('student_profile_id', $profile->id)->where('cohort_id', $target->id)->activeAt()->exists()) {
                    throw ValidationException::withMessages(['cohort_id' => ['The student already has an active enrollment in this class group.']]);
                }
                if ($target->enrollments()->activeAt()->count() >= $target->capacity) {
                    throw ValidationException::withMessages(['cohort_id' => ['The target class group has reached its capacity.']]);
                }
                if (($course->pricing_mode ?? Course::PRICING_UPON_REQUEST) !== Course::PRICING_FREE && (! $row->financial_confirmed_at || ! $row->financial_confirmed_by_user_id || ! $row->financial_authorization_note)) {
                    throw ValidationException::withMessages(['financial_confirmation' => ['A paid enrollment must have financial authorization before it can be moved.']]);
                }
                $row->update(['status' => Enrollment::STATUS_CANCELLED, 'end_at' => now()]);
                $targetRow = $rows->first(fn (Enrollment $item) => (int) $item->cohort_id === (int) $target->id);
                $targetRow ??= new Enrollment(['center_id' => $center->id, 'course_id' => $course->id, 'student_profile_id' => $profile->id, 'cohort_id' => $target->id]);
                $originId = $row->billing_origin_enrollment_id ?: $row->id;
                if ($targetRow->exists && $targetRow->monthly_billing_enabled_snapshot
                    && (int) ($targetRow->billing_origin_enrollment_id ?: $targetRow->id) !== (int) $originId) {
                    throw ValidationException::withMessages(['cohort_id' => ['The target enrollment already has a separate billing history and cannot be merged.']]);
                }
                $billingSnapshot = $row->monthly_billing_enabled_snapshot ? [
                    'monthly_billing_enabled_snapshot' => true,
                    'monthly_fee_amount_snapshot' => $row->monthly_fee_amount_snapshot,
                    'monthly_fee_currency_snapshot' => $row->monthly_fee_currency_snapshot,
                    'billing_anchor_date' => $row->billing_anchor_date,
                    'monthly_billing_activated_at' => $row->monthly_billing_activated_at,
                    'monthly_billing_activated_by_user_id' => $row->monthly_billing_activated_by_user_id,
                    'billing_origin_enrollment_id' => $originId,
                ] : [];
                $targetRow->fill([
                    'granted_by_user_id' => $actorMembership?->isActive() ? $actor->id : $row->granted_by_user_id,
                    'status' => Enrollment::STATUS_ACTIVE, 'start_at' => now(), 'end_at' => null,
                    'financial_confirmed_at' => $row->financial_confirmed_at,
                    'financial_confirmed_by_user_id' => $row->financial_confirmed_by_user_id,
                    'financial_authorization_note' => $row->financial_authorization_note,
                ] + $billingSnapshot)->save();

                return $targetRow->fresh();
            }

            if ($status === Enrollment::STATUS_ACTIVE && ! $row->isActiveAt()) {
                if (! $course->isPublished()) {
                    throw ValidationException::withMessages(['course_id' => ['Course must be published before activating student enrollment.']]);
                }
                $pricingMode = $course->pricing_mode ?? Course::PRICING_UPON_REQUEST;
                if ($pricingMode !== Course::PRICING_FREE && (! $row->financial_confirmed_at || ! $row->financial_confirmed_by_user_id || ! $row->financial_authorization_note)) {
                    throw ValidationException::withMessages(['financial_confirmation' => ['A paid enrollment must have financial authorization before it can be reactivated.']]);
                }
                if ($row->cohort_id !== null) {
                    $group = $cohorts->get($row->cohort_id);
                    abort_unless($group && in_array($group->status, [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS], true), 422, 'This class group is not accepting reactivated enrollments.');
                    if ($group->enrollments()->activeAt()->count() >= $group->capacity) {
                        throw ValidationException::withMessages(['status' => ['The class group has reached its capacity.']]);
                    }
                }
            }
            $row->update(['status' => $status] + ($status === Enrollment::STATUS_ACTIVE && ! $row->isActiveAt() ? ['start_at' => now(), 'end_at' => null] : []));

            return $row->fresh();
        }, 3);
    }

    /** Update roster policy fields under the same center/course/cohort lock order used by enrollment. */
    public function updateCohort(Center $center, int $cohortId, array $changes): Cohort
    {
        $snapshot = Cohort::query()->forCenter($center->id)->whereKey($cohortId)->firstOrFail();

        return DB::transaction(function () use ($center, $snapshot, $changes): Cohort {
            Center::query()->whereKey($center->id)->lockForUpdate()->firstOrFail();
            Course::query()->forCenter($center->id)->whereKey($snapshot->course_id)->lockForUpdate()->firstOrFail();
            $cohort = Cohort::query()->forCenter($center->id)->whereKey($snapshot->id)->lockForUpdate()->firstOrFail();

            if (isset($changes['status']) && $changes['status'] !== $cohort->status) {
                $allowed = [
                    Cohort::STATUS_DRAFT => [Cohort::STATUS_OPEN, Cohort::STATUS_CANCELLED],
                    Cohort::STATUS_OPEN => [Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED],
                    Cohort::STATUS_IN_PROGRESS => [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED],
                    Cohort::STATUS_COMPLETED => [],
                    Cohort::STATUS_CANCELLED => [],
                ];
                abort_unless(in_array($changes['status'], $allowed[$cohort->status] ?? [], true), 422, 'This class group status transition is not allowed.');
                if (in_array($changes['status'], [Cohort::STATUS_CANCELLED, Cohort::STATUS_COMPLETED], true)
                    && $cohort->enrollments()->activeAt()->exists()) {
                    throw ValidationException::withMessages(['status' => ['A class group with active enrollments cannot be completed or cancelled.']]);
                }
            }
            if (isset($changes['capacity']) && $changes['capacity'] < $cohort->enrollments()->activeAt()->count()) {
                throw ValidationException::withMessages(['capacity' => ['Capacity cannot be lower than the active roster.']]);
            }
            $cohort->update($changes);

            return $cohort->fresh();
        }, 3);
    }
}
