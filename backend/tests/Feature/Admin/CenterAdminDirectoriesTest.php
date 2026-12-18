<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Language;
use App\Models\Level;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CenterAdminDirectoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_center_admin_can_open_center_wide_enrollment_and_certificate_directories(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/enrollments?active_at=1"))
            ->assertOk()
            ->assertJsonPath('center.slug', $center->slug)
            ->assertJsonPath('enrollments.total', 0)
            ->assertJsonCount(0, 'enrollments.data');

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/certificates?status=issued"))
            ->assertOk()
            ->assertJsonPath('center.slug', $center->slug)
            ->assertJsonPath('certificates.total', 0)
            ->assertJsonCount(0, 'certificates.data');
    }

    public function test_non_admin_center_member_cannot_open_center_wide_directories(): void
    {
        [$center, $teacher] = $this->createCenterWithRole('teacher');

        $this->getJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/enrollments"))
            ->assertForbidden();

        $this->getJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/certificates"))
            ->assertForbidden();
    }

    public function test_student_profile_returns_center_scoped_progress_exam_attempts_and_certificates(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [$otherCenter] = $this->createCenterWithRole('center_admin');

        $studentUser = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $studentUser->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', 'student')->firstOrFail()->id);

        $profile = StudentProfile::factory()->create([
            'center_id' => $center->id,
            'user_id' => $studentUser->id,
        ]);
        $language = Language::factory()->create(['center_id' => $center->id]);
        $level = Level::factory()->create(['center_id' => $center->id]);
        $course = Course::factory()->forCenter($center)->withLanguage($language)->withLevel($level)->create([
            'status' => 'published',
            'published_at' => now()->subDay(),
        ]);

        Enrollment::factory()->forCenter($center)->forCourse($course)->forStudentProfile($profile)->create([
            'status' => Enrollment::STATUS_ACTIVE,
            'start_at' => now()->subDay(),
        ]);

        $certificate = Certificate::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'student_profile_id' => $profile->id,
            'user_id' => $studentUser->id,
            'certificate_number' => 'CERT-PROFILE-1',
            'verification_token' => 'secret-token-profile-1',
            'student_name_snapshot' => $studentUser->name,
            'course_title_snapshot' => $course->title,
            'center_name_snapshot' => $center->name,
            'certificate_title_snapshot' => 'Certificate of Completion',
            'status' => Certificate::STATUS_ISSUED,
            'issued_at' => now(),
        ]);

        $otherProfile = StudentProfile::factory()->create([
            'center_id' => $otherCenter->id,
            'user_id' => $studentUser->id,
        ]);
        $otherLanguage = Language::factory()->create(['center_id' => $otherCenter->id]);
        $otherLevel = Level::factory()->create(['center_id' => $otherCenter->id]);
        $otherCourse = Course::factory()->forCenter($otherCenter)->withLanguage($otherLanguage)->withLevel($otherLevel)->create();
        Certificate::query()->create([
            'center_id' => $otherCenter->id,
            'course_id' => $otherCourse->id,
            'student_profile_id' => $otherProfile->id,
            'user_id' => $studentUser->id,
            'certificate_number' => 'CERT-OTHER-CENTER-1',
            'verification_token' => 'secret-token-other-1',
            'student_name_snapshot' => $studentUser->name,
            'course_title_snapshot' => $otherCourse->title,
            'center_name_snapshot' => $otherCenter->name,
            'certificate_title_snapshot' => 'Certificate of Completion',
            'status' => Certificate::STATUS_ISSUED,
            'issued_at' => now(),
        ]);

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile->id}"))
            ->assertOk()
            ->assertJsonPath('student.id', $profile->id)
            ->assertJsonCount(1, 'student.course_progress')
            ->assertJsonPath('student.course_progress.0.course_id', $course->id)
            ->assertJsonCount(0, 'student.exam_attempts')
            ->assertJsonCount(1, 'student.certificates')
            ->assertJsonPath('student.certificates.0.id', $certificate->id)
            ->assertJsonPath('student.certificates.0.certificate_number', 'CERT-PROFILE-1');

        $this->assertArrayNotHasKey('verification_token', $response->json('student.certificates.0'));
    }

    /** @return array{Center, User} */
    private function createCenterWithRole(string $roleKey): array
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', $roleKey)->firstOrFail()->id);

        return [$center, $user];
    }

    private function asUser(User $user, string $url): string
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");

        return $url;
    }
}
