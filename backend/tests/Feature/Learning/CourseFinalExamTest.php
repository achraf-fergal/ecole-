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
use App\Models\Level;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\AdminExerciseService;
use App\Services\Learning\CourseCertificatePdfService;
use App\Services\Learning\CourseCertificateService;
use App\Services\Learning\LearningProgressionService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use setasign\Fpdi\PdfParser\StreamReader;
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
        [$center, $course, $admin, $student] = $this->context();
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
            ->assertCreated()->json('data');
        $this->assertSame($revisionOneId, $activeRevisionOne['course_final_exam_revision_id']);

        $versionTwo = $this->examPayload();
        $versionTwo['title'] = 'Updated Final Exam';
        $versionTwo['questions'][0]['prompt'] = 'Choose the updated answer.';
        $versionTwo['max_attempts'] = 1;
        $this->withHeader('Authorization', "Bearer {$adminToken}")->putJson("{$base}/admin/courses/{$course->slug}/final-exam", $versionTwo)
            ->assertCreated()->assertJsonPath('data.published_version', 1)->assertJsonPath('data.draft_version', 2);
        $this->assertSame($oldPrompt, $attemptOne->fresh('answers')->answers->first()->prompt_snapshot);
        $revisionOne = CourseFinalExamRevision::query()->findOrFail($revisionOneId);
        $this->assertSame('Course Final Exam', $revisionOne->title);

        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/courses/{$course->slug}/final-exam/publish")
            ->assertOk()->assertJsonPath('data.published_version', 2);
        $revisionTwoId = Exercise::query()->where('course_final_exam_course_id', $course->id)->value('published_final_exam_revision_id');
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson($learn)
            ->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.attempts_remaining', 1)
            ->assertJsonPath('data.active_attempt.id', $activeRevisionOne['id'])
            ->assertJsonPath('data.latest_attempt.course_final_exam_revision_id', $revisionOneId);

        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")
            ->assertCreated()->assertJsonPath('data.id', $activeRevisionOne['id']);
        $activeQuestion = ExerciseAttempt::query()->with('answers')->findOrFail($activeRevisionOne['id'])->answers->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts/current/submit", [
            'attempt_id' => $activeRevisionOne['id'],
            'answers' => [[
                'question_id' => $activeQuestion->question_id,
                'selected_option_id' => $activeQuestion->correct_option_id_snapshot,
            ]],
        ])->assertOk()->assertJsonPath('data.attempt.course_final_exam_revision_id', $revisionOneId);
        $startedTwo = $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")->assertCreated();
        $attemptTwoId = (int) $startedTwo->json('data.id');
        $this->assertSame($revisionTwoId, ExerciseAttempt::query()->findOrFail($attemptTwoId)->course_final_exam_revision_id);
        $this->assertSame($revisionOneId, $attemptOne->fresh()->course_final_exam_revision_id);

        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/courses/{$course->slug}/final-exam/unpublish")
            ->assertOk();
        $this->withHeader('Authorization', "Bearer {$studentToken}")->postJson("{$learn}/attempts")
            ->assertCreated()->assertJsonPath('data.id', $attemptTwoId);
        $this->withHeader('Authorization', "Bearer {$studentToken}")->getJson("{$learn}/attempts/history")
            ->assertOk()->assertJsonPath('data.0.course_final_exam_revision_id', $revisionOneId);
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

    public function test_assigned_teacher_cannot_view_or_change_certificate_issuer_settings(): void
    {
        [$center, $course, $admin] = $this->context();
        $teacher = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $teacher->id, 'status' => 'active']);
        $membership->roles()->attach(Role::query()->where('key', 'teacher')->firstOrFail()->id);
        $course->teachers()->attach($teacher->id, ['center_id' => $center->id, 'assigned_by_user_id' => $admin->id]);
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
        $this->assertFalse((bool) $course->fresh()->certificate_enabled);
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

        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($profile->user);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates")
            ->assertOk()->assertJsonPath('data.0.certificate_number', $certificate->certificate_number)
            ->assertJsonMissing(['verification_token' => $certificate->verification_token]);
        $this->assertDatabaseHas('certificates', [
            'id' => $certificate->id, 'center_id' => $center->id, 'course_id' => $course->id,
        ]);
        $this->getJson('/api/public/certificates/'.$certificate->verification_token)->assertOk()
            ->assertJsonPath('data.valid', true)->assertJsonMissing(['verification_token' => $certificate->verification_token]);
        Storage::fake('private');
        config(['filesystems.certificate_disk' => 'private']);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("/api/centers/{$center->slug}/certificates/{$certificate->id}/download")
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');
        $this->assertMatchesRegularExpression('/^\d+$/', (string) $certificate->id);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/certificates/{$certificate->id}/revoke", ['reason' => 'Test revocation'])
            ->assertOk()->assertJsonPath('data.status', Certificate::STATUS_REVOKED);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("/api/centers/{$center->slug}/certificates/{$certificate->id}/download")
            ->assertStatus(410);
        $this->getJson('/api/public/certificates/'.$certificate->verification_token)->assertOk()
            ->assertJsonPath('data.valid', false)->assertJsonPath('data.status', Certificate::STATUS_REVOKED);
        $certificate->update(['locale_snapshot' => 'ar', 'student_name_snapshot' => 'ليلى حمزة']);
        Storage::fake('private');
        config(['filesystems.certificate_disk' => 'private']);
        $pdf = app(CourseCertificatePdfService::class)->contents($certificate->fresh());
        $this->assertStringStartsWith('%PDF-', $pdf);
        Storage::disk('private')->assertExists('certificates/v2/'.$certificate->id.'.pdf');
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
        Storage::disk('private')->assertExists('certificates/v2/9001.pdf');

        config(['certificates.template_version' => 'v3']);
        $certificate->locale_snapshot = 'ar';
        $certificate->student_name_snapshot = str_repeat('ليلى حمزة ', 7);
        $arabicPdf = $service->contents($certificate);
        $this->assertStringStartsWith('%PDF-', $arabicPdf);
        $arabicParser = new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]);
        $this->assertSame(1, $arabicParser->setSourceFile(StreamReader::createByString($arabicPdf)));
        Storage::disk('private')->assertExists('certificates/v3/9001.pdf');
        Storage::disk('private')->assertExists('certificates/v2/9001.pdf');

        $english = $certificate->replicate()->forceFill([
            'id' => 9002, 'locale_snapshot' => 'en', 'student_name_snapshot' => 'William Smith',
        ]);
        $englishPdf = $service->contents($english);
        $this->assertStringStartsWith('%PDF-', $englishPdf);
        $englishParser = new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]);
        $this->assertSame(1, $englishParser->setSourceFile(StreamReader::createByString($englishPdf)));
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
