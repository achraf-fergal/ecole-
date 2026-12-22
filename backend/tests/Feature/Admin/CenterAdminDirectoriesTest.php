<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Language;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\LessonProgress;
use App\Models\LessonRevision;
use App\Models\LessonRevisionStep;
use App\Models\LessonStepProgress;
use App\Models\Level;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

    public function test_student_directory_filters_enrollment_and_recent_lesson_or_step_activity_by_center(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'UTC'));

        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [$otherCenter] = $this->createCenterWithRole('center_admin');
        $course = Course::factory()->forCenter($center)->create();
        $module = CourseModule::factory()->forCourse($course)->create();
        $lesson = Lesson::factory()->forModule($module)->create();
        $revision = LessonRevision::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'version_number' => 1,
            'status' => LessonRevision::STATUS_PUBLISHED,
            'title' => $lesson->title,
            'content_locale' => 'en',
            'published_at' => now(),
        ]);
        $block = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $revision->id,
            'block_type' => LessonBlock::TYPE_TEXT,
            'sort_order' => 0,
            'content_json' => ['type' => 'doc', 'content' => []],
        ]);
        $step = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $revision->id,
            'lesson_block_id' => $block->id,
            'step_type' => 'text',
            'sort_order' => 0,
            'is_required' => true,
        ]);

        $recentLessonStudent = $this->createEnrolledDirectoryStudent($center, $course);
        $recentStepStudent = $this->createEnrolledDirectoryStudent($center, $course);
        $oldActivityStudent = $this->createEnrolledDirectoryStudent($center, $course);
        $noActivityStudent = $this->createEnrolledDirectoryStudent($center, $course);
        $inactiveEnrollmentStudent = $this->createEnrolledDirectoryStudent(
            $center,
            $course,
            Enrollment::STATUS_CANCELLED
        );
        $otherCenterStudent = $this->createEnrolledDirectoryStudent(
            $otherCenter,
            Course::factory()->forCenter($otherCenter)->create()
        );

        LessonProgress::query()->create([
            'center_id' => $center->id,
            'student_profile_id' => $recentLessonStudent->id,
            'lesson_id' => $lesson->id,
            'last_accessed_at' => now()->subDays(2),
        ]);
        LessonStepProgress::query()->create([
            'center_id' => $center->id,
            'student_profile_id' => $recentStepStudent->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $revision->id,
            'lesson_revision_step_id' => $step->id,
            'last_accessed_at' => now()->subDays(2),
        ]);
        LessonProgress::query()->create([
            'center_id' => $center->id,
            'student_profile_id' => $oldActivityStudent->id,
            'lesson_id' => $lesson->id,
            'last_accessed_at' => now()->subDays(20),
        ]);

        $enrolledResponse = $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/students?enrolled=1"
        ))->assertOk();

        $this->assertEqualsCanonicalizing(
            [
                $recentLessonStudent->id,
                $recentStepStudent->id,
                $oldActivityStudent->id,
                $noActivityStudent->id,
            ],
            $enrolledResponse->json('students.data.*.id')
        );

        $inactiveResponse = $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/students?enrolled=1&inactive_days=14"
        ))->assertOk();

        $this->assertEqualsCanonicalizing(
            [$oldActivityStudent->id, $noActivityStudent->id],
            $inactiveResponse->json('students.data.*.id')
        );
        $this->assertNotContains($inactiveEnrollmentStudent->id, $inactiveResponse->json('students.data.*.id'));
        $this->assertNotContains($otherCenterStudent->id, $inactiveResponse->json('students.data.*.id'));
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
        $module = CourseModule::factory()->forCourse($course)->create();
        $lesson = Lesson::factory()->forModule($module)->create();
        $exercise = Exercise::factory()->forLesson($lesson)->published()->create([
            'title' => 'Placement review',
        ]);

        Enrollment::factory()->forCenter($center)->forCourse($course)->forStudentProfile($profile)->create([
            'status' => Enrollment::STATUS_ACTIVE,
            'start_at' => now()->subDay(),
        ]);
        ExerciseAttempt::query()->create([
            'center_id' => $center->id,
            'exercise_id' => $exercise->id,
            'student_profile_id' => $profile->id,
            'attempt_number' => 1,
            'status' => ExerciseAttempt::STATUS_GRADED,
            'passing_score_snapshot' => 70,
            'score' => 8,
            'max_score' => 10,
            'percentage' => 80,
            'passed' => true,
            'started_at' => now()->subHour(),
            'submitted_at' => now()->subMinutes(30),
            'graded_at' => now()->subMinutes(20),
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
        $otherModule = CourseModule::factory()->forCourse($otherCourse)->create();
        $otherLesson = Lesson::factory()->forModule($otherModule)->create();
        $otherExercise = Exercise::factory()->forLesson($otherLesson)->published()->create();
        ExerciseAttempt::query()->create([
            'center_id' => $otherCenter->id,
            'exercise_id' => $otherExercise->id,
            'student_profile_id' => $otherProfile->id,
            'attempt_number' => 1,
            'status' => ExerciseAttempt::STATUS_GRADED,
            'passing_score_snapshot' => 70,
            'started_at' => now()->subHour(),
        ]);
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
            ->assertJsonCount(1, 'student.exam_attempts')
            ->assertJsonPath('student.exam_attempts.0.exercise_title', 'Placement review')
            ->assertJsonPath('student.exam_attempts.0.exercise_kind', Exercise::TYPE_LESSON)
            ->assertJsonPath('student.exam_attempts.0.course_id', $course->id)
            ->assertJsonPath('student.exam_attempts.0.course_title', $course->title)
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

    private function createEnrolledDirectoryStudent(
        Center $center,
        Course $course,
        string $enrollmentStatus = Enrollment::STATUS_ACTIVE
    ): StudentProfile {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', 'student')->firstOrFail()->id);
        $profile = StudentProfile::factory()->create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => StudentProfile::STATUS_ACTIVE,
        ]);

        Enrollment::factory()
            ->forStudentProfile($profile)
            ->forCourse($course)
            ->create([
                'status' => $enrollmentStatus,
                'start_at' => now()->subDay(),
            ]);

        return $profile;
    }
}
