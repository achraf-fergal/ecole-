<?php

namespace Tests\Feature\Learning;

use App\Exceptions\ScheduleVersionConflictException;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Enrollment;
use App\Models\PlatformAdmin;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\TeachingAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    /**
     * @param  array{day_of_week: int, start_time: string, end_time: string}  $slot
     */
    private function createPublishedScheduleVersion(
        Center $center,
        Cohort $cohort,
        User $actor,
        int $versionNumber,
        string $effectiveFromDate,
        array $slot,
    ): CohortScheduleVersion {
        $version = CohortScheduleVersion::query()->create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => $versionNumber,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'timezone_snapshot' => $center->timezone,
        ]);

        CohortSchedule::query()->create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'schedule_version_id' => $version->id,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => $slot['day_of_week'],
            'start_time' => $slot['start_time'],
            'end_time' => $slot['end_time'],
        ]);

        $effectiveFromAtUtc = Carbon::createFromFormat(
            '!Y-m-d',
            $effectiveFromDate,
            $center->timezone
        )->utc();

        $version->update([
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => $effectiveFromDate,
            'effective_from_at_utc' => $effectiveFromAtUtc,
            'published_at' => now('UTC'),
            'published_by_user_id' => $actor->id,
        ]);

        return $version->fresh('schedules');
    }

    private function createCohort(
        Center $center,
        Course $course,
        string $name,
    ): Cohort {
        return Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'name' => $name,
            'status' => Cohort::STATUS_OPEN,
            'starts_at' => Carbon::parse('2026-12-13 00:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
        ]);
    }

    private function createAssignedCohortTeacher(
        Center $center,
        Course $course,
        Cohort $cohort,
        User $teacher,
        User $actor,
    ): TeachingAssignment {
        return TeachingAssignment::query()->create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'cohort_id' => $cohort->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
            'effective_from' => '2026-12-13',
            'assigned_by_user_id' => $actor->id,
        ]);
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
                'effective_from' => now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString(),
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
                'effective_from' => now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString(),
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
                'effective_from' => now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString(),
            ])->assertCreated();

        $this->withHeaders($this->asUser($admin))
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/teaching-assignments", [
                'teacher_user_id' => $coTeacher1->id,
                'cohort_id' => $cohort->id,
                'assignment_scope' => 'cohort',
                'role' => 'co_teacher',
                'effective_from' => now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString(),
            ])->assertCreated();

        $this->withHeaders($this->asUser($admin))
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/teaching-assignments", [
                'teacher_user_id' => $coTeacher2->id,
                'cohort_id' => $cohort->id,
                'assignment_scope' => 'cohort',
                'role' => 'co_teacher',
                'effective_from' => now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString(),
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
                'effective_from' => now($centerA->timezone ?: config('app.timezone', 'UTC'))->toDateString(),
            ])->assertStatus(422)->assertJsonValidationErrors(['teacher_user_id']);

        // Suspended CenterUser rejected
        $this->withHeaders($this->asUser($adminA))
            ->postJson("/api/centers/{$centerA->slug}/admin/courses/{$course1->slug}/teaching-assignments", [
                'teacher_user_id' => $suspendedTeacher->id,
                'assignment_scope' => 'course',
                'role' => 'course_instructor',
                'effective_from' => now($centerA->timezone ?: config('app.timezone', 'UTC'))->toDateString(),
            ])->assertStatus(422)->assertJsonValidationErrors(['teacher_user_id']);

        // Cross-center teacher rejected
        $this->withHeaders($this->asUser($adminA))
            ->postJson("/api/centers/{$centerA->slug}/admin/courses/{$course1->slug}/teaching-assignments", [
                'teacher_user_id' => $teacherB->id,
                'assignment_scope' => 'course',
                'role' => 'course_instructor',
                'effective_from' => now($centerA->timezone ?: config('app.timezone', 'UTC'))->toDateString(),
            ])->assertStatus(422)->assertJsonValidationErrors(['teacher_user_id']);

        // Cohort belonging to different course rejected
        $validTeacher = $this->createCenterMember($centerA, 'teacher');
        $this->withHeaders($this->asUser($adminA))
            ->postJson("/api/centers/{$centerA->slug}/admin/courses/{$course1->slug}/teaching-assignments", [
                'teacher_user_id' => $validTeacher->id,
                'cohort_id' => $cohortOfCourse2->id,
                'assignment_scope' => 'cohort',
                'role' => 'lead',
                'effective_from' => now($centerA->timezone ?: config('app.timezone', 'UTC'))->toDateString(),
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
        $module = CourseModule::factory()->forCourse($course)->published()->create();

        /** @var LearningAccessService $access */
        $access = app(LearningAccessService::class);

        // Cohort teacher can access cohort1, NOT cohort2, NOT final exam, NOT course settings
        $this->assertTrue($access->canAccessCohort($cohortTeacher, $cohort1, $center));
        $this->assertFalse($access->canAccessCohort($cohortTeacher, $cohort2, $center));
        $this->assertFalse($access->canManageFinalExam($cohortTeacher, $course, $center));
        $this->assertFalse($access->canManageCourseSettings($cohortTeacher, $course, $center));
        $this->assertFalse($access->canManageModuleAssessments($cohortTeacher, $course, $center));
        $this->withHeaders($this->asUser($cohortTeacher))
            ->getJson("/api/centers/{$center->slug}/teacher/courses/{$course->slug}/modules/{$module->id}/assessment")
            ->assertForbidden();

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
        $this->assertTrue($access->canManageModuleAssessments($courseInstructor, $course, $center));
        $this->assertFalse($access->canManageCertificateSettings($courseInstructor, $course, $center));
        $this->withHeaders($this->asUser($courseInstructor))
            ->getJson("/api/centers/{$center->slug}/teacher/courses/{$course->slug}/modules/{$module->id}/assessment")
            ->assertOk();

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
        $this->assertTrue($access->canManageModuleAssessments($admin, $course, $center));
        $this->assertTrue($access->canManageCertificateSettings($admin, $course, $center));
        $this->assertTrue($access->canAccessCohort($admin, $cohort2, $center));

        // Super Admin without center_admin cannot bypass center financial authorization or center_admin-only student enrollment
        $this->assertTrue($access->isAdministrativeViewer($superAdmin, $center));
        $this->assertFalse($access->isCenterOperationalAdmin($superAdmin, $center));
        $this->assertFalse($access->canManageFinalExam($superAdmin, $course, $center));
        $this->assertFalse($access->canManageModuleAssessments($superAdmin, $course, $center));
        $draftCourse = Course::factory()->forCenter($center)
            ->withLanguage($course->language)
            ->withLevel($course->level)
            ->create();
        $this->assertTrue($access->canAccessCourse($superAdmin, $draftCourse, $center));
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

    public function test_scheduled_assignment_becomes_effective_on_center_dates_without_status_mutation(): void
    {
        $center = Center::factory()->create(['timezone' => 'Asia/Tokyo']);
        $admin = $this->createCenterMember($center, 'center_admin');
        $teacher = $this->createCenterMember($center, 'teacher');
        $course = Course::factory()->forCenter($center)->published()->create(['published_at' => '2026-01-01 00:00:00']);
        $service = app(TeachingAssignmentService::class);
        $access = app(LearningAccessService::class);

        $this->travelTo(Carbon::parse('2026-12-09 14:59:59', 'UTC'));
        $assignment = $service->assignCourseTeacher($center, $course, $teacher, $admin, [
            'effective_from' => '2026-12-10',
            'effective_until' => '2026-12-12',
        ]);
        $this->assertSame(TeachingAssignment::STATUS_SCHEDULED, $assignment->status);
        $this->assertFalse($access->canTeachCourse($teacher, $course, $center));

        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        $this->assertTrue($access->canTeachCourse($teacher, $course, $center));
        $this->assertSame(TeachingAssignment::STATUS_SCHEDULED, $assignment->fresh()->status);

        $this->travelTo(Carbon::parse('2026-12-11 15:00:00', 'UTC'));
        $this->assertFalse($access->canTeachCourse($teacher, $course, $center));
    }

    public function test_draft_cohort_lead_assignment_only_grants_access_after_group_opens(): void
    {
        $center = Center::factory()->create(['timezone' => 'Asia/Tokyo']);
        $admin = $this->createCenterMember($center, 'center_admin');
        $teacher = $this->createCenterMember($center, 'teacher');
        $course = Course::factory()->forCenter($center)->published()->create([
            'enrollment_mode' => 'cohort_based',
            'published_at' => '2026-01-01 00:00:00',
        ]);
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_DRAFT,
            'teacher_user_id' => null,
        ]);
        $this->travelTo(Carbon::parse('2026-12-09 14:00:00', 'UTC'));
        $assignment = app(TeachingAssignmentService::class)->assignCohortTeacher(
            $center,
            $cohort,
            $teacher,
            $admin,
            TeachingAssignment::ROLE_LEAD,
            ['effective_from' => '2026-12-10']
        );
        $access = app(LearningAccessService::class);

        $this->assertSame(TeachingAssignment::STATUS_SCHEDULED, $assignment->status);
        $this->assertFalse($access->canAccessCohort($teacher, $cohort, $center));

        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC'));
        $this->assertFalse($access->canAccessCohort($teacher, $cohort, $center));
        $cohort->update(['status' => Cohort::STATUS_OPEN]);
        $this->assertTrue($access->canAccessCohort($teacher, $cohort->fresh(), $center));
    }

    public function test_legacy_cohort_update_preserves_future_lead_and_rolls_back_group_changes(): void
    {
        $center = Center::factory()->create(['timezone' => 'Asia/Tokyo']);
        $admin = $this->createCenterMember($center, 'center_admin');
        $currentTeacher = $this->createCenterMember($center, 'teacher');
        $futureTeacher = $this->createCenterMember($center, 'teacher');
        $course = Course::factory()->forCenter($center)->published()->create([
            'enrollment_mode' => 'cohort_based',
            'published_at' => '2026-01-01 00:00:00',
        ]);
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_DRAFT,
            'teacher_user_id' => null,
        ]);
        $this->travelTo(Carbon::parse('2026-12-09 14:00:00', 'UTC'));
        $futureAssignment = app(TeachingAssignmentService::class)->assignCohortTeacher(
            $center,
            $cohort,
            $futureTeacher,
            $admin,
            TeachingAssignment::ROLE_LEAD,
            ['effective_from' => '2026-12-12']
        );

        $response = $this->withHeaders($this->asUser($admin))
            ->patchJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}", [
                'status' => Cohort::STATUS_OPEN,
                'teacher_user_id' => $currentTeacher->id,
            ]);

        $response->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->assertSame(Cohort::STATUS_DRAFT, $cohort->fresh()->status);
        $this->assertDatabaseHas('teaching_assignments', [
            'id' => $futureAssignment->id,
            'status' => TeachingAssignment::STATUS_SCHEDULED,
            'teacher_user_id' => $futureTeacher->id,
        ]);
    }

    public function test_teacher_courses_assigned_cohort_count_for_course_instructor_vs_cohort_teacher(): void
    {
        $center = Center::factory()->create(['timezone' => 'America/New_York']);
        $admin = $this->createCenterMember($center, 'center_admin');
        $courseInstructor = $this->createCenterMember($center, 'teacher');
        $cohortTeacher = $this->createCenterMember($center, 'teacher');

        // 2026-12-10 02:00 UTC is still 2026-12-09 21:00 in America/New_York
        $this->travelTo(Carbon::parse('2026-12-10 02:00:00', 'UTC'));

        $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
        $openCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);
        $inProgressCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_IN_PROGRESS]);
        Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_COMPLETED]);
        Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_DRAFT]);
        Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_CANCELLED]);

        /** @var TeachingAssignmentService $service */
        $service = app(TeachingAssignmentService::class);
        $service->assignCourseTeacher($center, $course, $courseInstructor, $admin, [
            'effective_from' => '2026-12-09',
        ]);
        $service->assignCohortTeacher($center, $openCohort, $cohortTeacher, $admin, TeachingAssignment::ROLE_LEAD, [
            'effective_from' => '2026-12-09',
        ]);

        // Course instructor sees all 3 valid cohorts (open, in_progress, completed), excluding draft & cancelled
        $this->withHeaders($this->asUser($courseInstructor))
            ->getJson("/api/centers/{$center->slug}/teacher/courses")
            ->assertOk()
            ->assertJsonPath('data.0.assigned_cohort_count', 3);

        // Cohort-only teacher sees only their 1 explicitly assigned cohort
        $this->withHeaders($this->asUser($cohortTeacher))
            ->getJson("/api/centers/{$center->slug}/teacher/courses")
            ->assertOk()
            ->assertJsonPath('data.0.assigned_cohort_count', 1);

        // Assign cohortTeacher to a second cohort starting tomorrow in America/New_York (2026-12-10) -> still 1 today
        $service->assignCohortTeacher($center, $inProgressCohort, $cohortTeacher, $admin, TeachingAssignment::ROLE_CO_TEACHER, [
            'effective_from' => '2026-12-10',
        ]);

        $this->withHeaders($this->asUser($cohortTeacher))
            ->getJson("/api/centers/{$center->slug}/teacher/courses")
            ->assertOk()
            ->assertJsonPath('data.0.assigned_cohort_count', 1);
    }

    public function test_legacy_reconciliation_handles_scheduled_after_effective_from_and_active_after_effective_until(): void
    {
        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $admin = $this->createCenterMember($center, 'center_admin');
        $scheduledTeacher = $this->createCenterMember($center, 'teacher');
        $expiringTeacher = $this->createCenterMember($center, 'teacher');

        $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_OPEN,
            'teacher_user_id' => null,
        ]);

        /** @var TeachingAssignmentService $service */
        $service = app(TeachingAssignmentService::class);

        $this->travelTo(Carbon::parse('2026-12-09 10:00:00', 'Africa/Casablanca'));

        // Active course instructor expiring tomorrow (2026-12-10)
        $service->assignCourseTeacher($center, $course, $expiringTeacher, $admin, [
            'effective_from' => '2026-12-01',
            'effective_until' => '2026-12-10',
        ]);

        // Scheduled cohort lead starting tomorrow (2026-12-10)
        $service->assignCohortTeacher($center, $cohort, $scheduledTeacher, $admin, TeachingAssignment::ROLE_LEAD, [
            'effective_from' => '2026-12-10',
        ]);

        // Before 2026-12-10: expiringTeacher is in course_teachers, scheduledTeacher is NOT in cohorts.teacher_user_id
        $this->assertTrue(DB::table('course_teachers')->where('course_id', $course->id)->where('teacher_user_id', $expiringTeacher->id)->exists());
        $this->assertNull($cohort->fresh()->teacher_user_id);

        // Advance to 2026-12-10: scheduled assignment is now effective and active assignment has reached effective_until
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Africa/Casablanca'));

        $this->artisan('teaching-assignments:reconcile-legacy', ['--center' => $center->slug])
            ->assertSuccessful();

        $this->assertFalse(DB::table('course_teachers')->where('course_id', $course->id)->where('teacher_user_id', $expiringTeacher->id)->exists());
        $this->assertSame($scheduledTeacher->id, $cohort->fresh()->teacher_user_id);
    }

    public function test_certificate_listing_authorization_for_admin_course_instructor_cohort_teacher_and_super_admin(): void
    {
        $center = Center::factory()->create();
        $admin = $this->createCenterMember($center, 'center_admin');
        $courseInstructor = $this->createCenterMember($center, 'teacher');
        $cohortTeacher = $this->createCenterMember($center, 'teacher');
        $superAdmin = User::factory()->create(['email_verified_at' => now()]);
        PlatformAdmin::create(['user_id' => $superAdmin->id]);

        $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);

        /** @var TeachingAssignmentService $service */
        $service = app(TeachingAssignmentService::class);
        $service->assignCourseTeacher($center, $course, $courseInstructor, $admin);
        $service->assignCohortTeacher($center, $cohort, $cohortTeacher, $admin, TeachingAssignment::ROLE_LEAD);

        // Center Admin can list certificates
        $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates")
            ->assertOk();

        // Platform Super Admin can list certificates via platform admin route
        $this->withHeaders($this->asUser($superAdmin))
            ->getJson("/api/platform-admin/centers/{$center->slug}/courses/{$course->slug}/certificates")
            ->assertOk();

        // Course Instructor CANNOT list certificates, while retaining final exam authoring access
        $this->withHeaders($this->asUser($courseInstructor))
            ->getJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates")
            ->assertForbidden();

        $this->withHeaders($this->asUser($courseInstructor))
            ->getJson("/api/centers/{$center->slug}/teacher/courses/{$course->slug}/final-exam")
            ->assertOk();

        // Cohort Teacher CANNOT list certificates
        $this->withHeaders($this->asUser($cohortTeacher))
            ->getJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates")
            ->assertForbidden();
    }

    public function test_cohort_assignment_locks_users_before_center_memberships(): void
    {
        $center = Center::factory()->create();
        $admin = $this->createCenterMember($center, 'center_admin');
        $teacher = $this->createCenterMember($center, 'teacher');
        $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
        $cohort = $this->createCohort($center, $course, 'Lock order cohort');

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        app(TeachingAssignmentService::class)->assignCohortTeacher(
            $center,
            $cohort,
            $teacher,
            $admin,
            TeachingAssignment::ROLE_CO_TEACHER,
            ['effective_from' => '2026-12-13'],
        );

        $queries = DB::connection()->getQueryLog();
        DB::connection()->disableQueryLog();
        $userLockIndex = null;
        $membershipLockIndex = null;

        foreach ($queries as $index => $query) {
            $sql = strtolower(str_replace(['"', '`'], '', $query['query']));
            if ($userLockIndex === null && str_contains($sql, 'from users') && str_contains($sql, 'where id in')) {
                $userLockIndex = $index;
            }
            if ($membershipLockIndex === null && str_contains($sql, 'from center_user') && str_contains($sql, 'where center_id')) {
                $membershipLockIndex = $index;
            }
        }

        $this->assertNotNull($userLockIndex, 'Expected a locked User query.');
        $this->assertNotNull($membershipLockIndex, 'Expected a locked CenterUser query.');
        $this->assertLessThan($membershipLockIndex, $userLockIndex, 'User rows must be locked before CenterUser rows.');
    }

    public function test_adding_a_cohort_teacher_is_rejected_for_an_overlapping_published_slot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterMember($center, 'center_admin');
            $teacher = $this->createCenterMember($center, 'teacher');
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $targetCohort = $this->createCohort($center, $course, 'Assignment target');
            $otherCohort = $this->createCohort($center, $course, 'Already booked');

            $this->createPublishedScheduleVersion($center, $targetCohort, $admin, 1, '2026-12-13', [
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '10:00:00',
                'end_time' => '11:00:00',
            ]);
            $this->createPublishedScheduleVersion($center, $otherCohort, $admin, 1, '2026-12-13', [
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '10:30:00',
                'end_time' => '11:30:00',
            ]);
            $this->createAssignedCohortTeacher($center, $course, $otherCohort, $teacher, $admin);

            try {
                app(TeachingAssignmentService::class)->assignCohortTeacher(
                    $center,
                    $targetCohort,
                    $teacher,
                    $admin,
                    TeachingAssignment::ROLE_CO_TEACHER,
                    ['effective_from' => '2026-12-13'],
                );
                $this->fail('Expected an overlapping published schedule to reject the Cohort assignment.');
            } catch (ScheduleVersionConflictException $exception) {
                $this->assertSame('teacher_schedule_conflict', $exception->errorCode);
                $this->assertSame(409, $exception->statusCode);
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_adding_a_cohort_teacher_succeeds_without_an_overlapping_slot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterMember($center, 'center_admin');
            $teacher = $this->createCenterMember($center, 'teacher');
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $targetCohort = $this->createCohort($center, $course, 'Non-overlapping target');
            $otherCohort = $this->createCohort($center, $course, 'Different weekday');

            $this->createPublishedScheduleVersion($center, $targetCohort, $admin, 1, '2026-12-13', [
                'day_of_week' => CohortSchedule::TUESDAY,
                'start_time' => '10:00:00',
                'end_time' => '11:00:00',
            ]);
            $this->createPublishedScheduleVersion($center, $otherCohort, $admin, 1, '2026-12-13', [
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '10:00:00',
                'end_time' => '11:00:00',
            ]);
            $this->createAssignedCohortTeacher($center, $course, $otherCohort, $teacher, $admin);

            $assignment = app(TeachingAssignmentService::class)->assignCohortTeacher(
                $center,
                $targetCohort,
                $teacher,
                $admin,
                TeachingAssignment::ROLE_CO_TEACHER,
                ['effective_from' => '2026-12-13'],
            );

            $this->assertSame($teacher->id, $assignment->teacher_user_id);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_assignment_starting_at_a_new_version_does_not_conflict_with_the_superseded_version(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterMember($center, 'center_admin');
            $teacher = $this->createCenterMember($center, 'teacher');
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $targetCohort = $this->createCohort($center, $course, 'Version boundary target');
            $otherCohort = $this->createCohort($center, $course, 'Monday booking');

            $this->createPublishedScheduleVersion($center, $targetCohort, $admin, 1, '2026-12-13', [
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '10:00:00',
                'end_time' => '11:00:00',
            ]);
            $this->createPublishedScheduleVersion($center, $targetCohort, $admin, 2, '2026-12-20', [
                'day_of_week' => CohortSchedule::TUESDAY,
                'start_time' => '10:00:00',
                'end_time' => '11:00:00',
            ]);
            $this->createPublishedScheduleVersion($center, $otherCohort, $admin, 1, '2026-12-13', [
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '10:00:00',
                'end_time' => '11:00:00',
            ]);
            $this->createAssignedCohortTeacher($center, $course, $otherCohort, $teacher, $admin);

            $assignment = app(TeachingAssignmentService::class)->assignCohortTeacher(
                $center,
                $targetCohort,
                $teacher,
                $admin,
                TeachingAssignment::ROLE_CO_TEACHER,
                ['effective_from' => '2026-12-20'],
            );

            $this->assertSame('2026-12-20', $assignment->effective_from->toDateString());
        } finally {
            Carbon::setTestNow();
        }
    }
}
