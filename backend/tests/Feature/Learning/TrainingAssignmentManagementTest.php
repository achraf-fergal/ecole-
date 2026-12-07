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
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrainingAssignmentManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function member(Center $center, string $roleKey): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::query()->where('key', $roleKey)->value('id'));

        return $user;
    }

    public function test_admin_can_enroll_a_student_and_assign_a_teacher_to_a_course_group(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $student = $this->member($center, 'student');
        $teacher = $this->member($center, 'teacher');
        $course = Course::factory()->forCenter($center)->published()->create(['pricing_mode' => Course::PRICING_FREE]);
        $cohort = Cohort::factory()->forCourse($course)->inProgress()->create();
        $token = auth('api')->login($admin);

        $base = "/api/centers/{$center->slug}/admin";
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/training-assignments")
            ->assertOk()
            ->assertJsonPath('courses.0.cohorts.0.id', $cohort->id)
            ->assertJsonMissingPath('members');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/cohorts/{$cohort->id}/students", ['user_id' => $student->id])
            ->assertCreated()
            ->assertJsonPath('enrollment.status', Enrollment::STATUS_ACTIVE);

        $profile = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $student->id)->firstOrFail();
        $this->assertDatabaseHas('enrollments', [
            'center_id' => $center->id,
            'course_id' => $course->id,
            'student_profile_id' => $profile->id,
            'cohort_id' => $cohort->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'financial_confirmed_at' => null,
            'financial_confirmed_by_user_id' => null,
            'financial_authorization_note' => null,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("{$base}/cohorts/{$cohort->id}/teacher", ['teacher_user_id' => $teacher->id])
            ->assertOk()
            ->assertJsonPath('teacher.id', $teacher->id);

        $this->assertDatabaseHas('cohorts', ['id' => $cohort->id, 'teacher_user_id' => $teacher->id]);
    }

    public function test_online_individual_course_enrollment_does_not_require_a_cohort(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $student = $this->member($center, 'center_admin');
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'individual',
            'pricing_mode' => Course::PRICING_FREE,
        ]);
        $token = auth('api')->login($admin);
        $base = "/api/centers/{$center->slug}/admin";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/courses/{$course->slug}/enrollments", ['user_id' => $student->id])
            ->assertCreated()
            ->assertJsonPath('enrollment.status', Enrollment::STATUS_ACTIVE);

        $profile = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $student->id)->firstOrFail();
        $this->assertDatabaseHas('enrollments', [
            'center_id' => $center->id,
            'course_id' => $course->id,
            'student_profile_id' => $profile->id,
            'cohort_id' => null,
            'status' => Enrollment::STATUS_ACTIVE,
        ]);
        $this->assertTrue($student->fresh()->hasRoleInCenter($center, 'student'));
    }

    public function test_course_instructor_assignment_requires_center_teacher_role(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $teacher = $this->member($center, 'teacher');
        $memberWithoutTeacherRole = $this->member($center, 'student');
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'individual',
            'pricing_mode' => Course::PRICING_FREE,
        ]);
        $token = auth('api')->login($admin);
        $url = "/api/centers/{$center->slug}/admin/courses/{$course->slug}/teachers";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson($url, ['teacher_user_id' => $memberWithoutTeacherRole->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson($url, ['teacher_user_id' => $teacher->id])
            ->assertOk();

        $this->assertDatabaseHas('course_teachers', [
            'center_id' => $center->id,
            'course_id' => $course->id,
            'teacher_user_id' => $teacher->id,
        ]);
    }

    public function test_platform_admin_without_center_membership_can_grant_enrollment_without_invalid_grantor_fk(): void
    {
        $center = Center::factory()->create();
        $student = $this->member($center, 'student');
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'individual',
            'pricing_mode' => Course::PRICING_FREE,
        ]);
        $platformAdmin = User::factory()->create(['email_verified_at' => now()]);
        PlatformAdmin::query()->create(['user_id' => $platformAdmin->id]);
        $token = auth('api')->login($platformAdmin);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/enrollments", ['user_id' => $student->id])
            ->assertCreated();

        $this->assertDatabaseHas('enrollments', [
            'center_id' => $center->id,
            'course_id' => $course->id,
            'granted_by_user_id' => null,
        ]);
    }

    public function test_student_assignment_rejects_users_outside_the_center(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $other = User::factory()->create(['email_verified_at' => now()]);
        $course = Course::factory()->forCenter($center)->published()->create(['pricing_mode' => Course::PRICING_FREE]);
        $cohort = Cohort::factory()->forCourse($course)->openForEnrollment()->create();
        $token = auth('api')->login($admin);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/students", ['user_id' => $other->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');
    }

    public function test_any_active_center_member_can_become_a_student_when_enrolled(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $user = $this->member($center, 'center_admin');
        $course = Course::factory()->forCenter($center)->published()->create(['pricing_mode' => Course::PRICING_FREE]);
        $cohort = Cohort::factory()->forCourse($course)->openForEnrollment()->create();
        $token = auth('api')->login($admin);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/students", ['user_id' => $user->id])
            ->assertCreated();

        $this->assertTrue($user->hasRoleInCenter($center, 'student'));
        $this->assertDatabaseHas('student_profiles', ['center_id' => $center->id, 'user_id' => $user->id]);
    }

    public function test_legacy_enrollment_path_requires_center_admin_financial_authorization_for_paid_courses(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $student = $this->member($center, 'student');
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online', 'enrollment_mode' => 'individual', 'pricing_mode' => Course::PRICING_FIXED,
        ]);
        $token = auth('api')->login($admin);
        $url = "/api/centers/{$center->slug}/admin/courses/{$course->slug}/enrollments";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson($url, ['user_id' => $student->id])
            ->assertUnprocessable()->assertJsonValidationErrors('financial_confirmation');
        $this->assertDatabaseCount('enrollments', 0);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson($url, [
                'user_id' => $student->id,
                'financial_confirmed' => true,
                'financial_authorization_note' => 'Receipt 2026-0042',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('enrollments', [
            'center_id' => $center->id, 'course_id' => $course->id,
            'financial_confirmed_by_user_id' => $admin->id,
            'financial_authorization_note' => 'Receipt 2026-0042',
        ]);
    }

    public function test_capacity_reduction_and_cohort_closure_are_rejected_while_roster_is_active(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $firstStudent = $this->member($center, 'student');
        $secondStudent = $this->member($center, 'student');
        $course = Course::factory()->forCenter($center)->published()->create([
            'pricing_mode' => Course::PRICING_FREE, 'enrollment_mode' => 'cohort_based',
        ]);
        $cohort = Cohort::factory()->forCourse($course)->openForEnrollment()->create(['capacity' => 2]);
        $token = auth('api')->login($admin);
        $base = "/api/centers/{$center->slug}/admin";
        foreach ([$firstStudent, $secondStudent] as $student) {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson("{$base}/cohorts/{$cohort->id}/students", ['user_id' => $student->id])
                ->assertCreated();
        }

        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("{$base}/cohorts/{$cohort->id}", ['capacity' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('capacity');
        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("{$base}/cohorts/{$cohort->id}", ['status' => Cohort::STATUS_CANCELLED])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertDatabaseHas('cohorts', ['id' => $cohort->id, 'capacity' => 2, 'status' => Cohort::STATUS_OPEN]);
    }

    public function test_platform_admin_cannot_authorize_paid_enrollment_without_active_center_admin_membership(): void
    {
        $center = Center::factory()->create();
        $student = $this->member($center, 'student');
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online', 'enrollment_mode' => 'individual', 'pricing_mode' => Course::PRICING_FIXED,
        ]);
        $platformAdmin = User::factory()->create(['email_verified_at' => now()]);
        PlatformAdmin::query()->create(['user_id' => $platformAdmin->id]);
        $token = auth('api')->login($platformAdmin);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/enrollments", [
                'user_id' => $student->id,
                'financial_confirmed' => true,
                'financial_authorization_note' => 'Confirmed externally',
            ])
            ->assertUnprocessable()->assertJsonValidationErrors('financial_confirmation');
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_inactive_or_cancelled_cohort_enrollment_is_rejected(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $student = $this->member($center, 'student');
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'cohort_based',
            'pricing_mode' => Course::PRICING_FREE,
        ]);

        foreach ([Cohort::STATUS_DRAFT, Cohort::STATUS_CANCELLED, Cohort::STATUS_COMPLETED] as $status) {
            $cohort = Cohort::query()->create([
                'center_id' => $center->id,
                'course_id' => $course->id,
                'name' => "Group {$status}",
                'capacity' => 10,
                'status' => $status,
            ]);

            $this->withHeader('Authorization', 'Bearer ' . auth('api')->login($admin))
                ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/enrollments", [
                    'user_id' => $student->id,
                    'cohort_id' => $cohort->id,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('cohort_id');
        }

        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_student_transfer_between_cohorts_preserves_historical_enrollment_and_authorizations(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $student = $this->member($center, 'student');
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'cohort_based',
            'pricing_mode' => Course::PRICING_FIXED,
        ]);
        $cohortA = Cohort::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'name' => 'Morning Group',
            'capacity' => 5,
            'status' => Cohort::STATUS_OPEN,
        ]);
        $cohortB = Cohort::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'name' => 'Evening Group',
            'capacity' => 5,
            'status' => Cohort::STATUS_OPEN,
        ]);

        $token = auth('api')->login($admin);
        $created = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/enrollments", [
                'user_id' => $student->id,
                'cohort_id' => $cohortA->id,
                'financial_confirmed' => true,
                'financial_authorization_note' => 'Receipt TR-100',
            ])
            ->assertCreated()
            ->assertJsonPath('already_enrolled', false);

        $firstEnrollmentId = $created->json('enrollment.id');

        // Re-submitting same cohort is idempotent and reports already_enrolled: true
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/enrollments", [
                'user_id' => $student->id,
                'cohort_id' => $cohortA->id,
                'financial_confirmed' => true,
                'financial_authorization_note' => 'Receipt TR-100',
            ])
            ->assertCreated()
            ->assertJsonPath('already_enrolled', true);

        // Transfer to Cohort B
        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/centers/{$center->slug}/admin/enrollments/{$firstEnrollmentId}", [
                'status' => Enrollment::STATUS_ACTIVE,
                'cohort_id' => $cohortB->id,
            ])
            ->assertOk();

        $this->assertDatabaseHas('enrollments', [
            'id' => $firstEnrollmentId,
            'cohort_id' => $cohortA->id,
            'status' => Enrollment::STATUS_CANCELLED,
        ]);
        $oldEnrollment = Enrollment::query()->findOrFail($firstEnrollmentId);
        $this->assertNotNull($oldEnrollment->end_at);

        $this->assertDatabaseHas('enrollments', [
            'course_id' => $course->id,
            'cohort_id' => $cohortB->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'financial_authorization_note' => 'Receipt TR-100',
        ]);
    }

    public function test_enrollment_mode_cannot_change_when_enrollment_history_exists(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $student = $this->member($center, 'student');
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'individual',
            'pricing_mode' => Course::PRICING_FREE,
        ]);

        $token = auth('api')->login($admin);

        // Allowed before any enrollments exist
        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/settings", [
                'enrollment_mode' => 'cohort_based',
            ])
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/settings", [
                'enrollment_mode' => 'individual',
            ])
            ->assertOk();

        // Enroll a student, then cancel enrollment so historical record remains
        $enrolled = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/enrollments", [
                'user_id' => $student->id,
            ])
            ->assertCreated();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/centers/{$center->slug}/admin/enrollments/{$enrolled->json('enrollment.id')}", [
                'status' => Enrollment::STATUS_CANCELLED,
            ])
            ->assertOk();

        // Changing enrollment_mode is now blocked because enrollment history exists
        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/settings", [
                'enrollment_mode' => 'cohort_based',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('enrollment_mode');
    }

    public function test_assignments_index_exposes_center_timezone_and_cohort_dates_persist_in_utc(): void
    {
        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $admin = $this->member($center, 'center_admin');
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'cohort_based',
            'pricing_mode' => Course::PRICING_FREE,
        ]);
        $cohort = Cohort::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'name' => 'Timezone Group',
            'capacity' => 10,
            'status' => Cohort::STATUS_OPEN,
        ]);

        $token = auth('api')->login($admin);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}", [
                'starts_at' => '2026-12-10T09:30:00.000Z',
                'ends_at' => '2026-12-20T17:00:00.000Z',
            ])
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/centers/{$center->slug}/admin/training-assignments")
            ->assertOk()
            ->assertJsonPath('center.timezone', 'Africa/Casablanca')
            ->assertJsonPath('courses.0.cohorts.0.starts_at', '2026-12-10T09:30:00+00:00');
    }
}
