<?php

namespace Tests\Feature\Learning;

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
use App\Services\Learning\CourseCertificateService;
use App\Services\Learning\LearningProgressionService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CourseFinalExamPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_course_without_final_exam_completes_and_issues_completion_certificate(): void
    {
        [$center, $admin, $studentUser, $profile, $course] = $this->createEnrolledCourseWithCompletedCurriculum([
            'final_exam_policy' => Course::FINAL_EXAM_NONE,
            'certificate_enabled' => true,
        ]);

        $progression = app(LearningProgressionService::class);
        $status = $progression->courseCompletionStatus($course, $profile);

        $this->assertTrue($status['eligible']);
        $this->assertSame('none', $status['final_exam_policy']);
        $this->assertFalse($status['final_exam_required']);

        $certificate = app(CourseCertificateService::class)->issueForCourseCompletion($course, $profile);
        $this->assertNotNull($certificate);
        $this->assertNull($certificate->final_exam_attempt_id);
        $this->assertSame(Certificate::STATUS_ISSUED, $certificate->status);

        // Idempotent reuse of valid completion certificate
        $reused = app(CourseCertificateService::class)->issueForCourseCompletion($course, $profile);
        $this->assertSame($certificate->id, $reused?->id);
    }

    public function test_optional_final_exam_does_not_block_completion_or_certificate(): void
    {
        [$center, $admin, $studentUser, $profile, $course] = $this->createEnrolledCourseWithCompletedCurriculum([
            'final_exam_policy' => Course::FINAL_EXAM_OPTIONAL,
            'certificate_enabled' => true,
        ]);

        // Create an enabled, published final exam that the student has NOT taken
        $this->createFinalExam($center, $admin, $course, enabled: true, published: true);

        $status = app(LearningProgressionService::class)->courseCompletionStatus($course, $profile);
        $this->assertTrue($status['eligible']);
        $this->assertSame('optional', $status['final_exam_policy']);
        $this->assertFalse($status['final_exam_required']);
        $this->assertFalse($status['final_exam_passed']);

        $certificate = app(CourseCertificateService::class)->issueForCourseCompletion($course, $profile);
        $this->assertNotNull($certificate);
        $this->assertNull($certificate->final_exam_attempt_id);
    }

    public function test_required_final_exam_blocks_completion_and_fails_closed_when_unavailable_or_unpassed(): void
    {
        [$center, $admin, $studentUser, $profile, $course] = $this->createEnrolledCourseWithCompletedCurriculum([
            'final_exam_policy' => Course::FINAL_EXAM_REQUIRED,
            'certificate_enabled' => true,
        ]);

        $progression = app(LearningProgressionService::class);
        $certificates = app(CourseCertificateService::class);

        // 1. No exam configured yet -> fail closed
        $missingStatus = $progression->courseCompletionStatus($course, $profile);
        $this->assertFalse($missingStatus['eligible']);
        $this->assertTrue($missingStatus['final_exam_required']);
        $this->assertNull($certificates->issueForCourseCompletion($course, $profile));

        // 2. Exam configured & published, but disabled -> fail closed
        $exam = $this->createFinalExam($center, $admin, $course, enabled: false, published: true);
        $disabledStatus = $progression->courseCompletionStatus($course, $profile);
        $this->assertFalse($disabledStatus['eligible']);
        $this->assertNull($certificates->issueForCourseCompletion($course, $profile));

        // 3. Exam enabled & published, not yet passed -> blocked
        $exam->update(['enabled' => true]);
        $unpassedStatus = $progression->courseCompletionStatus($course, $profile);
        $this->assertFalse($unpassedStatus['eligible']);
        $this->assertFalse($unpassedStatus['final_exam_passed']);
        $this->assertNull($certificates->issueForCourseCompletion($course, $profile));

        // 4. Student passes the published revision -> eligible and certificate issued
        $attempt = ExerciseAttempt::create([
            'center_id' => $center->id,
            'exercise_id' => $exam->id,
            'course_final_exam_revision_id' => $exam->published_final_exam_revision_id,
            'student_profile_id' => $profile->id,
            'attempt_number' => 1,
            'status' => ExerciseAttempt::STATUS_GRADED,
            'passing_score_snapshot' => 70,
            'max_attempts_snapshot' => 3,
            'score' => 90,
            'max_score' => 100,
            'percentage' => 90,
            'passed' => true,
            'started_at' => now()->subMinutes(10),
            'submitted_at' => now()->subMinutes(5),
            'graded_at' => now()->subMinutes(5),
        ]);

        $passedStatus = $progression->courseCompletionStatus($course, $profile);
        $this->assertTrue($passedStatus['eligible']);
        $this->assertTrue($passedStatus['final_exam_passed']);

        $certificate = $certificates->issueForCourseCompletion($course, $profile);
        $this->assertNotNull($certificate);
        $this->assertSame($attempt->id, $certificate->final_exam_attempt_id);

        // 5. Unpublishing or disabling the exam later does NOT corrupt existing attempts
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses/{$course->slug}/final-exam/unpublish"))
            ->assertOk();
        $this->assertDatabaseHas('exercise_attempts', [
            'id' => $attempt->id,
            'status' => ExerciseAttempt::STATUS_GRADED,
            'passed' => true,
        ]);
    }

    /** @return array{Center, User, User, StudentProfile, Course} */
    private function createEnrolledCourseWithCompletedCurriculum(array $courseOverrides = []): array
    {
        $center = Center::factory()->create(['status' => 'active']);
        $admin = User::factory()->create(['email_verified_at' => now(), 'status' => User::STATUS_ACTIVE]);
        $adminMembership = CenterUser::create(['center_id' => $center->id, 'user_id' => $admin->id, 'status' => 'active']);
        $adminMembership->roles()->attach(Role::where('key', 'center_admin')->firstOrFail()->id);

        $studentUser = User::factory()->create(['email_verified_at' => now(), 'status' => User::STATUS_ACTIVE]);
        $studentMembership = CenterUser::create(['center_id' => $center->id, 'user_id' => $studentUser->id, 'status' => 'active']);
        $studentMembership->roles()->attach(Role::where('key', 'student')->firstOrFail()->id);
        $profile = StudentProfile::create([
            'center_id' => $center->id,
            'user_id' => $studentUser->id,
            'student_code' => 'STU-' . Str::upper(Str::random(6)),
            'status' => StudentProfile::STATUS_ACTIVE,
        ]);

        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $course = Course::factory()->create(array_merge([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => $center->default_locale,
            'enrollment_mode' => 'individual',
            'status' => 'published',
            'published_at' => now()->subDays(5),
        ], $courseOverrides));

        Enrollment::create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'student_profile_id' => $profile->id,
            'user_id' => $studentUser->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'start_at' => now()->subDays(2),
            'enrolled_at' => now()->subDays(2),
            'granted_by_user_id' => $admin->id,
        ]);

        $module = CourseModule::create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'title' => 'Module 1',
            'status' => 'published',
            'published_at' => now()->subDays(4),
            'sort_order' => 1,
        ]);
        $lesson = Lesson::create([
            'center_id' => $center->id,
            'course_module_id' => $module->id,
            'title' => 'Lesson 1',
            'content_type' => 'text',
            'content_locale' => $center->default_locale,
            'status' => Lesson::STATUS_PUBLISHED,
            'published_at' => now()->subDays(4),
            'sort_order' => 1,
        ]);
        $revision = LessonRevision::create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'version_number' => 1,
            'status' => LessonRevision::STATUS_PUBLISHED,
            'title' => 'Lesson 1 v1',
            'content_locale' => $center->default_locale,
            'published_at' => now()->subDays(3),
        ]);
        $lesson->forceFill(['published_revision_id' => $revision->id])->save();

        $block = LessonBlock::create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $revision->id,
            'block_type' => LessonBlock::TYPE_TEXT,
            'sort_order' => 1,
        ]);
        $step = LessonRevisionStep::create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $revision->id,
            'lesson_block_id' => $block->id,
            'step_type' => 'text',
            'node_index' => 0,
            'sort_order' => 1,
            'is_required' => true,
        ]);
        LessonStepProgress::create([
            'center_id' => $center->id,
            'student_profile_id' => $profile->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $revision->id,
            'lesson_revision_step_id' => $step->id,
            'status' => LessonStepProgress::STATUS_COMPLETED,
            'completion_source' => 'text_viewed',
            'completed_at' => now()->subDay(),
            'last_accessed_at' => now()->subDay(),
        ]);
        LessonProgress::create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'student_profile_id' => $profile->id,
            'user_id' => $studentUser->id,
            'status' => LessonProgress::STATUS_COMPLETED,
            'completed_at' => now()->subDay(),
            'last_accessed_at' => now()->subDay(),
        ]);

        return [$center, $admin, $studentUser, $profile, $course];
    }

    private function createFinalExam(Center $center, User $admin, Course $course, bool $enabled, bool $published): Exercise
    {
        $this->putJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses/{$course->slug}/final-exam"), [
            'enabled' => $enabled,
            'final_exam_policy' => $course->final_exam_policy,
            'title' => 'Final Course Assessment',
            'passing_score' => 70,
            'max_attempts' => 3,
            'questions' => [[
                'prompt' => 'Select the correct option.',
                'question_type' => 'single_choice',
                'points' => 10,
                'options' => [
                    ['option_text' => 'Correct', 'is_correct' => true, 'sort_order' => 0],
                    ['option_text' => 'Wrong', 'is_correct' => false, 'sort_order' => 1],
                ],
            ]],
        ])->assertCreated();

        if ($published) {
            $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses/{$course->slug}/final-exam/publish"))
                ->assertOk();
        }

        return Exercise::query()
            ->where('center_id', $center->id)
            ->where('course_final_exam_course_id', $course->id)
            ->where('assessment_type', Exercise::TYPE_COURSE_FINAL)
            ->firstOrFail();
    }

    private function asUser(User $user, string $url): string
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");

        return $url;
    }
}
