<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseFinalExamRevision;
use App\Models\CourseModule;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Language;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\LessonRevision;
use App\Models\LessonRevisionStep;
use App\Models\LessonStepProgress;
use App\Models\Level;
use App\Models\PlatformAdmin;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\AdminExerciseService;
use App\Services\Learning\CourseCertificatePdfService;
use App\Services\Learning\CourseCertificateService;
use App\Services\Learning\LearningProgressionService;
use App\Services\Learning\TeachingAssignmentService;
use chillerlan\QRCode\Common\GDLuminanceSource;
use chillerlan\QRCode\Decoder\Decoder;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Database\Seeders\RoleSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use setasign\Fpdi\PdfParser\StreamReader;
use Symfony\Component\HttpKernel\Exception\HttpException;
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
            ->assertOk()->assertJsonPath('data.status', 'available')->assertJsonPath('data.exam.id', $exam->id)
            ->assertJsonPath('data.availability.enabled', true)->assertJsonPath('data.availability.published', true);

        $started = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learnBase}/final-exam/attempts")->assertCreated();
        $attemptId = (int) $started->json('data.id');
        $this->assertSame(ExerciseAttempt::STATUS_IN_PROGRESS, ExerciseAttempt::query()->findOrFail($attemptId)->status);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$learnBase}/final-exam/attempts/{$attemptId}/status")
            ->assertOk()->assertJsonPath('data.id', $attemptId)->assertJsonPath('data.status', ExerciseAttempt::STATUS_IN_PROGRESS);

        $otherStudent = User::factory()->create(['email_verified_at' => now()]);
        $otherMembership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $otherStudent->id, 'status' => 'active']);
        $otherMembership->roles()->attach(Role::query()->where('key', 'student')->firstOrFail()->id);
        $otherProfile = StudentProfile::factory()->forMembership($otherMembership)->create();
        Enrollment::factory()->forStudentProfile($otherProfile)->forCourse($course)->create(['start_at' => now()->subDay()]);
        $ownedAnswer = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId)->answers->firstOrFail();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherStudent))
            ->patchJson("{$learnBase}/final-exam/attempts/current", [
                'attempt_id' => $attemptId,
                'answers' => [[
                    'question_id' => $ownedAnswer->question_id,
                    'selected_option_id' => $ownedAnswer->correct_option_id_snapshot,
                ]],
            ])
            ->assertNotFound();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherStudent))
            ->getJson("{$learnBase}/final-exam/attempts/{$attemptId}/status")
            ->assertNotFound();

        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learnBase}/final-exam/attempts")->assertCreated()->assertJsonPath('data.id', $attemptId);
        $attempt = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId);
        $correctOptionId = (int) $attempt->answers->firstOrFail()->correct_option_id_snapshot;
        $questionId = (int) $attempt->answers->firstOrFail()->question_id;
        $answerPayload = [['question_id' => $questionId, 'selected_option_id' => $correctOptionId]];
        $this->withHeader('Authorization', "Bearer {$studentToken}")->patchJson("{$learnBase}/final-exam/attempts/current", [
            'attempt_id' => $attemptId, 'answers' => $answerPayload,
        ])->assertOk();
        $this->assertSame($correctOptionId, (int) $attempt->answers->first()->fresh()->selected_option_id);
        $resumed = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learnBase}/final-exam/attempts")->assertCreated();
        $this->assertSame($attemptId, (int) $resumed->json('data.id'));
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learnBase}/final-exam/attempts/current/submit", [
            'attempt_id' => $attemptId, 'answers' => $answerPayload,
        ])->assertOk()->assertJsonPath('data.attempt.status', 'graded')->assertJsonPath('data.attempt.passed', true);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learnBase}/final-exam/attempts/current/submit", [
            'attempt_id' => $attemptId, 'answers' => $answerPayload,
        ])->assertOk()->assertJsonPath('data.attempt.id', $attemptId);
        $wrongOptionId = collect($attempt->answers->first()->options_snapshot)
            ->first(fn (array $option): bool => (int) $option['id'] !== $correctOptionId)['id'];
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learnBase}/final-exam/attempts/current/submit", [
            'attempt_id' => $attemptId,
            'answers' => [['question_id' => $questionId, 'selected_option_id' => $wrongOptionId]],
        ])->assertStatus(409);
    }

    public function test_published_exam_versions_keep_attempts_and_attempt_allowances_separate(): void
    {
        [$center, $course, $admin, $student, $profile] = $this->context();
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);
        $base = "/api/centers/{$center->slug}";
        $learn = "{$base}/courses/{$course->slug}/learn/final-exam";

        $this->withHeader('Authorization', "Bearer {$adminToken}")->putJson("{$base}/admin/courses/{$course->slug}/final-exam", $this->examPayload())
            ->assertCreated()->assertJsonPath('data.draft_version', 1);
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/courses/{$course->slug}/final-exam/publish")
            ->assertOk()->assertJsonPath('data.published_version', 1);
        $revisionOneId = Exercise::query()->where('course_final_exam_course_id', $course->id)->value('published_final_exam_revision_id');

        $started = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")->assertCreated();
        $attemptOne = ExerciseAttempt::query()->with('answers')->findOrFail($started->json('data.id'));
        $questionOne = $attemptOne->answers->firstOrFail();
        $oldPrompt = $questionOne->prompt_snapshot;
        $oldFingerprintPayload = [['question_id' => $questionOne->question_id, 'selected_option_id' => $questionOne->correct_option_id_snapshot]];
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts/current/submit", [
            'attempt_id' => $attemptOne->id, 'answers' => $oldFingerprintPayload,
        ])->assertOk()->assertJsonPath('data.attempt.passed', true);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson($learn)
            ->assertOk()->assertJsonPath('data.status', 'passed')->assertJsonPath('data.published_revision_id', $revisionOneId);
        $activeRevisionOne = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")
            ->assertOk()->json('data');
        $this->assertSame($attemptOne->id, $activeRevisionOne['id']);
        $this->assertSame(1, ExerciseAttempt::query()->where('student_profile_id', $attemptOne->student_profile_id)
            ->where('course_final_exam_revision_id', $revisionOneId)->count());
        $this->assertSame($revisionOneId, $activeRevisionOne['course_final_exam_revision_id']);

        $versionTwo = $this->examPayload();
        $versionTwo['title'] = 'Updated Final Exam';
        $versionTwo['questions'][0]['prompt'] = 'Choose the updated answer.';
        $versionTwo['max_attempts'] = 1;
        $versionTwo['enabled'] = false;
        $this->withHeader('Authorization', "Bearer {$adminToken}")->putJson("{$base}/admin/courses/{$course->slug}/final-exam", $versionTwo)
            ->assertCreated()->assertJsonPath('data.enabled', true)->assertJsonPath('data.published_version', 1)->assertJsonPath('data.draft_version', 2);
        $this->assertSame($oldPrompt, $attemptOne->fresh('answers')->answers->first()->prompt_snapshot);
        $revisionOne = CourseFinalExamRevision::query()->findOrFail($revisionOneId);
        $this->assertSame('Course Final Exam', $revisionOne->title);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson($learn)
            ->assertOk()->assertJsonPath('data.exam.version_number', 1)
            ->assertJsonPath('data.published_revision_id', $revisionOneId)
            ->assertJsonPath('data.status', 'passed');

        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/courses/{$course->slug}/final-exam/publish")
            ->assertOk()->assertJsonPath('data.published_version', 2);
        $revisionTwoId = Exercise::query()->where('course_final_exam_course_id', $course->id)->value('published_final_exam_revision_id');
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson($learn)
            ->assertOk()->assertJsonPath('data.status', 'available')->assertJsonPath('data.attempts_remaining', 1)
            ->assertJsonPath('data.active_attempt', null)
            ->assertJsonPath('data.latest_attempt.course_final_exam_revision_id', $revisionOneId);

        $startedTwo = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")->assertCreated();
        $attemptTwoId = (int) $startedTwo->json('data.id');
        $this->assertSame($revisionTwoId, ExerciseAttempt::query()->findOrFail($attemptTwoId)->course_final_exam_revision_id);
        $this->assertSame($revisionOneId, $attemptOne->fresh()->course_final_exam_revision_id);

        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/courses/{$course->slug}/final-exam/unpublish")
            ->assertOk()->assertJsonPath('data.status', 'draft');
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson($learn)
            ->assertOk()->assertJsonPath('data.availability.published', false)
            ->assertJsonPath('data.active_attempt.id', $attemptTwoId);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")
            ->assertCreated()->assertJsonPath('data.id', $attemptTwoId);
        $attemptTwo = ExerciseAttempt::query()->with('answers')->findOrFail($attemptTwoId);
        $attemptTwoAnswer = $attemptTwo->answers->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts/current/submit", [
            'attempt_id' => $attemptTwoId,
            'answers' => [['question_id' => $attemptTwoAnswer->question_id, 'selected_option_id' => $attemptTwoAnswer->correct_option_id_snapshot]],
        ])->assertOk()->assertJsonPath('data.attempt.status', ExerciseAttempt::STATUS_GRADED)
            ->assertJsonPath('data.attempt.course_final_exam_revision_id', $revisionTwoId);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")->assertNotFound();
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/courses/{$course->slug}/final-exam/publish")
            ->assertOk()->assertJsonPath('data.published_version', 2);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")
            ->assertOk()->assertJsonPath('data.id', $attemptTwoId)->assertJsonPath('data.status', ExerciseAttempt::STATUS_GRADED);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson("{$learn}/attempts/history")
            ->assertOk()->assertJsonPath('data.0.course_final_exam_revision_id', $revisionTwoId)
            ->assertJsonPath('data.1.course_final_exam_revision_id', $revisionOneId);
    }

    public function test_active_attempt_keeps_its_revision_snapshot_across_disable_publish_and_unpublish(): void
    {
        [$center, $course, $admin, $student] = $this->context();
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);
        $base = "/api/centers/{$center->slug}";
        $adminExam = "{$base}/admin/courses/{$course->slug}/final-exam";
        $learn = "{$base}/courses/{$course->slug}/learn/final-exam";
        $payload = $this->examPayload();
        $payload['max_attempts'] = 1;

        $this->withHeader('Authorization', "Bearer {$adminToken}")->putJson($adminExam, $payload)->assertCreated();
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$adminExam}/publish")->assertOk();
        $revisionOneId = Exercise::query()->where('course_final_exam_course_id', $course->id)->value('published_final_exam_revision_id');

        $startedOne = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")->assertCreated();
        $attemptOne = ExerciseAttempt::query()->with('answers')->findOrFail($startedOne->json('data.id'));
        $answerOne = $attemptOne->answers->firstOrFail();
        $answerPayloadOne = [[
            'question_id' => $answerOne->question_id,
            'selected_option_id' => $answerOne->correct_option_id_snapshot,
        ]];
        $oldPrompt = $answerOne->prompt_snapshot;
        $oldOptions = $answerOne->options_snapshot;

        $this->withHeader('Authorization', "Bearer {$studentToken}")->patchJson("{$learn}/attempts/current", [
            'attempt_id' => $attemptOne->id,
            'answers' => $answerPayloadOne,
        ])->assertOk();

        $this->withHeader('Authorization', "Bearer {$adminToken}")->patchJson("{$adminExam}/availability", ['enabled' => false])
            ->assertOk()->assertJsonPath('data.enabled', false);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson($learn)
            ->assertOk()->assertJsonPath('data.availability.enabled', false)
            ->assertJsonPath('data.active_attempt.id', $attemptOne->id)
            ->assertJsonPath('data.active_attempt.course_final_exam_revision_id', $revisionOneId);

        $payload['title'] = 'Published version two';
        $payload['questions'][0]['prompt'] = 'Question from version two.';
        $this->withHeader('Authorization', "Bearer {$adminToken}")->putJson($adminExam, $payload)
            ->assertCreated()->assertJsonPath('data.draft_version', 2);
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$adminExam}/publish")
            ->assertOk()->assertJsonPath('data.published_version', 2);

        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")
            ->assertCreated()->assertJsonPath('data.id', $attemptOne->id)
            ->assertJsonPath('data.course_final_exam_revision_id', $revisionOneId);
        $this->assertSame($oldPrompt, $attemptOne->fresh('answers')->answers->firstOrFail()->prompt_snapshot);
        $this->assertSame($oldOptions, $attemptOne->fresh('answers')->answers->firstOrFail()->options_snapshot);

        $this->withHeader('Authorization', "Bearer {$studentToken}")->patchJson("{$learn}/attempts/current", [
            'attempt_id' => $attemptOne->id,
            'answers' => $answerPayloadOne,
        ])->assertOk();
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts/current/submit", [
            'attempt_id' => $attemptOne->id,
            'answers' => $answerPayloadOne,
        ])->assertOk()->assertJsonPath('data.attempt.passed', true)
            ->assertJsonPath('data.attempt.course_final_exam_revision_id', $revisionOneId);
        $this->assertSame(
            $answerOne->correct_option_id_snapshot,
            $attemptOne->fresh('answers')->answers->firstOrFail()->selected_option_id,
        );
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")->assertNotFound();

        $this->withHeader('Authorization', "Bearer {$adminToken}")->patchJson("{$adminExam}/availability", ['enabled' => true])
            ->assertOk()->assertJsonPath('data.enabled', true);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson($learn)
            ->assertOk()->assertJsonPath('data.availability.enabled', true)
            ->assertJsonPath('data.availability.published', true)
            ->assertJsonPath('data.attempts_remaining', 1);
        $startedTwo = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")->assertCreated();
        $attemptTwo = ExerciseAttempt::query()->with('answers')->findOrFail($startedTwo->json('data.id'));
        $answerTwo = $attemptTwo->answers->firstOrFail();
        $this->assertSame(2, (int) $attemptTwo->attempt_number);
        $this->assertNotSame($revisionOneId, $attemptTwo->course_final_exam_revision_id);
        $this->assertSame('Question from version two.', $answerTwo->prompt_snapshot);

        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$adminExam}/unpublish")
            ->assertOk()->assertJsonPath('data.status', 'draft');
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson($learn)
            ->assertOk()->assertJsonPath('data.availability.published', false)
            ->assertJsonPath('data.active_attempt.id', $attemptTwo->id);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")
            ->assertCreated()->assertJsonPath('data.id', $attemptTwo->id);
        $answerPayloadTwo = [[
            'question_id' => $answerTwo->question_id,
            'selected_option_id' => $answerTwo->correct_option_id_snapshot,
        ]];
        $this->withHeader('Authorization', "Bearer {$studentToken}")->patchJson("{$learn}/attempts/current", [
            'attempt_id' => $attemptTwo->id,
            'answers' => $answerPayloadTwo,
        ])->assertOk();
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts/current/submit", [
            'attempt_id' => $attemptTwo->id,
            'answers' => $answerPayloadTwo,
        ])->assertOk()->assertJsonPath('data.attempt.passed', true)
            ->assertJsonPath('data.attempt.course_final_exam_revision_id', $attemptTwo->course_final_exam_revision_id);

        $this->assertSame(1, ExerciseAttempt::query()->where('course_final_exam_revision_id', $revisionOneId)->count());
        $this->assertSame(1, ExerciseAttempt::query()->where('course_final_exam_revision_id', $attemptTwo->course_final_exam_revision_id)->count());
        $this->assertSame([1, 2], ExerciseAttempt::query()->where('exercise_id', $attemptOne->exercise_id)
            ->where('student_profile_id', $attemptOne->student_profile_id)->orderBy('attempt_number')->pluck('attempt_number')->all());
    }

    public function test_final_exam_results_respect_published_visibility_settings(): void
    {
        [$center, $course, $admin, $student] = $this->context();
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);
        $base = "/api/centers/{$center->slug}";
        $adminExam = "{$base}/admin/courses/{$course->slug}/final-exam";
        $learn = "{$base}/courses/{$course->slug}/learn/final-exam";
        $payload = $this->examPayload();
        $payload['result_settings'] = array_replace(Exercise::defaultResultSettings(), [
            'show_score' => false,
            'show_percentage' => false,
            'show_pass_fail' => false,
            'show_question_results' => false,
        ]);

        $this->withHeader('Authorization', "Bearer {$adminToken}")->putJson($adminExam, $payload)->assertCreated();
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$adminExam}/publish")->assertOk();
        $attempt = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")
            ->assertCreated()->json('data');
        $answer = ExerciseAttempt::query()->with('answers')->findOrFail($attempt['id'])->answers->firstOrFail();

        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts/current/submit", [
            'attempt_id' => $attempt['id'],
            'answers' => [[
                'question_id' => $answer->question_id,
                'selected_option_id' => $answer->correct_option_id_snapshot,
            ]],
        ])->assertOk()
            ->assertJsonPath('data.attempt.status', ExerciseAttempt::STATUS_GRADED)
            ->assertJsonPath('data.attempt.score', null)
            ->assertJsonPath('data.attempt.percentage', null)
            ->assertJsonPath('data.attempt.passed', null)
            ->assertJsonPath('data.attempt.result_visibility.show_score', false)
            ->assertJsonPath('data.attempt.result_visibility.show_pass_fail', false);

        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson("{$learn}/attempts/history")
            ->assertOk()->assertJsonPath('data.0.score', null)
            ->assertJsonPath('data.0.percentage', null)
            ->assertJsonPath('data.0.passed', null);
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

    public function test_availability_changes_do_not_create_or_publish_exam_revisions(): void
    {
        [$center, $course, $admin] = $this->context();
        $token = $this->tokenFor($admin);
        $base = "/api/centers/{$center->slug}/admin/courses/{$course->slug}/final-exam";
        $this->withHeader('Authorization', "Bearer {$token}")->putJson($base, $this->examPayload())->assertCreated();
        $this->withHeader('Authorization', "Bearer {$token}")->postJson("{$base}/publish")->assertOk();
        $exam = Exercise::query()->where('course_final_exam_course_id', $course->id)->firstOrFail();
        $revisionId = $exam->published_final_exam_revision_id;
        $revisionCount = CourseFinalExamRevision::query()->where('exercise_id', $exam->id)->count();

        $this->withHeader('Authorization', "Bearer {$token}")->patchJson("{$base}/availability", ['enabled' => false])
            ->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.published_version', 1)
            ->assertJsonPath('data.draft_version', null);
        $exam->refresh();
        $this->assertSame($revisionId, $exam->published_final_exam_revision_id);
        $this->assertSame($revisionCount, CourseFinalExamRevision::query()->where('exercise_id', $exam->id)->count());
    }

    public function test_failed_current_revision_attempt_respects_its_attempt_limit(): void
    {
        [$center, $course, $admin, $student, $profile] = $this->context();
        $course->update(['certificate_enabled' => true]);
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);
        $base = "/api/centers/{$center->slug}";
        $learn = "{$base}/courses/{$course->slug}/learn/final-exam";
        $payload = $this->examPayload();
        $payload['max_attempts'] = 1;

        $this->withHeader('Authorization', "Bearer {$adminToken}")->putJson("{$base}/admin/courses/{$course->slug}/final-exam", $payload)->assertCreated();
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/courses/{$course->slug}/final-exam/publish")->assertOk();
        $attempt = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")->assertCreated()->json('data');
        $answer = ExerciseAttempt::query()->with('answers')->findOrFail($attempt['id'])->answers->firstOrFail();
        $wrongOptionId = collect($answer->options_snapshot)
            ->first(fn (array $option): bool => (int) $option['id'] !== (int) $answer->correct_option_id_snapshot)['id'];

        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts/current/submit", [
            'attempt_id' => $attempt['id'],
            'answers' => [['question_id' => $answer->question_id, 'selected_option_id' => $wrongOptionId]],
        ])->assertOk()->assertJsonPath('data.attempt.passed', false);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")->assertUnprocessable();
        $this->assertSame(1, ExerciseAttempt::query()->where('exercise_id', $attempt['exercise_id'])
            ->where('student_profile_id', $profile->id)->count());
        $this->assertSame(0, Certificate::query()->where('final_exam_attempt_id', $attempt['id'])->count());
    }

    public function test_incomplete_course_does_not_issue_a_certificate_for_a_passed_final_exam(): void
    {
        [$center, $course, $admin, , $profile] = $this->context();
        $course->update(['certificate_enabled' => true]);
        $exam = app(AdminExerciseService::class)->saveCourseFinalExam($course, $this->examPayload());
        $exam = app(AdminExerciseService::class)->publishExercise($exam, $admin);
        $attempt = ExerciseAttempt::query()->create([
            'center_id' => $center->id,
            'exercise_id' => $exam->id,
            'course_final_exam_revision_id' => $exam->published_final_exam_revision_id,
            'student_profile_id' => $profile->id,
            'attempt_number' => 1,
            'status' => ExerciseAttempt::STATUS_GRADED,
            'passing_score_snapshot' => 70,
            'max_attempts_snapshot' => null,
            'show_correct_answers_after_submission_snapshot' => false,
            'result_settings_snapshot' => Exercise::defaultResultSettings(),
            'score' => 1,
            'max_score' => 1,
            'percentage' => 100,
            'passed' => true,
            'started_at' => now(),
            'submitted_at' => now(),
            'graded_at' => now(),
        ]);
        $progression = \Mockery::mock(LearningProgressionService::class);
        $progression->shouldReceive('courseCompletionRequirements')->once()->andReturn([
            'eligible' => false,
            'reasons' => ['Complete the required course work.'],
        ]);
        $this->app->instance(LearningProgressionService::class, $progression);

        $certificate = app(CourseCertificateService::class)
            ->issueForPassedFinalExam($course, $profile, $attempt);

        $this->assertNull($certificate);
        $this->assertDatabaseMissing('certificates', ['final_exam_attempt_id' => $attempt->id]);
    }

    public function test_certificate_qr_encodes_the_verification_url_for_each_snapshot_locale(): void
    {
        config(['app.frontend_url' => 'https://academy.example/']);
        $service = app(CourseCertificatePdfService::class);
        $token = str_repeat('a', 64);

        foreach (['en-US' => 'en', 'fr_FR' => 'fr', 'ar-EG' => 'ar'] as $snapshotLocale => $expectedLocale) {
            $certificate = new Certificate([
                'verification_token' => $token,
                'locale_snapshot' => $snapshotLocale,
            ]);
            $url = $service->verificationUrl($certificate);
            $this->assertSame(
                "https://academy.example/certificates/verify/{$token}?locale={$expectedLocale}",
                $url,
            );

            $png = (new QRCode(new QROptions([
                'outputType' => QROutputInterface::GDIMAGE_PNG,
                'outputBase64' => false,
                'scale' => 8,
            ])))->render($url);
            $image = imagecreatefromstring($png);
            $this->assertNotFalse($image);
            try {
                $decoded = (new Decoder)->decode(new GDLuminanceSource($image));
                $this->assertSame($url, $decoded->data);
            } finally {
                imagedestroy($image);
            }
        }
    }

    public function test_assigned_teacher_cannot_view_or_change_certificate_issuer_settings(): void
    {
        [$center, $course, $admin] = $this->context();
        $teacher = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $teacher->id, 'status' => 'active']);
        $membership->roles()->attach(Role::query()->where('key', 'teacher')->firstOrFail()->id);
        app(TeachingAssignmentService::class)->assignCourseTeacher($center, $course, $teacher, $admin);
        $base = "/api/centers/{$center->slug}/teacher/courses/{$course->slug}/certificate-settings";
        $token = $this->tokenFor($teacher);

        $this->withHeader('Authorization', "Bearer {$token}")->getJson($base)->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")->putJson($base, [
            'certificate_enabled' => true,
            'certificate_title' => 'Unauthorized change',
            'certificate_statement' => null,
            'certificate_signatory_name' => null,
            'certificate_signatory_title' => null,
        ])->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates")
            ->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates/1/revoke", ['reason' => 'Unauthorized'])
            ->assertForbidden();
        $this->assertFalse((bool) $course->fresh()->certificate_enabled);
    }

    public function test_center_wide_certificate_revoke_is_tenant_scoped_and_updates_public_verification(): void
    {
        [$center, $course, $admin, , $profile] = $this->context();
        $course->update([
            'certificate_enabled' => true,
            'certificate_title' => 'Language Completion',
        ]);

        $examService = app(AdminExerciseService::class);
        $exam = $examService->saveCourseFinalExam($course, $this->examPayload());
        $exam = $examService->publishExercise($exam, $admin);

        $attempt = ExerciseAttempt::query()->create([
            'center_id' => $center->id,
            'exercise_id' => $exam->id,
            'course_final_exam_revision_id' => $exam->published_final_exam_revision_id,
            'student_profile_id' => $profile->id,
            'attempt_number' => 1,
            'status' => ExerciseAttempt::STATUS_GRADED,
            'passing_score_snapshot' => 70,
            'max_attempts_snapshot' => null,
            'show_correct_answers_after_submission_snapshot' => false,
            'result_settings_snapshot' => Exercise::defaultResultSettings(),
            'score' => 1,
            'max_score' => 1,
            'percentage' => 100,
            'passed' => true,
            'started_at' => now(),
            'submitted_at' => now(),
            'graded_at' => now(),
        ]);

        $progression = \Mockery::mock(LearningProgressionService::class)->makePartial();
        $progression->shouldReceive('courseCompletionRequirements')
            ->times(5)
            ->andReturn(['eligible' => true, 'reasons' => []]);
        $this->app->instance(LearningProgressionService::class, $progression);

        $certificate = app(CourseCertificateService::class)
            ->issueForPassedFinalExam($course, $profile, $attempt);

        $this->assertNotNull($certificate);
        $adminToken = $this->tokenFor($admin);

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson(
                "/api/centers/{$center->slug}/admin/certificates/{$certificate->id}/revoke",
                ['reason' => 'Issued in error.']
            )
            ->assertOk()
            ->assertJsonPath('data.id', $certificate->id)
            ->assertJsonPath('data.status', Certificate::STATUS_REVOKED);

        $this->assertDatabaseHas('certificates', [
            'id' => $certificate->id,
            'center_id' => $center->id,
            'status' => Certificate::STATUS_REVOKED,
            'revocation_reason' => 'Issued in error.',
        ]);

        $this->getJson('/api/public/certificates/'.$certificate->verification_token)
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.status', Certificate::STATUS_REVOKED);

        $otherCenter = Center::factory()->create();
        $otherAdmin = User::factory()->create(['email_verified_at' => now()]);
        $otherMembership = CenterUser::query()->create([
            'center_id' => $otherCenter->id,
            'user_id' => $otherAdmin->id,
            'status' => 'active',
        ]);
        $otherMembership->roles()->attach(Role::query()->where('key', 'center_admin')->firstOrFail()->id);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherAdmin))
            ->patchJson(
                "/api/centers/{$otherCenter->slug}/admin/certificates/{$certificate->id}/revoke",
                ['reason' => 'Cross-center attempt.']
            )
            ->assertNotFound();

        $this->assertDatabaseHas('certificates', [
            'id' => $certificate->id,
            'center_id' => $center->id,
            'status' => Certificate::STATUS_REVOKED,
            'revocation_reason' => 'Issued in error.',
        ]);
    }

    public function test_certificate_issue_is_idempotent_and_uses_immutable_identity_snapshots(): void
    {
        [$center, $course, , , $profile] = $this->context();
        $course->update(['certificate_enabled' => true, 'certificate_title' => 'Language Completion']);
        $studentName = $profile->user->name;
        $admin = User::query()->findOrFail(CenterUser::query()->where('center_id', $center->id)->whereHas('roles', fn ($query) => $query->where('key', 'center_admin'))->value('user_id'));
        $authoring = app(AdminExerciseService::class);
        $exam = $authoring->saveCourseFinalExam($course, $this->examPayload());
        $exam = $authoring->publishExercise($exam, $admin);
        $attempt = ExerciseAttempt::query()->create([
            'center_id' => $center->id, 'exercise_id' => $exam->id, 'course_final_exam_revision_id' => $exam->published_final_exam_revision_id,
            'student_profile_id' => $profile->id,
            'attempt_number' => 1, 'status' => ExerciseAttempt::STATUS_GRADED, 'passing_score_snapshot' => 70,
            'max_attempts_snapshot' => null, 'show_correct_answers_after_submission_snapshot' => false,
            'result_settings_snapshot' => Exercise::defaultResultSettings(), 'score' => 1, 'max_score' => 1,
            'percentage' => 100, 'passed' => true, 'started_at' => now(), 'submitted_at' => now(), 'graded_at' => now(),
        ]);
        $progression = \Mockery::mock(LearningProgressionService::class)->makePartial();
        $progression->shouldReceive('courseCompletionRequirements')->times(5)->andReturn(['eligible' => true, 'reasons' => []]);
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

        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($profile->user);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates")
            ->assertOk()->assertJsonPath('data.0.certificate_number', $certificate->certificate_number)
            ->assertJsonPath('data.0.exam_revision', 1)->assertJsonPath('data.0.download_url', "/api/centers/{$center->id}/certificates/{$certificate->id}/download")
            ->assertJsonMissing(['verification_token' => $certificate->verification_token]);
        $this->assertDatabaseHas('certificates', [
            'id' => $certificate->id, 'center_id' => $center->id, 'course_id' => $course->id,
        ]);
        $publicVerification = $this->getJson('/api/public/certificates/'.$certificate->verification_token)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.valid', true)
            ->assertJsonMissing(['verification_token' => $certificate->verification_token])
            ->assertJsonMissingPath('data.user_id')
            ->assertJsonMissingPath('data.student_profile_id')
            ->assertJsonMissingPath('data.center_id')
            ->assertJsonMissingPath('data.course_id')
            ->assertJsonMissingPath('data.revocation_reason');
        $this->assertEqualsCanonicalizing([
            'status', 'valid', 'student_name', 'course_title', 'center_name', 'issued_at', 'certificate_number',
        ], array_keys($publicVerification->json('data')));
        $this->getJson('/api/public/certificates/'.str_repeat('z', 64))
            ->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');

        $nextExamPayload = $this->examPayload();
        $nextExamPayload['title'] = 'Updated Final Exam';
        $nextExamPayload['questions'][0]['prompt'] = 'Updated question prompt.';
        $exam = $authoring->saveCourseFinalExam($course, $nextExamPayload);
        $exam = $authoring->publishExercise($exam, $admin);
        $this->getJson('/api/public/certificates/'.$certificate->verification_token)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.valid', true);
        $this->assertNull($service->issueForPassedFinalExam($course, $profile, $attempt));

        $replacementAttempt = ExerciseAttempt::query()->create([
            'center_id' => $center->id, 'exercise_id' => $exam->id, 'course_final_exam_revision_id' => $exam->published_final_exam_revision_id,
            'student_profile_id' => $profile->id, 'attempt_number' => 2, 'status' => ExerciseAttempt::STATUS_GRADED,
            'passing_score_snapshot' => 70, 'max_attempts_snapshot' => null,
            'show_correct_answers_after_submission_snapshot' => false, 'result_settings_snapshot' => Exercise::defaultResultSettings(),
            'score' => 1, 'max_score' => 1, 'percentage' => 100, 'passed' => true,
            'started_at' => now(), 'submitted_at' => now(), 'graded_at' => now(),
        ]);
        $replacementCertificate = $service->issueForPassedFinalExam($course, $profile, $replacementAttempt);
        $this->assertNotNull($replacementCertificate);
        $this->assertNotSame($certificate->certificate_number, $replacementCertificate->certificate_number);
        $this->assertNotSame($certificate->verification_token, $replacementCertificate->verification_token);
        $this->assertSame($certificate->id, $replacementCertificate->supersedes_certificate_id);
        $this->assertSame($exam->published_final_exam_revision_id, $replacementCertificate->course_final_exam_revision_id);
        $this->assertDatabaseHas('certificates', ['id' => $certificate->id, 'status' => Certificate::STATUS_ISSUED]);
        $certificateState = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("/api/centers/{$center->slug}/courses/{$course->slug}/learn/final-exam")
            ->assertOk();
        $pdfService = app(CourseCertificatePdfService::class);
        $this->assertContains($certificateState->json('data.certificate.verification_url'), [
            $pdfService->verificationUrl($certificate),
            $pdfService->verificationUrl($replacementCertificate),
        ]);

        Storage::fake('private');
        config(['filesystems.certificate_disk' => 'private']);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("/api/centers/{$center->slug}/certificates/{$certificate->id}/download")
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/centers/{$center->slug}/certificates/{$certificate->id}/download")
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $otherStudent = User::factory()->create(['email_verified_at' => now()]);
        $otherMembership = CenterUser::query()->create([
            'center_id' => $center->id,
            'user_id' => $otherStudent->id,
            'status' => 'active',
        ]);
        $otherMembership->roles()->attach(Role::query()->where('key', 'student')->firstOrFail()->id);
        StudentProfile::factory()->forMembership($otherMembership)->create();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherStudent))
            ->getJson("/api/centers/{$center->slug}/certificates/{$certificate->id}/download")
            ->assertForbidden();

        $otherCenter = Center::factory()->create();
        $otherAdmin = User::factory()->create(['email_verified_at' => now()]);
        $otherAdminMembership = CenterUser::query()->create([
            'center_id' => $otherCenter->id,
            'user_id' => $otherAdmin->id,
            'status' => 'active',
        ]);
        $otherAdminMembership->roles()->attach(Role::query()->where('key', 'center_admin')->firstOrFail()->id);
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherAdmin))
            ->getJson("/api/centers/{$otherCenter->slug}/certificates/{$certificate->id}/download")
            ->assertNotFound();
        $this->assertMatchesRegularExpression('/^\d+$/', (string) $certificate->id);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates/{$certificate->id}/revoke", ['reason' => 'Test revocation'])
            ->assertOk()->assertJsonPath('data.status', Certificate::STATUS_REVOKED);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("/api/centers/{$center->slug}/certificates/{$certificate->id}/download")
            ->assertStatus(410);
        $this->getJson('/api/public/certificates/'.$certificate->verification_token)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.valid', false)->assertJsonPath('data.status', Certificate::STATUS_REVOKED)
            ->assertJsonMissingPath('data.revocation_reason');
        $this->getJson('/api/public/certificates/'.$replacementCertificate->verification_token)->assertOk()
            ->assertJsonPath('data.valid', true);

        $platformAdmin = User::factory()->create(['email_verified_at' => now()]);
        PlatformAdmin::query()->create(['user_id' => $platformAdmin->id]);
        $platformToken = $this->tokenFor($platformAdmin);
        $platformCertificates = "/api/platform-admin/centers/{$center->slug}/courses/{$course->slug}/certificates";
        $this->withHeader('Authorization', "Bearer {$platformToken}")
            ->getJson($platformCertificates)->assertOk()
            ->assertJsonFragment(['certificate_number' => $replacementCertificate->certificate_number]);
        $this->withHeader('Authorization', "Bearer {$platformToken}")
            ->patchJson("{$platformCertificates}/{$replacementCertificate->id}/revoke", ['reason' => 'Second test revocation'])
            ->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates/{$replacementCertificate->id}/revoke", ['reason' => 'Second test revocation'])
            ->assertOk()->assertJsonPath('data.status', Certificate::STATUS_REVOKED);
        try {
            $service->issueForPassedFinalExam($course, $profile, $replacementAttempt);
            $this->fail('A revoked certificate must not be reissued from its original attempt.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertDatabaseHas('certificates', [
            'id' => $replacementCertificate->id,
            'status' => Certificate::STATUS_REVOKED,
            'final_exam_attempt_id' => $replacementAttempt->id,
        ]);
        $this->getJson('/api/public/certificates/'.$replacementCertificate->verification_token)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.valid', false);
        $certificate->update(['locale_snapshot' => 'ar', 'student_name_snapshot' => 'ليلى حمزة']);
        Storage::fake('private');
        config(['filesystems.certificate_disk' => 'private']);
        $pdf = app(CourseCertificatePdfService::class)->contents($certificate->fresh());
        $this->assertStringStartsWith('%PDF-', $pdf);
        Storage::disk('private')->assertExists('certificates/v2/qr-locale-v1/ar/'.$certificate->id.'.pdf');
    }

    public function test_certificate_pdf_opens_for_english_french_and_arabic_and_uses_versioned_private_storage(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        config(['filesystems.certificate_disk' => 'private', 'certificates.template_version' => 'v2']);
        Storage::disk('public')->put('centers/logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l7sAAAAASUVORK5CYII='));

        $certificate = Certificate::make([
            'verification_token' => str_repeat('a', 64),
            'student_name_snapshot' => str_repeat('Élodie Benali ', 7),
            'course_title_snapshot' => str_repeat('Formation française — niveau avancé ', 5),
            'center_name_snapshot' => 'Centre des langues',
            'center_logo_url_snapshot' => 'http://localhost/storage/centers/logo.png',
            'certificate_title_snapshot' => 'Certificat de réussite',
            'completion_statement_snapshot' => 'Félicitations pour votre réussite.',
            'certificate_number' => 'LC-TEST-0001',
            'issued_at' => now(),
            'locale_snapshot' => 'fr',
            'template_version_snapshot' => 'v2',
        ]);
        $certificate->forceFill(['id' => 9001]);
        $service = app(CourseCertificatePdfService::class);
        $pdf = $service->contents($certificate);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('/FontFile2', $pdf);
        $parser = new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]);
        $this->assertSame(1, $parser->setSourceFile(StreamReader::createByString($pdf)));
        $page = $parser->getTemplateSize($parser->importPage(1));
        $this->assertEqualsWithDelta(297, $page['width'], 1);
        $this->assertEqualsWithDelta(210, $page['height'], 1);
        Storage::disk('private')->assertExists('certificates/v2/qr-locale-v1/fr/9001.pdf');

        config(['certificates.template_version' => 'v3']);
        Storage::fake('private');
        $certificate->locale_snapshot = 'ar';
        $certificate->student_name_snapshot = str_repeat('ليلى حمزة ', 7);
        $arabicPdf = $service->contents($certificate);
        $this->assertStringStartsWith('%PDF-', $arabicPdf);
        $arabicParser = new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]);
        $this->assertSame(1, $arabicParser->setSourceFile(StreamReader::createByString($arabicPdf)));
        Storage::disk('private')->assertExists('certificates/v2/qr-locale-v1/ar/9001.pdf');

        $english = $certificate->replicate()->forceFill([
            'id' => 9002, 'locale_snapshot' => 'en', 'student_name_snapshot' => 'William Smith',
        ]);
        $englishPdf = $service->contents($english);
        $this->assertStringStartsWith('%PDF-', $englishPdf);
        $englishParser = new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]);
        $this->assertSame(1, $englishParser->setSourceFile(StreamReader::createByString($englishPdf)));

        $versionOne = $certificate->replicate()->forceFill([
            'id' => 9003, 'template_version_snapshot' => 'v1', 'locale_snapshot' => 'en',
            'student_name_snapshot' => 'Legacy Template Student',
        ]);
        $versionOnePdf = $service->contents($versionOne);
        $this->assertStringStartsWith('%PDF-', $versionOnePdf);
        Storage::disk('private')->assertExists('certificates/v1/9003.pdf');
    }

    public function test_certificate_pdf_storage_failure_is_reported_without_mutating_the_issued_certificate(): void
    {
        [$center, $course, , , $profile] = $this->context();
        $course->update(['certificate_enabled' => true]);
        $admin = CenterUser::query()->where('center_id', $center->id)->whereHas('roles', fn ($query) => $query->where('key', 'center_admin'))->firstOrFail()->user;
        $exam = app(AdminExerciseService::class)->saveCourseFinalExam($course, $this->examPayload());
        $exam = app(AdminExerciseService::class)->publishExercise($exam, $admin);
        $attempt = ExerciseAttempt::query()->create([
            'center_id' => $center->id, 'exercise_id' => $exam->id, 'course_final_exam_revision_id' => $exam->published_final_exam_revision_id,
            'student_profile_id' => $profile->id, 'attempt_number' => 1, 'status' => ExerciseAttempt::STATUS_GRADED,
            'passing_score_snapshot' => 70, 'max_attempts_snapshot' => null,
            'show_correct_answers_after_submission_snapshot' => false, 'result_settings_snapshot' => Exercise::defaultResultSettings(),
            'score' => 1, 'max_score' => 1, 'percentage' => 100, 'passed' => true,
            'started_at' => now(), 'submitted_at' => now(), 'graded_at' => now(),
        ]);
        $progression = \Mockery::mock(LearningProgressionService::class);
        $progression->shouldReceive('courseCompletionRequirements')->once()->andReturn(['eligible' => true, 'reasons' => []]);
        $this->app->instance(LearningProgressionService::class, $progression);
        $certificate = app(CourseCertificateService::class)->issueForPassedFinalExam($course, $profile, $attempt);
        $this->assertNotNull($certificate);

        $fake = Storage::fake('private');
        $brokenDisk = \Mockery::mock(FilesystemAdapter::class, [$fake->getDriver(), $fake->getAdapter(), []])->makePartial();
        $brokenDisk->shouldReceive('exists')->once()->andReturn(false);
        $brokenDisk->shouldReceive('put')->once()->andReturn(false);
        Storage::shouldReceive('disk')->once()->with('private')->andReturn($brokenDisk);

        try {
            app(CourseCertificatePdfService::class)->contents($certificate);
            $this->fail('Expected the PDF storage failure to be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The certificate PDF is temporarily unavailable.', $exception->getMessage());
        }

        $this->assertDatabaseHas('certificates', ['id' => $certificate->id, 'status' => Certificate::STATUS_ISSUED]);
        $this->assertSame(1, Certificate::query()->where('final_exam_attempt_id', $attempt->id)->count());
    }

    public function test_final_exam_history_returns_empty_when_course_has_no_final_exam(): void
    {
        [$center, $course, , $student] = $this->context();

        $studentToken = $this->tokenFor($student);

        $learnBase = "/api/centers/{$center->slug}/courses/{$course->slug}/learn/final-exam";

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson($learnBase)
            ->assertOk()
            ->assertJsonPath('data.status', 'unavailable')
            ->assertJsonPath('data.exam', null);

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$learnBase}/attempts/history")
            ->assertOk()
            ->assertExactJson([
                'data' => [],
            ]);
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
        $module = CourseModule::factory()->forCourse($course)->published()->create();
        $lesson = Lesson::factory()->forModule($module)->published()->create();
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
            'content_json' => [
                'type' => 'doc',
                'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Course content']]]],
            ],
        ]);
        $lesson->forceFill(['published_revision_id' => $revision->id])->save();

        $student = User::factory()->create(['email_verified_at' => now()]);
        $studentMembership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $student->id, 'status' => 'active']);
        $studentMembership->roles()->attach(Role::query()->where('key', 'student')->firstOrFail()->id);
        $profile = StudentProfile::factory()->forMembership($studentMembership)->create();
        Enrollment::factory()->forStudentProfile($profile)->forCourse($course)->create(['start_at' => now()->subDay()]);
        $step = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $revision->id,
            'lesson_block_id' => $block->id,
            'step_type' => 'text',
            'node_index' => 0,
            'sort_order' => 0,
            'is_required' => true,
        ]);
        LessonStepProgress::query()->create([
            'center_id' => $center->id,
            'student_profile_id' => $profile->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $revision->id,
            'lesson_revision_step_id' => $step->id,
            'status' => LessonStepProgress::STATUS_COMPLETED,
            'completion_source' => 'text_viewed',
            'started_at' => now(),
            'last_accessed_at' => now(),
            'completed_at' => now(),
        ]);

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
