<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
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
        $course = Course::factory()->forCenter($center)->published()->create();
        $cohort = Cohort::factory()->forCourse($course)->inProgress()->create();
        $token = auth('api')->login($admin);

        $base = "/api/centers/{$center->slug}/admin";
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/training-assignments")
            ->assertOk()
            ->assertJsonPath('courses.0.cohorts.0.id', $cohort->id)
            ->assertJsonFragment(['id' => $student->id, 'roles' => ['student']]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/cohorts/{$cohort->id}/students", ['user_id' => $student->id])
            ->assertCreated()
            ->assertJsonPath('enrollment.status', Enrollment::STATUS_ACTIVE);

        $profile = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $student->id)->firstOrFail();
        $this->assertDatabaseHas('enrollments', [
            'center_id' => $center->id,
            'student_profile_id' => $profile->id,
            'cohort_id' => $cohort->id,
            'status' => Enrollment::STATUS_ACTIVE,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("{$base}/cohorts/{$cohort->id}/teacher", ['teacher_user_id' => $teacher->id])
            ->assertOk()
            ->assertJsonPath('teacher.id', $teacher->id);

        $this->assertDatabaseHas('cohorts', ['id' => $cohort->id, 'teacher_user_id' => $teacher->id]);
    }

    public function test_student_assignment_rejects_users_outside_the_center(): void
    {
        $center = Center::factory()->create();
        $admin = $this->member($center, 'center_admin');
        $other = User::factory()->create(['email_verified_at' => now()]);
        $course = Course::factory()->forCenter($center)->published()->create();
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
        $course = Course::factory()->forCenter($center)->published()->create();
        $cohort = Cohort::factory()->forCourse($course)->openForEnrollment()->create();
        $token = auth('api')->login($admin);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/students", ['user_id' => $user->id])
            ->assertCreated();

        $this->assertTrue($user->hasRoleInCenter($center, 'student'));
        $this->assertDatabaseHas('student_profiles', ['center_id' => $center->id, 'user_id' => $user->id]);
    }
}
