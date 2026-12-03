<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Language;
use App\Models\Level;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\CourseCertificateService;
use App\Services\Learning\LearningProgressionService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use Tests\TestCase;

class CourseFinalExamTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_admin_can_publish_a_course_owned_exam_and_student_can_start_resume_and_submit_it(): void
    {
        [$center, $course, $admin, $student, $profile] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);

        $this->withHeader('Authorization', "Bearer {$adminToken}")->putJson("{$base}/admin/courses/{$course->slug}/final-exam", $this->examPayload())
            ->assertCreated()->assertJsonPath('data.enabled', true)->assertJsonPath('data.status', 'draft');

        $exam = Exercise::query()->where('assessment_type', Exercise::TYPE_COURSE_FINAL)->where('course_final_exam_course_id', $course->id)->firstOrFail();
        $this->assertNull($exam->lesson_id);
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/courses/{$course->slug}/final-exam/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');

        $studentToken = $this->tokenFor($student);
        $learnBase = "{$base}/courses/{$course->slug}/learn";
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson("{$learnBase}/final-exam")
            ->assertOk()->assertJsonPath('data.status', 'available')->assertJsonPath('data.exam.id', $exam->id);

        $started = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learnBase}/final-exam/attempts")->assertCreated();
        $attemptId = (int) $started->json('data.id');
        $this->assertSame(ExerciseAttempt::STATUS_IN_PROGRESS, ExerciseAttempt::query()->findOrFail($attemptId)->status);

        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learnBase}/final-exam/attempts")->assertCreated()->assertJsonPath('data.id', $attemptId);
        $attempt = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId);
        $correctOptionId = (int) $attempt->answers->firstOrFail()->correct_option_id_snapshot;
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learnBase}/final-exam/attempts/current/submit", [
            'answers' => [['question_id' => $attempt->answers->first()->question_id, 'selected_option_id' => $correctOptionId]],
        ])->assertOk()->assertJsonPath('data.attempt.status', 'graded')->assertJsonPath('data.attempt.passed', true);
    }

    public function test_another_center_cannot_manage_a_course_final_exam(): void
    {
        [$center, $course, $admin] = $this->context();
        $otherCenter = Center::factory()->create();
        $membership = CenterUser::query()->create(['center_id' => $otherCenter->id, 'user_id' => $admin->id, 'status' => 'active']);
        $membership->roles()->attach(Role::query()->where('key', 'center_admin')->firstOrFail()->id);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->putJson("/api/centers/{$otherCenter->slug}/admin/courses/{$course->slug}/final-exam", $this->examPayload())
            ->assertNotFound();

        $this->assertDatabaseMissing('exercises', [
            'center_id' => $center->id,
            'course_final_exam_course_id' => $course->id,
        ]);
    }

    public function test_certificate_issue_is_idempotent_and_uses_immutable_identity_snapshots(): void
    {
        [$center, $course, , , $profile] = $this->context();
        $course->update(['certificate_enabled' => true, 'certificate_title' => 'Language Completion']);
        $studentName = $profile->user->name;
        $exam = Exercise::query()->create([
            'center_id' => $center->id, 'lesson_id' => null, 'assessment_type' => Exercise::TYPE_COURSE_FINAL,
            'course_final_exam_course_id' => $course->id, 'enabled' => true, 'title' => 'Final Exam',
            'max_attempts' => null, 'passing_score' => 70, 'total_points' => 1,
            'show_correct_answers_after_submission' => false, 'result_settings' => Exercise::defaultResultSettings(),
            'status' => Exercise::STATUS_PUBLISHED, 'published_at' => now(),
        ]);
        $attempt = ExerciseAttempt::query()->create([
            'center_id' => $center->id, 'exercise_id' => $exam->id, 'student_profile_id' => $profile->id,
            'attempt_number' => 1, 'status' => ExerciseAttempt::STATUS_GRADED, 'passing_score_snapshot' => 70,
            'max_attempts_snapshot' => null, 'show_correct_answers_after_submission_snapshot' => false,
            'result_settings_snapshot' => Exercise::defaultResultSettings(), 'score' => 1, 'max_score' => 1,
            'percentage' => 100, 'passed' => true, 'started_at' => now(), 'submitted_at' => now(), 'graded_at' => now(),
        ]);
        $progression = \Mockery::mock(LearningProgressionService::class);
        $progression->shouldReceive('courseCompletionRequirements')->twice()->andReturn(['eligible' => true, 'reasons' => []]);
        $this->app->instance(LearningProgressionService::class, $progression);

        $service = app(CourseCertificateService::class);
        $certificate = $service->issueForPassedFinalExam($course, $profile, $attempt);
        User::query()->whereKey($profile->user_id)->update(['name' => 'Changed Student Name']);
        Course::query()->whereKey($course->id)->update(['title' => 'Changed Course Title']);
        $retry = $service->issueForPassedFinalExam($course, $profile, $attempt);

        $this->assertNotNull($certificate);
        $this->assertSame($certificate->id, $retry?->id);
        $this->assertSame(1, $course->certificates()->count());
        $this->assertSame($studentName, $certificate->student_name_snapshot);
        $this->assertNotSame('Changed Course Title', $certificate->course_title_snapshot);
        $this->assertSame('Language Completion', $certificate->certificate_title_snapshot);
    }

    private function context(): array
    {
        $center = Center::factory()->create();
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $adminMembership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $admin->id, 'status' => 'active']);
        $adminMembership->roles()->attach(Role::query()->where('key', 'center_admin')->firstOrFail()->id);
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $course = Course::factory()->forCenter($center)->published()->create([
            'language_id' => $language->id, 'level_id' => $level->id, 'enrollment_mode' => 'individual',
        ]);
        CourseModule::factory()->forCourse($course)->published()->create();

        $student = User::factory()->create(['email_verified_at' => now()]);
        $studentMembership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $student->id, 'status' => 'active']);
        $studentMembership->roles()->attach(Role::query()->where('key', 'student')->firstOrFail()->id);
        $profile = StudentProfile::factory()->forMembership($studentMembership)->create();
        Enrollment::factory()->forStudentProfile($profile)->forCourse($course)->create(['start_at' => now()->subDay()]);

        return [$center, $course, $admin, $student, $profile];
    }

    private function tokenFor(User $user): string
    {
        /** @var JWTGuard $guard */
        $guard = auth('api');

        return $guard->login($user);
    }

    private function examPayload(): array
    {
        return [
            'enabled' => true,
            'title' => 'Course Final Exam',
            'instructions' => 'Complete the final assessment.',
            'passing_score' => 70,
            'max_attempts' => 2,
            'questions' => [[
                'prompt' => 'Choose the correct answer.',
                'question_type' => 'single_choice',
                'points' => 1,
                'options' => [
                    ['option_text' => 'Correct', 'is_correct' => true],
                    ['option_text' => 'Incorrect', 'is_correct' => false],
                ],
            ]],
        ];
    }
}
