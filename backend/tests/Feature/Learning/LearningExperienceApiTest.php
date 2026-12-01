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

class LearningExperienceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function member(Center $center, string $role): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::query()->where('key', $role)->value('id'));

        return [$user, $membership];
    }

    public function test_my_learning_returns_only_active_enrollments_for_the_students_centers(): void
    {
        $center = Center::factory()->create();
        [$student, $membership] = $this->member($center, 'student');
        $profile = StudentProfile::factory()->forMembership($membership)->create();
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'individual',
        ]);
        $suspended = Course::factory()->forCenter($center)->withLanguage($course->language)->withLevel($course->level)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'individual',
        ]);
        Enrollment::factory()->forStudentProfile($profile)->forCourse($course)->create(['start_at' => now()->subDay()]);
        Enrollment::factory()->forStudentProfile($profile)->forCourse($suspended)->suspended()->create(['start_at' => now()->subDay()]);

        $this->withHeader('Authorization', 'Bearer '.auth('api')->login($student))
            ->getJson('/api/my-learning')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.center.slug', $center->slug)
            ->assertJsonPath('data.0.course.id', $course->id)
            ->assertJsonMissing(['id' => $suspended->id]);
    }

    public function test_teacher_can_read_only_a_course_assigned_directly_or_through_a_valid_cohort(): void
    {
        $center = Center::factory()->create();
        [$teacher, $membership] = $this->member($center, 'teacher');
        $assigned = Course::factory()->forCenter($center)->published()->create();
        $byCohort = Course::factory()->forCenter($center)->withLanguage($assigned->language)->withLevel($assigned->level)->published()->create();
        $unassigned = Course::factory()->forCenter($center)->withLanguage($assigned->language)->withLevel($assigned->level)->published()->create();
        $assigned->teachers()->attach($teacher->id, ['center_id' => $center->id]);
        Cohort::factory()->forCourse($byCohort)->taughtBy($membership)->inProgress()->create();
        $token = auth('api')->login($teacher);
        $base = "/api/centers/{$center->slug}/teacher";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/courses")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/courses/{$assigned->slug}/overview")
            ->assertOk()
            ->assertJsonPath('data.access_mode', 'teacher');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/courses/{$unassigned->slug}/overview")
            ->assertForbidden();
    }

    public function test_teacher_cohorts_endpoint_returns_only_their_assigned_valid_cohorts(): void
    {
        $center = Center::factory()->create();
        [$teacher, $membership] = $this->member($center, 'teacher');
        $course = Course::factory()->forCenter($center)->published()->create();
        Cohort::factory()->forCourse($course)->taughtBy($membership)->openForEnrollment()->create();
        Cohort::factory()->forCourse($course)->create();
        $token = auth('api')->login($teacher);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/centers/{$center->slug}/teacher/cohorts")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
