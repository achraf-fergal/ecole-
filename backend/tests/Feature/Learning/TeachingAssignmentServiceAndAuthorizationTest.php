<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\PlatformAdmin;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\TeachingAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeachingAssignmentServiceAndAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function createCenterMember(Center $center, string $roleKey, string $membershipStatus = 'active'): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => $membershipStatus,
        ]);
        $role = Role::firstOrCreate(['key' => $roleKey], ['name' => ucfirst(str_replace('_', ' ', $roleKey))]);
        $membership->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    private function asUser(User $user): array
    {
        return ['Authorization' => 'Bearer '.auth('api')->login($user)];
    }

    public function test_course_assignment_cohort_lead_multiple_co_teachers_and_idempotency(): void
    {
        $center = Center::factory()->create();
        $admin = $this->createCenterMember($center, 'center_admin');
        $instructor = $this->createCenterMember($center, 'teacher');
        $lead = $this->createCenterMember($center, 'teacher');
        $coTeacher1 = $this->createCenterMember($center, 'teacher');
        $coTeacher2 = $this->createCenterMember($center, 'teacher');

        $course = Course::factory()->forCenter($center)->published()->create([
            'enrollment_mode' => 'cohort_based',
        ]);
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_OPEN,
            'teacher_user_id' => null,
        ]);

        // 1. Course-level assignment via API
        $resCourse = $this->withHeaders($this->asUser($admin))
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/teaching-assignments", [
                'teacher_user_id' => $instructor->id,
                'assignment_scope' => 'course',
                'role' => 'course_instructor',
            ]);
        $resCourse->assertCreated()
            ->assertJsonPath('teaching_assignment.assignment_scope', 'course')
            ->assertJsonPath('teaching_assignment.role', 'course_instructor');

        // 2. Repeated request is idempotent (same ID, no duplicate row)
        $resRepeat = $this->withHeaders($this->asUser($admin))
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/teaching-assignments", [
                'teacher_user_id' => $instructor->id,
                'assignment_scope' => 'course',
                'role' => 'course_instructor',
            ]);
        $resRepeat->assertCreated();
        $this->assertSame(
            $resCourse->json('teaching_assignment.id'),
            $resRepeat->json('teaching_assignment.id')
        );
        $this->assertSame(1, TeachingAssignment::where('course_id', $course->id)->where('assignment_scope', 'course')->count());

        // 3. Cohort lead + multiple co-teachers
        $this->withHeaders($this->asUser($admin))
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/teaching-assignments", [
                'teacher_user_id' => $lead->id,
                'cohort_id' => $cohort->id,
                'assignment_scope' => 'cohort',
                'role' => 'lead',
            ])->assertCreated();

        $this->withHeaders($this->asUser($admin))
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/teaching-assignments", [
                'teacher_user_id' => $coTeacher1->id,
                'cohort_id' => $cohort->id,
                'assignment_scope' => 'cohort',
                'role' => 'co_teacher',
            ])->assertCreated();

        $this->withHeaders($this->asUser($admin))
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/teaching-assignments", [
                'teacher_user_id' => $coTeacher2->id,
                'cohort_id' => $cohort->id,
                'assignment_scope' => 'cohort',
                'role' => 'co_teacher',
            ])->assertCreated();

        $this->assertSame(3, TeachingAssignment::where('cohort_id', $cohort->id)->active()->count());
        $this->assertSame($lead->id, $cohort->fresh()->teacher_user_id);
    }

    public function test_one_lead_per_effective_scope_and_ending_or_cancelling_preserves_history(): void
    {
        $center = Center::factory()->create();
        $admin = $this->createCenterMember($center, 'center_admin');
        $lead1 = $this->createCenterMember($center, 'teacher');
        $lead2 = $this->createCenterMember($center, 'teacher');

        $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'teacher_user_id' => null]);

        /** @var TeachingAssignmentService $service */
        $service = app(TeachingAssignmentService::class);

        $a1 = $service->assignCohortTeacher($center, $cohort, $lead1, $admin, TeachingAssignment::ROLE_LEAD, [
            'effective_from' => '2026-09-01',
            'effective_until' => '2026-10-01',
        ]);

        // Overlapping lead on same cohort must be rejected
        try {
            $service->assignCohortTeacher($center, $cohort, $lead2, $admin, TeachingAssignment::ROLE_LEAD, [
                'effective_from' => '2026-09-15',
                'effective_until' => '2026-10-15',
            ]);
            $this->fail('Expected ValidationException for overlapping cohort lead.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('teacher_user_id', $e->errors());
        }

        // Non-overlapping sequential handoff succeeds
        $a2 = $service->assignCohortTeacher($center, $cohort, $lead2, $admin, TeachingAssignment::ROLE_LEAD, [
            'effective_from' => '2026-10-01',
            'effective_until' => '2026-11-01',
        ]);

        // End a1 via API and cancel a2 via API; both historical rows remain
        $this->withHeaders($this->asUser($admin))
            ->postJson("/api/centers/{$center->slug}/admin/teaching-assignments/{$a1->id}/end", [
                'end_reason' => 'Term completed',
            ])->assertOk()->assertJsonPath('teaching_assignment.status', 'ended');

        $this->withHeaders($this->asUser($admin))
            ->postJson("/api/centers/{$center->slug}/admin/teaching-assignments/{$a2->id}/cancel", [
                'end_reason' => 'Schedule cancelled',
            ])->assertOk()->assertJsonPath('teaching_assignment.status', 'cancelled');

        $this->assertDatabaseHas('teaching_assignments', ['id' => $a1->id, 'status' => 'ended', 'ended_by_user_id' => $admin->id]);
        $this->assertDatabaseHas('teaching_assignments', ['id' => $a2->id, 'status' => 'cancelled', 'ended_by_user_id' => $admin->id]);
        $this->assertNull($cohort->fresh()->teacher_user_id);
    }

    public function test_teacher_role_active_membership_cross_center_and_cohort_course_validation(): void
    {
        $centerA = Center::factory()->create();
        $centerB = Center::factory()->create();
        $adminA = $this->createCenterMember($centerA, 'center_admin');
        $studentOnly = $this->createCenterMember($centerA, 'student');
        $suspendedTeacher = $this->createCenterMember($centerA, 'teacher', 'suspended');
        $teacherB = $this->createCenterMember($centerB, 'teacher');

        $course1 = Course::factory()->forCenter($centerA)->published()->create(['enrollment_mode' => 'cohort_based']);
        $course2 = Course::factory()->forCenter($centerA)->published()->create([
            'language_id' => $course1->language_id,
            'level_id' => $course1->level_id,
            'enrollment_mode' => 'cohort_based',
        ]);
        $cohortOfCourse2 = Cohort::factory()->forCenter($centerA)->forCourse($course2)->create(['status' => Cohort::STATUS_OPEN]);

        // Member without teacher role rejected
        $this->withHeaders($this->asUser($adminA))
            ->postJson("/api/centers/{$centerA->slug}/admin/courses/{$course1->slug}/teaching-assignments", [
                'teacher_user_id' => $studentOnly->id,
                'assignment_scope' => 'course',
                'role' => 'course_instructor',
            ])->assertStatus(422)->assertJsonValidationErrors(['teacher_user_id']);

        // Suspended CenterUser rejected
        $this->withHeaders($this->asUser($adminA))
            ->postJson("/api/centers/{$centerA->slug}/admin/courses/{$course1->slug}/teaching-assignments", [
                'teacher_user_id' => $suspendedTeacher->id,
                'assignment_scope' => 'course',
                'role' => 'course_instructor',
            ])->assertStatus(422)->assertJsonValidationErrors(['teacher_user_id']);

        // Cross-center teacher rejected
        $this->withHeaders($this->asUser($adminA))
            ->postJson("/api/centers/{$centerA->slug}/admin/courses/{$course1->slug}/teaching-assignments", [
                'teacher_user_id' => $teacherB->id,
                'assignment_scope' => 'course',
                'role' => 'course_instructor',
            ])->assertStatus(422)->assertJsonValidationErrors(['teacher_user_id']);

        // Cohort belonging to different course rejected
        $validTeacher = $this->createCenterMember($centerA, 'teacher');
        $this->withHeaders($this->asUser($adminA))
            ->postJson("/api/centers/{$centerA->slug}/admin/courses/{$course1->slug}/teaching-assignments", [
                'teacher_user_id' => $validTeacher->id,
                'cohort_id' => $cohortOfCourse2->id,
                'assignment_scope' => 'cohort',
                'role' => 'lead',
            ])->assertStatus(422)->assertJsonValidationErrors(['cohort_id']);
    }

    public function test_authorization_boundaries_for_cohort_teacher_course_instructor_suspended_teacher_and_super_admin(): void
    {
        $center = Center::factory()->create();
        $admin = $this->createCenterMember($center, 'center_admin');
        $cohortTeacher = $this->createCenterMember($center, 'teacher');
        $courseInstructor = $this->createCenterMember($center, 'teacher');
        $studentUser = $this->createCenterMember($center, 'student');
        $studentProfile = StudentProfile::factory()->create([
            'center_id' => $center->id,
            'user_id' => $studentUser->id,
        ]);

        $superAdmin = User::factory()->create(['email_verified_at' => now()]);
        PlatformAdmin::create(['user_id' => $superAdmin->id]);

        $course = Course::factory()->forCenter($center)->published()->create([
            'enrollment_mode' => 'cohort_based',
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => 1000,
        ]);
        $cohort1 = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);
        $cohort2 = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);

        Enrollment::factory()->forCenter($center)->forCourse($course)->forCohort($cohort2)->forStudentProfile($studentProfile)->create([
            'status' => Enrollment::STATUS_ACTIVE,
        ]);

        /** @var TeachingAssignmentService $service */
        $service = app(TeachingAssignmentService::class);
        $service->assignCohortTeacher($center, $cohort1, $cohortTeacher, $admin, TeachingAssignment::ROLE_LEAD);
        $service->assignCourseTeacher($center, $course, $courseInstructor, $admin);

        /** @var LearningAccessService $access */
        $access = app(LearningAccessService::class);

        // Cohort teacher can access cohort1, NOT cohort2, NOT final exam, NOT course settings
        $this->assertTrue($access->canAccessCohort($cohortTeacher, $cohort1, $center));
        $this->assertFalse($access->canAccessCohort($cohortTeacher, $cohort2, $center));
        $this->assertFalse($access->canManageFinalExam($cohortTeacher, $course, $center));
        $this->assertFalse($access->canManageCourseSettings($cohortTeacher, $course, $center));

        $this->withHeaders($this->asUser($cohortTeacher))
            ->getJson("/api/centers/{$center->slug}/teacher/cohorts/{$cohort2->id}/roster")
            ->assertForbidden();

        $this->withHeaders($this->asUser($cohortTeacher))
            ->getJson("/api/centers/{$center->slug}/teacher/courses/{$course->slug}")
            ->assertOk()
            ->assertJsonCount(1, 'data.cohorts')
            ->assertJsonPath('data.cohorts.0.id', $cohort1->id);

        // Course instructor can manage final exam and access cohorts, but CANNOT manage certificate settings, finance, or enrollments
        $this->assertTrue($access->canManageFinalExam($courseInstructor, $course, $center));
        $this->assertFalse($access->canManageCertificateSettings($courseInstructor, $course, $center));

        $this->withHeaders($this->asUser($courseInstructor))
            ->putJson("/api/centers/{$center->slug}/teacher/courses/{$course->slug}/certificate-settings", [
                'certificate_enabled' => true,
            ])->assertForbidden();

        $this->withHeaders($this->asUser($courseInstructor))
            ->postJson("/api/centers/{$center->slug}/admin/students/{$studentProfile->id}/enrollments", [
                'course_id' => $course->id,
                'cohort_id' => $cohort1->id,
            ])->assertForbidden();

        // Center Admin retains full operational authority
        $this->assertTrue($access->canManageCourseSettings($admin, $course, $center));
        $this->assertTrue($access->canManageCertificateSettings($admin, $course, $center));
        $this->assertTrue($access->canAccessCohort($admin, $cohort2, $center));

        // Super Admin without center_admin cannot bypass center financial authorization or center_admin-only student enrollment
        $this->withHeaders($this->asUser($superAdmin))
            ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort1->id}/students", [
                'user_id' => $studentUser->id,
                'financial_confirmed' => true,
                'financial_authorization_note' => 'Bypass attempt',
            ])->assertStatus(422)->assertJsonValidationErrors(['financial_confirmation']);

        $this->withHeaders($this->asUser($superAdmin))
            ->postJson("/api/centers/{$center->slug}/admin/students/{$studentProfile->id}/enrollments", [
                'course_id' => $course->id,
                'cohort_id' => $cohort1->id,
            ])->assertStatus(422)->assertJsonValidationErrors(['financial_confirmation']);

        // Suspended teacher loses access immediately, while historical assignment remains
        CenterUser::where('center_id', $center->id)->where('user_id', $cohortTeacher->id)->update(['status' => 'suspended']);
        $this->assertFalse($access->canTeachCourse($cohortTeacher->fresh(), $course, $center));
        $this->assertFalse($access->canAccessCohort($cohortTeacher->fresh(), $cohort1, $center));
        $this->assertSame(1, TeachingAssignment::where('teacher_user_id', $cohortTeacher->id)->count());
    }
}
