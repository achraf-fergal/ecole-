<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Language;
use App\Models\Level;
use App\Models\LevelTemplate;
use App\Models\PlacementMediaAsset;
use App\Models\PlacementStimulus;
use App\Models\PlacementTest;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestResult;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\PlacementTestService;
use App\Services\Learning\PrivateStoredMediaAccessService;
use Database\Seeders\LevelTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use Tests\TestCase;

class PlacementTestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        config(['learning.media.upload_disk' => 'private', 'learning.media.allowed_disks' => ['private', 's3']]);
        $this->seed(RoleSeeder::class);
        $this->seed(LevelTemplateSeeder::class);
    }

    public function test_center_admin_can_assign_and_review_existing_student_without_course_enrollment(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        Course::query()->where('center_id', $center->id)->delete();
        Level::query()->where('center_id', $center->id)->delete();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);

        $created = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $this->definitionPayload($language, $lowerLevel, $upperLevel))
            ->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.exercise_id', fn ($id) => is_int($id));
        $testId = (int) $created->json('data.id');
        $exercise = Exercise::query()->findOrFail($created->json('data.exercise_id'));
        $this->assertSame(Exercise::TYPE_PLACEMENT, $exercise->assessment_type);
        $this->assertNull($exercise->lesson_id);
        $this->assertNull($exercise->course_final_exam_course_id);

        $this->publishTest($base, $testId, $adminToken)->assertOk()->assertJsonPath('data.status', 'published');
        $assigned = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated();
        $assignmentId = (int) $assigned->json('data.id');
        $this->assertSame(0, Enrollment::query()->where('center_id', $center->id)->where('student_profile_id', $profile->id)->count());

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments")
            ->assertOk()->assertJsonPath('data.0.id', $assignmentId);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentId}")
            ->assertOk()->assertJsonMissingPath('test.questions.0.options.0.is_correct')
            ->assertJsonMissingPath('test.questions.0.target_cefr_level')
            ->assertJsonMissingPath('test.scoring_rules')
            ->assertJsonMissingPath('test.scoring_rules_snapshot');

        $started = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated()
            ->assertJsonMissingPath('data.passing_score')
            ->assertJsonMissingPath('data.passed');
        $attemptId = (int) $started->json('data.id');
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")
            ->assertOk()->assertJsonPath('data.id', $attemptId);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")
            ->assertOk()->assertJsonPath('data.0.id', $attemptId);
        $attempt = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId);
        $answer = $attempt->answers->firstOrFail();
        $this->assertSame('grammar', $answer->assessment_skill_snapshot);
        $this->assertSame('A1', $answer->target_cefr_code_snapshot);
        $this->assertSame(1, $attempt->placement_scoring_version);
        $this->assertSame((int) LevelTemplate::query()->where('code', 'B1')->value('id'), $attempt->placement_scoring_rules_snapshot['bands'][1]['level_template_id']);

        $exercise->questions()->firstOrFail()->update(['prompt' => 'Changed after the attempt began.']);
        $newRules = ['bands' => [
            ['min_score' => 0, 'max_score' => 100, 'level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id')],
        ]];
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$testId}", ['scoring_rules' => $newRules])
            ->assertOk()->assertJsonPath('data.scoring_version', 2);

        $submitted = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}/submit", [
                'answers' => [['question_id' => $answer->question_id, 'selected_option_id' => $answer->correct_option_id_snapshot]],
            ])->assertOk()->assertJsonPath('data.review_status', PlacementTestResult::REVIEW_PENDING)
            ->assertJsonPath('data.confirmed_level', null)
            ->assertJsonMissingPath('data.recommended_level')
            ->assertJsonMissingPath('data.skill_scores')
            ->assertJsonMissingPath('data.total_score')
            ->assertJsonMissingPath('attempt.passing_score')
            ->assertJsonMissingPath('attempt.passed')
            ->assertJsonMissingPath('attempt.questions.0.correct_option_id');
        $this->assertSame('A1', $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("{$base}/admin/placement-tests/{$testId}/results")->json('data.0.exercise_attempt.questions.0.target_cefr_level'));
        $this->assertNull(ExerciseAttempt::query()->findOrFail($attemptId)->passed);
        $this->assertSame($answer->prompt_snapshot, $submitted->json('attempt.questions.0.prompt'));
        $this->assertSame(1, ExerciseAttempt::query()->findOrFail($attemptId)->placement_scoring_version);

        $resultId = (int) $submitted->json('data.id');
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("{$base}/admin/placement-tests/{$testId}/results")
            ->assertOk()->assertJsonPath('data.0.total_score', 1)
            ->assertJsonPath('data.0.skill_scores.grammar.percentage', 100)
            ->assertJsonPath('data.0.recommended_level.id', LevelTemplate::query()->where('code', 'B1')->value('id'));
        $otherLanguage = Language::factory()->for($center)->create();
        $otherLanguageLevel = Level::factory()->for($center)->create();
        Course::factory()->forCenter($center)->withLanguage($otherLanguage)->withLevel($otherLanguageLevel)->create();
        $confirmedCenterLevel = Level::factory()->for($center)->create([
            'code' => 'A1',
            'level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id'),
        ]);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/results/{$resultId}/review", ['confirmed_cefr_level_template_id' => 999999])
            ->assertUnprocessable();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/results/{$resultId}/review", [
                'confirmed_cefr_level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id'),
                'review_note' => 'Override after review.',
                'confirmed_center_level_id' => $confirmedCenterLevel->id,
            ])->assertOk()->assertJsonPath('data.review_status', PlacementTestResult::REVIEW_OVERRIDDEN)
            ->assertJsonPath('data.confirmed_level.code', 'A1')
            ->assertJsonPath('data.confirmed_center_level.id', $confirmedCenterLevel->id)
            ->assertJsonPath('data.review_note', 'Override after review.');
        $reviewedResult = PlacementTestResult::query()->findOrFail($resultId);
        $this->assertSame($admin->id, $reviewedResult->reviewed_by_user_id);
        $this->assertNotNull($reviewedResult->reviewed_at);
        $this->assertSame('Override after review.', $reviewedResult->review_note);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentId}")
            ->assertOk()
            ->assertJsonPath('latest_result.review_status', PlacementTestResult::REVIEW_OVERRIDDEN)
            ->assertJsonPath('latest_result.confirmed_level.code', 'A1')
            ->assertJsonPath('latest_result.confirmed_center_level.id', $confirmedCenterLevel->id)
            ->assertJsonMissingPath('latest_result.recommended_level')
            ->assertJsonMissingPath('latest_result.skill_scores');
        $this->assertSame(0, Enrollment::query()->where('center_id', $center->id)->where('student_profile_id', $profile->id)->count());

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts", [])
            ->assertUnprocessable();
    }

    public function test_unstarted_assignment_stays_pinned_to_its_published_revision(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);
        $payload = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $testId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $payload)->assertCreated()->json('data.id');
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $revisionA = PlacementTest::query()->findOrFail($testId)->published_revision_id;
        $assignmentA = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $this->assertSame((int) $revisionA, (int) PlacementTestAssignment::query()->findOrFail($assignmentA)->placement_test_revision_id);

        $revisedPayload = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $revisedPayload['questions'][0]['prompt'] = 'Revision B prompt.';
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$testId}", ['questions' => $revisedPayload['questions']])->assertOk();
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $revisionB = PlacementTest::query()->findOrFail($testId)->published_revision_id;
        $this->assertNotSame((int) $revisionA, (int) $revisionB);

        $startedA = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentA}/attempts")->assertCreated();
        $attemptA = ExerciseAttempt::query()->with('answers')->findOrFail($startedA->json('data.id'));
        $this->assertSame((int) $revisionA, (int) $attemptA->placement_test_revision_id);
        $this->assertSame('Choose the grammar answer.', $attemptA->answers->firstOrFail()->prompt_snapshot);

        $assignmentB = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $this->assertSame((int) $revisionB, (int) PlacementTestAssignment::query()->findOrFail($assignmentB)->placement_test_revision_id);
        $startedB = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentB}/attempts")->assertCreated();
        $this->assertSame(1, $startedB->json('data.attempt_number'));
        $attemptB = ExerciseAttempt::query()->with('answers')->findOrFail($startedB->json('data.id'));
        $this->assertSame((int) $revisionB, (int) $attemptB->placement_test_revision_id);
        $this->assertSame('Revision B prompt.', $attemptB->answers->firstOrFail()->prompt_snapshot);
    }

    public function test_legacy_assignment_can_resume_existing_attempt_but_cannot_start_a_new_one(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $test = $this->createPublishedTest($center, $admin, $language, $lowerLevel, $upperLevel);
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);
        $assignmentId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $attemptId = (int) $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated()->json('data.id');
        PlacementTestAssignment::query()->whereKey($assignmentId)->update(['placement_test_revision_id' => null]);

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentId}")
            ->assertOk()->assertJsonPath('data.is_legacy_unversioned', true)
            ->assertJsonPath('data.revision_state', 'legacy_unversioned')
            ->assertJsonMissingPath('test.questions');
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")
            ->assertOk()->assertJsonPath('data.id', $attemptId);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")
            ->assertOk()->assertJsonPath('data.0.id', $attemptId);

        $unstartedLegacy = PlacementTestAssignment::query()->create([
            'center_id' => $center->id,
            'placement_test_id' => $test->id,
            'student_profile_id' => $profile->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'placement_test_revision_id' => null,
        ]);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$unstartedLegacy->id}/attempts")
            ->assertConflict()->assertJsonPath('message', 'This legacy assignment has no pinned revision and cannot start. Ask a center administrator to issue a fresh assignment against the current approved revision.');
    }

    public function test_legacy_current_scoring_rules_map_safely_without_rewriting_historical_attempt_snapshots(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $test = $this->createPublishedTest($center, $admin, $language, $lowerLevel, $upperLevel);
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $assignmentId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $attemptId = (int) $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($student))
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated()->json('data.id');
        $attempt = ExerciseAttempt::query()->findOrFail($attemptId);
        $historicalScoring = $attempt->placement_scoring_rules_snapshot;
        $legacyRules = ['bands' => [
            ['min_score' => 0, 'max_score' => 49.99, 'level_id' => $lowerLevel->id],
            ['min_score' => 50, 'max_score' => 100, 'level_id' => $upperLevel->id],
        ]];
        $test->update(['scoring_rules_snapshot' => $legacyRules]);

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$test->id}", ['title' => 'Safely converted legacy scoring'])
            ->assertOk()->assertJsonPath('data.scoring_rules.bands.0.level_template_id', $lowerLevel->level_template_id);
        $this->assertSame($historicalScoring, ExerciseAttempt::query()->findOrFail($attemptId)->placement_scoring_rules_snapshot);
        $this->assertArrayNotHasKey('level_id', PlacementTest::query()->findOrFail($test->id)->scoring_rules_snapshot['bands'][0]);

        $unmappableRules = ['bands' => [
            ['min_score' => 0, 'max_score' => 100, 'level_id' => 999999],
        ]];
        $test->update(['scoring_rules_snapshot' => $unmappableRules]);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$test->id}", ['title' => 'Must not guess a mapping'])
            ->assertUnprocessable();
        $this->assertSame($unmappableRules, PlacementTest::query()->findOrFail($test->id)->scoring_rules_snapshot);
    }

    public function test_non_reviewer_center_admin_cannot_approve_or_review(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $test = $this->createPublishedTest($center, $admin, $language, $lowerLevel, $upperLevel);
        $nonReviewer = $this->userWithRole($center, 'center_admin');
        $nonReviewerToken = $this->tokenFor($nonReviewer);
        $assignment = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $attemptId = (int) $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($student))
            ->postJson("{$base}/placement-tests/assignments/{$assignment}/attempts")->assertCreated()->json('data.id');
        $answers = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId)->answers
            ->map(fn ($answer): array => ['question_id' => $answer->question_id, 'selected_option_id' => $answer->correct_option_id_snapshot])->all();
        $resultId = (int) $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($student))
            ->postJson("{$base}/placement-tests/assignments/{$assignment}/attempts/{$attemptId}/submit", ['answers' => $answers])
            ->assertOk()->json('data.id');
        $draft = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$test->id}", ['title' => 'New draft revision'])->assertOk();
        $revisionId = (int) $draft->json('data.draft_revision.id');
        $this->withHeader('Authorization', "Bearer {$nonReviewerToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/revisions/{$revisionId}/approve")->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$nonReviewerToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/results/{$resultId}/review", [
                'confirmed_cefr_level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id'),
            ])->assertForbidden();
        $this->assertNull(PlacementTestResult::query()->findOrFail($resultId)->reviewed_at);
    }

    public function test_cross_center_assignments_non_students_and_attempt_ownership_are_rejected(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $otherCenter = Center::factory()->create();
        $otherAdmin = $this->userWithRole($otherCenter, 'center_admin');
        $test = $this->createPublishedTest($center, $admin, $language, $lowerLevel, $upperLevel);
        $base = "/api/centers/{$center->slug}";
        $otherProfile = $this->profileWithRole($otherCenter, 'student');

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $otherProfile->id])
            ->assertNotFound();
        $inactiveStudentRoleProfile = $this->profileWithRole($center, 'teacher');
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $inactiveStudentRoleProfile->id])
            ->assertUnprocessable();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherAdmin))
            ->getJson("{$base}/admin/placement-tests/{$test->id}")
            ->assertForbidden();

        $assignment = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $started = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($student))
            ->postJson("{$base}/placement-tests/assignments/{$assignment}/attempts")->assertCreated();
        $attemptId = (int) $started->json('data.id');
        $otherStudent = $this->userWithRole($center, 'student');
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherStudent))
            ->getJson("{$base}/placement-tests/assignments/{$assignment}")->assertNotFound();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherStudent))
            ->patchJson("{$base}/placement-tests/assignments/{$assignment}/attempts/{$attemptId}", ['answers' => []])
            ->assertNotFound();

        $teacher = $this->userWithRole($center, 'teacher');
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($teacher))
            ->getJson("{$base}/placement-tests/assignments")->assertForbidden();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($teacher))
            ->getJson("{$base}/admin/placement-tests")->assertForbidden();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests/999999/assignments", ['student_profile_id' => $profile->id])
            ->assertNotFound();
    }

    public function test_score_bands_reject_overlap_and_levels_from_another_center(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $otherCenterLevel = Level::factory()->for(Center::factory())->create();
        $base = "/api/centers/{$center->slug}";
        $payload = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $payload['scoring_rules']['bands'][1]['max_score'] = 101;
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertUnprocessable();

        $payload['scoring_rules']['bands'][1]['max_score'] = 100;
        $payload['scoring_rules']['bands'][1]['min_score'] = 49;
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertUnprocessable();

        $payload['scoring_rules']['bands'][1]['min_score'] = 50;
        $payload['scoring_rules']['bands'][0]['level_template_id'] = 999999;
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertUnprocessable();

        $otherLanguage = Language::factory()->for($center)->create();
        $payload['scoring_rules']['bands'][0]['level_template_id'] = LevelTemplate::query()->where('code', 'A1')->value('id');
        $payload['language_id'] = $otherLanguage->id;
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertCreated();

        $payload['language_id'] = $language->id;
        $created = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertCreated();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->putJson("{$base}/admin/placement-tests/{$created->json('data.id')}", ['language_id' => $otherLanguage->id])
            ->assertOk();
    }

    public function test_duplicate_submission_is_idempotent_and_different_answers_return_conflict(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $test = $this->createPublishedTest($center, $admin, $language, $lowerLevel, $upperLevel);
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);

        $assignmentId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $pinnedRevisionId = (int) PlacementTestAssignment::query()->findOrFail($assignmentId)->placement_test_revision_id;
        $this->assertSame((int) $test->published_revision_id, $pinnedRevisionId);
        $attemptId = (int) $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated()->json('data.id');
        $answer = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId)->answers->firstOrFail();
        $wrongOptionId = collect($answer->options_snapshot)->pluck('id')->first(fn ($id) => (int) $id !== (int) $answer->correct_option_id_snapshot);

        $payload = ['answers' => [['question_id' => $answer->question_id, 'selected_option_id' => $answer->correct_option_id_snapshot]]];
        $first = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}/submit", $payload)
            ->assertOk();
        $replay = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}/submit", $payload)
            ->assertOk();

        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $this->assertSame(1, PlacementTestResult::query()->where('exercise_attempt_id', $attemptId)->count());

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}/submit", [
                'answers' => [['question_id' => $answer->question_id, 'selected_option_id' => $wrongOptionId]],
            ])->assertStatus(409);

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$test->id}", ['title' => 'Revised Placement Test'])->assertOk();
        $draftRevisionId = (int) PlacementTest::query()->findOrFail($test->id)->draft_revision_id;
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/revisions/{$draftRevisionId}/approve")->assertOk();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/publish")->assertOk();
        $this->assertNotSame($pinnedRevisionId, (int) PlacementTest::query()->findOrFail($test->id)->published_revision_id);
        $this->assertSame($pinnedRevisionId, (int) PlacementTestAssignment::query()->findOrFail($assignmentId)->placement_test_revision_id);
        $this->assertSame($pinnedRevisionId, (int) ExerciseAttempt::query()->findOrFail($attemptId)->placement_test_revision_id);
        $nextAssignment = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated();
        $this->assertNotSame($assignmentId, (int) $nextAssignment->json('data.id'));
        $this->assertSame((int) PlacementTest::query()->findOrFail($test->id)->published_revision_id,
            (int) PlacementTestAssignment::query()->findOrFail($nextAssignment->json('data.id'))->placement_test_revision_id);
    }

    public function test_old_assignment_starts_its_pinned_questions_after_publishing_an_edit(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);
        $definition = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $definition['max_attempts'] = 2;
        $created = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $definition)->assertCreated();
        $testId = (int) $created->json('data.id');
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $test = PlacementTest::query()->with('publishedRevision', 'exercise.questions.options')->findOrFail($testId);
        $oldRevisionId = (int) $test->published_revision_id;
        $assignmentId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $firstQuestion = $test->exercise->questions->firstOrFail();
        $oldRemovedOption = $firstQuestion->options->firstWhere('is_correct', false);
        $oldCorrectOption = $firstQuestion->options->firstWhere('is_correct', true);
        $questionPayload = $test->exercise->questions->map(function ($question) use ($firstQuestion, $oldRemovedOption): array {
            $options = $question->options->map(fn ($option): array => [
                'id' => $option->id, 'option_text' => $option->option_text, 'is_correct' => $option->is_correct, 'sort_order' => $option->sort_order,
            ])->all();
            if ((int) $question->id === (int) $firstQuestion->id) {
                $options = array_values(array_filter($options, fn (array $option): bool => (int) $option['id'] !== (int) $oldRemovedOption->id));
                $options[] = ['option_text' => 'Replacement distractor', 'is_correct' => false, 'sort_order' => 2];
            }

            return [
                'id' => $question->id, 'prompt' => $question->prompt, 'question_type' => $question->question_type,
                'assessment_skill' => $question->assessment_skill, 'target_cefr_level_template_id' => $question->target_cefr_level_template_id,
                'answer_config' => $question->answer_config, 'explanation' => $question->explanation,
                'points' => $question->points, 'sort_order' => $question->sort_order, 'options' => $options,
            ];
        })->all();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$testId}", ['questions' => $questionPayload])->assertOk();
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $this->assertDatabaseHas('question_options', ['id' => $oldRemovedOption->id, 'is_archived' => true]);
        $this->assertSame($oldRevisionId, (int) PlacementTestAssignment::query()->findOrFail($assignmentId)->placement_test_revision_id);

        $attemptId = (int) $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated()->json('data.id');
        $answer = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId)->answers->firstOrFail();
        $this->assertContains((int) $oldRemovedOption->id, array_map('intval', array_column($answer->options_snapshot, 'id')));
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}/submit", [
                'answers' => [['question_id' => $answer->question_id, 'selected_option_id' => $oldCorrectOption->id]],
            ])->assertOk();
        $this->assertSame($oldRevisionId, (int) ExerciseAttempt::query()->findOrFail($attemptId)->placement_test_revision_id);
    }

    public function test_result_creation_recovers_when_submission_was_graded_before_result_storage_failed(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $test = $this->createPublishedTest($center, $admin, $language, $lowerLevel, $upperLevel);
        $assignmentId = (int) $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("/api/centers/{$center->slug}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $attemptId = (int) $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($student))
            ->postJson("/api/centers/{$center->slug}/placement-tests/assignments/{$assignmentId}/attempts")
            ->assertCreated()->json('data.id');
        $answer = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId)->answers->firstOrFail();
        $answers = [['question_id' => $answer->question_id, 'selected_option_id' => $answer->correct_option_id_snapshot]];
        $assignment = PlacementTestAssignment::query()->findOrFail($assignmentId);
        $failResultCreationOnce = true;

        PlacementTestResult::creating(function () use (&$failResultCreationOnce): void {
            if ($failResultCreationOnce) {
                $failResultCreationOnce = false;
                throw new \RuntimeException('Simulated result storage failure.');
            }
        });

        $placements = $this->app->make(PlacementTestService::class);
        try {
            $placements->submit($student, $center, $assignment, $attemptId, $answers, true);
            $this->fail('The simulated result storage failure should be propagated.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated result storage failure.', $exception->getMessage());
        }

        $this->assertSame(ExerciseAttempt::STATUS_IN_PROGRESS, ExerciseAttempt::query()->findOrFail($attemptId)->status);
        $this->assertSame(0, PlacementTestResult::query()->where('exercise_attempt_id', $attemptId)->count());

        $result = $placements->submit($student, $center, $assignment, $attemptId, $answers, true);
        $replayed = $placements->submit($student, $center, $assignment, $attemptId, $answers, true);

        $this->assertSame($result->id, $replayed->id);
        $this->assertSame(1, PlacementTestResult::query()->where('exercise_attempt_id', $attemptId)->count());
    }

    public function test_remaining_attempts_hide_per_question_correctness_and_outside_bands_require_manual_review(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);

        $payload = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $payload['max_attempts'] = 2;
        $payload['scoring_rules']['bands'] = [
            ['min_score' => 0, 'max_score' => 40, 'level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id')],
            ['min_score' => 60, 'max_score' => 100, 'level_template_id' => LevelTemplate::query()->where('code', 'B1')->value('id')],
        ];
        $payload['questions'][] = [
            'prompt' => 'Choose the vocabulary answer.',
            'question_type' => 'single_choice',
            'assessment_skill' => 'vocabulary',
            'points' => 1,
            'options' => [
                ['option_text' => 'Right', 'is_correct' => true],
                ['option_text' => 'Wrong', 'is_correct' => false],
            ],
        ];
        $payload['blueprint'] = [
            'skills' => [
                'grammar' => ['required' => true, 'min_questions' => 1],
                'vocabulary' => ['required' => true, 'min_questions' => 1],
                'reading' => ['required' => true, 'min_questions' => 1],
                'listening' => ['required' => true, 'min_questions' => 1],
            ],
        ];

        $testId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $payload)->assertCreated()->json('data.id');
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $assignmentId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $attemptId = (int) $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated()->json('data.id');
        $answers = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId)->answers;
        $first = $answers[0];
        $second = $answers[1];
        $wrongSecond = collect($second->options_snapshot)->pluck('id')->first(fn ($id) => (int) $id !== (int) $second->correct_option_id_snapshot);

        // 50% score falls outside 0-40 and 60-100 bands -> manual_review_required, and remaining attempt hides per-question correctness.
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}/submit", [
                'answers' => [
                    ['question_id' => $first->question_id, 'selected_option_id' => $first->correct_option_id_snapshot],
                    ['question_id' => $second->question_id, 'selected_option_id' => $wrongSecond],
                ],
            ])->assertOk()
            ->assertJsonPath('data.review_status', PlacementTestResult::REVIEW_MANUAL_REQUIRED)
            ->assertJsonPath('data.confirmed_level', null)
            ->assertJsonMissingPath('data.recommended_level')
            ->assertJsonMissingPath('data.skill_scores')
            ->assertJsonMissingPath('attempt.passed')
            ->assertJsonMissingPath('attempt.passing_score')
            ->assertJsonMissingPath('attempt.questions.0.is_correct')
            ->assertJsonMissingPath('attempt.questions.0.correct_option_id');
    }

    public function test_blueprint_validation_atomic_create_rollback_and_source_enrollment_language_check(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);

        // 1. Atomic rollback when question options are invalid.
        $badPayload = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $badPayload['questions'][0]['options'] = [
            ['option_text' => 'No correct option', 'is_correct' => false],
            ['option_text' => 'Also wrong', 'is_correct' => false],
        ];
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $badPayload)->assertUnprocessable();
        $this->assertDatabaseCount('placement_tests', 0);
        $this->assertSame(0, Exercise::query()->where('assessment_type', Exercise::TYPE_PLACEMENT)->count());
        $this->assertSame(0, DB::table('questions')->count());

        $missingBlueprint = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        unset($missingBlueprint['blueprint']);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $missingBlueprint)->assertUnprocessable();

        // Client approval is rejected and a draft remains unpublished until reviewer approval.
        $forbiddenApproval = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $forbiddenApproval['blueprint']['approved'] = true;
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $forbiddenApproval)->assertUnprocessable();
        $validDraft = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $draftId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $validDraft)->assertCreated()->json('data.id');
        $this->ensurePublicationStimulusFixtures($base, $draftId, $adminToken);
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$draftId}/publish")->assertConflict();
        $this->assertSame(PlacementTest::STATUS_DRAFT, PlacementTest::query()->findOrFail($draftId)->status);

        // The server requires exactly all four domains; the incomplete blueprint is rejected.
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$draftId}", [
                'blueprint' => [
                    'skills' => [
                        'grammar' => ['required' => true, 'min_questions' => 1],
                        'listening' => ['required' => true, 'min_questions' => 1],
                    ],
                ],
            ])->assertUnprocessable();
        $nonMandatory = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $nonMandatory['blueprint']['skills']['vocabulary'] = ['required' => false, 'min_questions' => 1];
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $nonMandatory)->assertUnprocessable();
        $zeroMinimum = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $zeroMinimum['blueprint']['skills']['listening']['min_questions'] = 0;
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $zeroMinimum)->assertUnprocessable();

        // Approve the complete four-domain draft and publish its immutable revision.
        $this->publishTest($base, $draftId, $adminToken)->assertOk();

        // 4. Source enrollment language validation.
        $otherLanguage = Language::factory()->for($center)->create();
        $otherLevel = Level::factory()->for($center)->create();
        $otherCourse = Course::factory()->forCenter($center)->withLanguage($otherLanguage)->withLevel($otherLevel)->create();
        $wrongLangEnrollment = Enrollment::factory()->forCenter($center)->forCourse($otherCourse)->forStudentProfile($profile)->create();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$draftId}/assignments", [
                'student_profile_id' => $profile->id,
                'source_enrollment_id' => $wrongLangEnrollment->id,
            ])->assertUnprocessable();

        $matchingCourse = Course::factory()->forCenter($center)->withLanguage($language)->withLevel($lowerLevel)->create();
        $matchingEnrollment = Enrollment::factory()->forCenter($center)->forCourse($matchingCourse)->forStudentProfile($profile)->create();
        $assignmentId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$draftId}/assignments", [
                'student_profile_id' => $profile->id,
                'source_enrollment_id' => $matchingEnrollment->id,
            ])->assertCreated()->json('data.id');

        $otherCenter = Center::factory()->create();
        $otherProfile = $this->profileWithRole($otherCenter, 'student');
        $otherLanguageInTenant = Language::factory()->for($otherCenter)->create();
        $otherLevelInTenant = Level::factory()->for($otherCenter)->create();
        $otherCourseInTenant = Course::factory()->forCenter($otherCenter)->withLanguage($otherLanguageInTenant)->withLevel($otherLevelInTenant)->create();
        $foreignEnrollment = Enrollment::factory()->forCenter($otherCenter)->forCourse($otherCourseInTenant)->forStudentProfile($otherProfile)->create();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$draftId}/assignments", [
                'student_profile_id' => $profile->id,
                'source_enrollment_id' => $foreignEnrollment->id,
            ])->assertNotFound();

        $otherStudentProfile = $this->profileWithRole($center, 'student');
        $otherStudentEnrollment = Enrollment::factory()->forCenter($center)->forCourse($matchingCourse)->forStudentProfile($otherStudentProfile)->create();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$draftId}/assignments", [
                'student_profile_id' => $profile->id,
                'source_enrollment_id' => $otherStudentEnrollment->id,
            ])->assertNotFound();

        $attemptId = (int) $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($student))
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated()->json('data.id');
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$draftId}", [
                'blueprint' => tap($this->definitionPayload($language, $lowerLevel, $upperLevel)['blueprint'], function (array &$blueprint): void {
                    $blueprint['skills']['grammar']['min_questions'] = 2;
                }),
            ])->assertOk()->assertJsonPath('data.blueprint_version', 2);
        $this->assertSame(PlacementTest::STATUS_DRAFT, PlacementTest::query()->findOrFail($draftId)->status);
        $testExerciseId = PlacementTest::query()->findOrFail($draftId)->exercise_id;
        $this->assertFalse(Exercise::query()->findOrFail($testExerciseId)->enabled);
        $resumed = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($student))
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertOk();
        $this->assertSame($attemptId, (int) $resumed->json('data.id'));
        $this->assertSame(1, ExerciseAttempt::query()->findOrFail($attemptId)->placement_blueprint_version);
        $attempt = ExerciseAttempt::query()->findOrFail($attemptId);
        $this->assertSame(1, $attempt->placement_blueprint_snapshot['skills']['grammar']['min_questions']);
    }

    public function test_reading_question_without_a_passage_blocks_review_and_publication(): void
    {
        [$center, $admin, , , $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $token = $this->tokenFor($admin);
        $testId = $this->createDraft($base, $token, $language, $lower, $upper);

        $this->assertReviewerApprovalAndPublicationAreRejected($base, $testId, $token);
    }

    public function test_listening_question_without_a_stimulus_blocks_review_and_publication(): void
    {
        [$center, $admin, , , $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $token = $this->tokenFor($admin);
        $testId = $this->createDraft($base, $token, $language, $lower, $upper);
        $reading = $this->createStimulus($base, $testId, $token, PlacementStimulus::READING);
        $this->linkQuestionToStimulus($base, $testId, $token, 'reading', (int) $reading['id']);

        $this->assertReviewerApprovalAndPublicationAreRejected($base, $testId, $token);
    }

    public function test_listening_question_with_stimulus_but_no_active_audio_blocks_review_and_publication(): void
    {
        [$center, $admin, , , $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $token = $this->tokenFor($admin);
        $testId = $this->createDraft($base, $token, $language, $lower, $upper);
        $reading = $this->createStimulus($base, $testId, $token, PlacementStimulus::READING);
        $listening = $this->createStimulus($base, $testId, $token, PlacementStimulus::LISTENING);
        $this->linkQuestionToStimulus($base, $testId, $token, 'reading', (int) $reading['id']);
        $this->linkQuestionToStimulus($base, $testId, $token, 'listening', (int) $listening['id']);

        $this->assertReviewerApprovalAndPublicationAreRejected($base, $testId, $token);
    }

    public function test_wrong_kind_and_non_reading_domain_stimulus_associations_block_review_and_publication(): void
    {
        foreach ([
            ['reading', PlacementStimulus::LISTENING],
            ['grammar', PlacementStimulus::READING],
            ['vocabulary', PlacementStimulus::LISTENING],
        ] as [$skill, $kind]) {
            [$center, $admin, , , $language, $lower, $upper] = $this->context();
            $base = "/api/centers/{$center->slug}";
            $token = $this->tokenFor($admin);
            $testId = $this->createDraft($base, $token, $language, $lower, $upper);
            $stimulus = $this->createStimulus($base, $testId, $token, $kind);
            $test = PlacementTest::query()->with('exercise.questions')->findOrFail($testId);
            $test->exercise->questions()->where('assessment_skill', $skill)->firstOrFail()
                ->update(['placement_stimulus_id' => $stimulus['id']]);
            app(PlacementTestService::class)->contentChanged($center, $test);

            $this->assertReviewerApprovalAndPublicationAreRejected($base, $testId, $token);
        }
    }

    public function test_shared_stimuli_are_revision_pinned_private_and_safe_for_students(): void
    {
        Storage::fake('private');
        config(['learning.media.upload_disk' => 'private', 'learning.media.allowed_disks' => ['private', 's3']]);
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);
        $created = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $this->definitionPayload($language, $lower, $upper))->assertCreated();
        $testId = (int) $created->json('data.id');

        $reading = $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
            'kind' => PlacementStimulus::READING, 'title' => 'Shared passage',
            'reading_content' => ['blocks' => [['type' => 'paragraph', 'text' => 'Original passage text.']]],
            'attribution' => 'Original educator content', 'content_license' => 'Original',
        ])->assertCreated()->json('data');
        $listening = $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
            'kind' => PlacementStimulus::LISTENING, 'title' => 'Shared audio', 'transcript' => 'Private transcript text.',
            'attribution' => 'Original educator content', 'content_license' => 'Original',
        ])->assertCreated()->json('data');
        $fileA = $this->waveUpload();
        $uploadedA = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->post("{$base}/admin/placement-tests/{$testId}/stimuli/{$listening['id']}/audio", ['file' => $fileA])
            ->assertCreated()->json('data');
        $this->assertNotEmpty($uploadedA['media_asset']['checksum_sha256']);

        $questionPayload = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("{$base}/admin/placement-tests/{$testId}")->assertOk()->json('data.questions');
        $readingLinked = 0;
        $listeningLinked = false;
        $questionPayload = array_map(function (array $question) use ($reading, $listening, &$readingLinked, &$listeningLinked): array {
            if ($question['assessment_skill'] === 'reading' && $readingLinked < 2) {
                $question['placement_stimulus_id'] = $reading['id'];
                $readingLinked++;
            } elseif ($question['assessment_skill'] === 'listening' && ! $listeningLinked) {
                $question['placement_stimulus_id'] = $listening['id'];
                $listeningLinked = true;
            }

            return array_intersect_key($question, array_flip(['id', 'prompt', 'question_type', 'assessment_skill', 'target_cefr_level_template_id', 'placement_stimulus_id', 'answer_config', 'explanation', 'points', 'sort_order', 'options']));
        }, $questionPayload);
        $secondReadingQuestion = collect($questionPayload)->firstWhere('assessment_skill', 'reading');
        unset($secondReadingQuestion['id']);
        $secondReadingQuestion['prompt'] = 'A second question about the shared passage.';
        $secondReadingQuestion['options'] = array_map(function (array $option): array {
            unset($option['id']);

            return $option;
        }, $secondReadingQuestion['options']);
        $questionPayload[] = $secondReadingQuestion;
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$testId}", ['questions' => $questionPayload])->assertOk();
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $revisionA = PlacementTest::query()->findOrFail($testId)->publishedRevision;
        $this->assertSame('Original passage text.', $revisionA->stimuli_snapshot[0]['reading_content']['blocks'][0]['text']);
        $this->assertSame(2, collect($revisionA->questions_snapshot)->where('placement_stimulus_id', $reading['id'])->count());
        $this->assertSame($uploadedA['media_asset']['id'], collect($revisionA->stimuli_snapshot)->firstWhere('id', $listening['id'])['media']['id']);

        $assignmentA = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id])->assertCreated()->json('data.id');
        $attemptA = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentA}/attempts")->assertCreated()
            ->assertJsonPath('data.stimuli.0.reading_content.blocks.0.text', 'Original passage text.')
            ->assertJsonMissingPath('data.stimuli.1.transcript')
            ->assertJsonMissingPath('data.questions.0.options.0.is_correct')
            ->assertJsonMissingPath('data.questions.0.answer_config')
            ->json('data');
        $this->assertSame($revisionA->id, ExerciseAttempt::query()->findOrFail($attemptA['id'])->placement_test_revision_id);
        $this->assertArrayNotHasKey('storage_key', $attemptA['stimuli'][1]);
        $audioAccess = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentA}/attempts/{$attemptA['id']}/stimuli/{$listening['id']}/access")
            ->assertOk()->assertJsonPath('data.mime_type', 'audio/x-wav')->json('data');
        $this->assertStringNotContainsString('placement/'.$center->id, $audioAccess['url']);
        $rangeResponse = $this->get($audioAccess['url'], ['Range' => 'bytes=0-3'])->assertStatus(206);
        $this->assertSame('bytes 0-3/'.$uploadedA['media_asset']['size_bytes'], $rangeResponse->headers->get('Content-Range'));
        $this->assertSame('4', $rangeResponse->headers->get('Content-Length'));

        $this->withHeader('Authorization', "Bearer {$adminToken}")->putJson("{$base}/admin/placement-tests/{$testId}/stimuli/{$reading['id']}", [
            'kind' => PlacementStimulus::READING, 'title' => 'Revised passage',
            'reading_content' => ['blocks' => [['type' => 'paragraph', 'text' => 'Revised passage text.']]],
            'attribution' => 'Original educator content', 'content_license' => 'Original',
        ])->assertOk();
        $fileB = $this->waveUpload(700);
        $uploadedB = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->post("{$base}/admin/placement-tests/{$testId}/stimuli/{$listening['id']}/audio", ['file' => $fileB])
            ->assertCreated()->json('data');
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $revisionB = PlacementTest::query()->findOrFail($testId)->publishedRevision;
        $revisionAAudio = collect($revisionA->stimuli_snapshot)->firstWhere('id', $listening['id'])['media'];
        $revisionBAudio = collect($revisionB->stimuli_snapshot)->firstWhere('id', $listening['id'])['media'];
        $this->assertSame('Original passage text.', $revisionA->fresh()->stimuli_snapshot[0]['reading_content']['blocks'][0]['text']);
        $this->assertSame('Revised passage text.', collect($revisionB->stimuli_snapshot)->firstWhere('id', $reading['id'])['reading_content']['blocks'][0]['text']);
        $this->assertSame((int) $listening['id'], (int) collect($revisionA->stimuli_snapshot)->firstWhere('id', $listening['id'])['id']);
        $this->assertSame((int) $listening['id'], (int) collect($revisionB->stimuli_snapshot)->firstWhere('id', $listening['id'])['id']);
        $this->assertSame($uploadedA['media_asset']['id'], $revisionAAudio['id']);
        $this->assertSame($uploadedB['media_asset']['id'], $revisionBAudio['id']);
        $this->assertNotSame($uploadedA['media_asset']['id'], $uploadedB['media_asset']['id']);
        $this->assertTrue(Storage::disk('private')->exists($revisionAAudio['storage_key']));
        $this->assertTrue(Storage::disk('private')->exists($revisionBAudio['storage_key']));
        $studentOneAudio = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentA}/attempts/{$attemptA['id']}/stimuli/{$listening['id']}/access")
            ->assertOk()->assertJsonPath('data.mime_type', 'audio/x-wav')->json('data');
        $this->get($studentOneAudio['url'], ['Range' => 'bytes=0-3'])->assertStatus(206);

        $studentTwo = $this->userWithRole($center, 'student');
        $studentTwoProfile = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $studentTwo->id)->firstOrFail();
        $assignmentB = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $studentTwoProfile->id])->assertCreated()->json('data.id');
        $attemptB = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($studentTwo))
            ->postJson("{$base}/placement-tests/assignments/{$assignmentB}/attempts")->assertCreated()
            ->assertJsonPath('data.stimuli.0.reading_content.blocks.0.text', 'Revised passage text.')
            ->json('data');
        $this->assertSame($revisionB->id, ExerciseAttempt::query()->findOrFail($attemptB['id'])->placement_test_revision_id);
        $studentTwoAudio = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($studentTwo))
            ->getJson("{$base}/placement-tests/assignments/{$assignmentB}/attempts/{$attemptB['id']}/stimuli/{$listening['id']}/access")
            ->assertOk()->assertJsonPath('data.mime_type', 'audio/x-wav')->json('data');
        $this->get($studentTwoAudio['url'], ['Range' => 'bytes=0-3'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-3/'.$revisionBAudio['size_bytes']);
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($studentTwo))
            ->getJson("{$base}/placement-tests/assignments/{$assignmentA}/attempts/{$attemptA['id']}/stimuli/{$listening['id']}/access")
            ->assertNotFound();
        $foreignCenter = Center::factory()->create();
        $foreignStudent = $this->userWithRole($foreignCenter, 'student');
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($foreignStudent))
            ->getJson("{$base}/placement-tests/assignments/{$assignmentA}/attempts/{$attemptA['id']}/stimuli/{$listening['id']}/access")
            ->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentA}/attempts/{$attemptA['id']}")
            ->assertOk()->assertJsonPath('data.stimuli.0.reading_content.blocks.0.text', 'Original passage text.');
    }

    public function test_unused_listening_stimulus_is_not_snapshotted_delivered_or_streamed(): void
    {
        Storage::fake('private');
        config(['learning.media.upload_disk' => 'private', 'learning.media.allowed_disks' => ['private', 's3']]);
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $studentToken = $this->tokenFor($student);
        $testId = $this->createDraft($base, $adminToken, $language, $lower, $upper);
        $this->ensurePublicationStimulusFixtures($base, $testId, $adminToken);
        $test = PlacementTest::query()->findOrFail($testId);

        $unused = $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
            'kind' => PlacementStimulus::LISTENING,
            'title' => 'Unused audio stimulus',
            'transcript' => 'This audio is not attached to a question.',
            'attribution' => 'Test fixture',
            'content_license' => 'Test fixture',
        ])->assertCreated()->json('data');
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->post("{$base}/admin/placement-tests/{$testId}/stimuli/{$unused['id']}/audio", ['file' => $this->waveUpload(700)])
            ->assertCreated();

        // Simulate a historical revision produced before unused stimuli were excluded from snapshots.
        $unusedRecord = PlacementStimulus::query()->with('mediaAsset')->findOrFail($unused['id']);
        $draftRevision = PlacementTest::query()->findOrFail($testId)->draftRevision;
        $draftStimuli = $draftRevision->stimuli_snapshot;
        $draftStimuli[] = [
            'id' => (int) $unusedRecord->id,
            'kind' => $unusedRecord->kind,
            'title' => $unusedRecord->title,
            'reading_content' => $unusedRecord->reading_content,
            'transcript' => $unusedRecord->transcript,
            'source_url' => $unusedRecord->source_url,
            'attribution' => $unusedRecord->attribution,
            'content_license' => $unusedRecord->content_license,
            'media' => [
                'id' => (int) $unusedRecord->mediaAsset->id,
                'storage_disk' => $unusedRecord->mediaAsset->storage_disk,
                'storage_key' => $unusedRecord->mediaAsset->storage_key,
                'mime_type' => $unusedRecord->mediaAsset->mime_type,
                'size_bytes' => (int) $unusedRecord->mediaAsset->size_bytes,
                'checksum_sha256' => $unusedRecord->mediaAsset->checksum_sha256,
            ],
        ];
        $draftRevision->update(['stimuli_snapshot' => $draftStimuli]);
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $historicalRevision = PlacementTest::query()->findOrFail($testId)->publishedRevision;
        $this->assertContains((int) $unused['id'], collect($historicalRevision->stimuli_snapshot)->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $assignmentId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id])
            ->assertCreated()->json('data.id');
        $attempt = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated()->json('data');
        $this->assertNotContains((int) $unused['id'], collect($attempt['stimuli'])->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attempt['id']}/stimuli/{$unused['id']}/access")
            ->assertNotFound();

        $signedUrl = app(PrivateStoredMediaAccessService::class)->createSignedStreamUrl(
            (string) $center->slug,
            $assignmentId,
            (int) $attempt['id'],
            (int) $unused['id']
        )['url'];
        $this->get($signedUrl)->assertNotFound();

        $test = PlacementTest::query()->findOrFail($testId);
        app(PlacementTestService::class)->contentChanged($center, $test);
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $newRevision = PlacementTest::query()->findOrFail($testId)->publishedRevision;
        $this->assertNotContains((int) $unused['id'], collect($newRevision->stimuli_snapshot)->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $studentTwo = $this->userWithRole($center, 'student');
        $studentTwoProfile = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $studentTwo->id)->firstOrFail();
        $assignmentTwo = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $studentTwoProfile->id])
            ->assertCreated()->json('data.id');
        $attemptTwo = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($studentTwo))
            ->postJson("{$base}/placement-tests/assignments/{$assignmentTwo}/attempts")->assertCreated()->json('data');
        $this->assertNotContains((int) $unused['id'], collect($attemptTwo['stimuli'])->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($studentTwo))
            ->getJson("{$base}/placement-tests/assignments/{$assignmentTwo}/attempts/{$attemptTwo['id']}/stimuli/{$unused['id']}/access")
            ->assertNotFound();
        $studentTwoSignedUrl = app(PrivateStoredMediaAccessService::class)->createSignedStreamUrl(
            (string) $center->slug,
            $assignmentTwo,
            (int) $attemptTwo['id'],
            (int) $unused['id']
        )['url'];
        $this->get($studentTwoSignedUrl)->assertNotFound();
    }

    public function test_stimulus_html_spoofed_audio_oversize_and_cross_exercise_media_are_rejected(): void
    {
        Storage::fake('private');
        config(['learning.media.upload_disk' => 'private', 'learning.media.allowed_disks' => ['private', 's3'], 'learning.media.max_audio_kb' => 1]);
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $created = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $this->definitionPayload($language, $lower, $upper))->assertCreated();
        $testId = (int) $created->json('data.id');
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
            'kind' => PlacementStimulus::READING, 'title' => 'Unsafe',
            'reading_content' => ['blocks' => [['type' => 'paragraph', 'text' => '<script>alert(1)</script>']]],
            'attribution' => 'Original', 'content_license' => 'Original',
        ])->assertUnprocessable();
        $listening = $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
            'kind' => PlacementStimulus::LISTENING, 'title' => 'Audio', 'attribution' => 'Original', 'content_license' => 'Original',
        ])->assertCreated()->json('data');
        $this->withHeader('Authorization', "Bearer {$adminToken}")->post("{$base}/admin/placement-tests/{$testId}/stimuli/{$listening['id']}/audio", [
            'file' => UploadedFile::fake()->createWithContent('spoof.wav', 'not audio'),
        ])->assertUnprocessable();
        $this->withHeader('Authorization', "Bearer {$adminToken}")->post("{$base}/admin/placement-tests/{$testId}/stimuli/{$listening['id']}/audio", [
            'file' => $this->waveUpload(4096),
        ])->assertUnprocessable();

        $foreignCenter = Center::factory()->create();
        $foreignAdmin = $this->userWithRole($foreignCenter, 'center_admin');
        $foreignLanguage = Language::factory()->for($foreignCenter)->create();
        $foreignLower = Level::factory()->for($foreignCenter)->create(['level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id')]);
        $foreignUpper = Level::factory()->for($foreignCenter)->create(['level_template_id' => LevelTemplate::query()->where('code', 'B1')->value('id')]);
        $foreignBase = "/api/centers/{$foreignCenter->slug}";
        $foreignTest = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($foreignAdmin))
            ->postJson("{$foreignBase}/admin/placement-tests", $this->definitionPayload($foreignLanguage, $foreignLower, $foreignUpper))->assertCreated()->json('data.id');
        $foreignStimulus = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($foreignAdmin))->postJson("{$foreignBase}/admin/placement-tests/{$foreignTest}/stimuli", [
            'kind' => PlacementStimulus::LISTENING, 'title' => 'Foreign', 'transcript' => 'secret', 'attribution' => 'Original', 'content_license' => 'Original',
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('placement_stimuli', ['center_id' => $foreignCenter->id, 'id' => $foreignStimulus]);
        $this->assertDatabaseMissing('placement_stimuli', ['center_id' => $center->id, 'id' => $foreignStimulus]);
    }

    public function test_audio_upload_is_removed_when_revision_persistence_fails(): void
    {
        Storage::fake('private');
        config(['learning.media.upload_disk' => 'private', 'learning.media.allowed_disks' => ['private', 's3']]);
        [$center, $admin, , , $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $testId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $this->definitionPayload($language, $lower, $upper))->assertCreated()->json('data.id');
        $stimulusId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
            'kind' => PlacementStimulus::LISTENING, 'title' => 'Audio', 'transcript' => 'Private transcript',
            'attribution' => 'Original educator content', 'content_license' => 'Original',
        ])->assertCreated()->json('data.id');

        $placements = \Mockery::mock(PlacementTestService::class);
        $placements->shouldReceive('contentChanged')->once()->andThrow(new \RuntimeException('Simulated revision persistence failure.'));
        $this->app->instance(PlacementTestService::class, $placements);

        $this->withHeader('Authorization', "Bearer {$adminToken}")->post("{$base}/admin/placement-tests/{$testId}/stimuli/{$stimulusId}/audio", [
            'file' => $this->waveUpload(),
        ])->assertServerError();

        $this->assertDatabaseCount('placement_media_assets', 0);
        $this->assertDatabaseHas('placement_stimuli', ['id' => $stimulusId, 'media_asset_id' => null]);
        $this->assertSame([], Storage::disk('private')->allFiles('placement'));
    }

    private function waveUpload(int $dataSize = 512): UploadedFile
    {
        $data = str_repeat("\x01", $dataSize);
        $header = 'RIFF'.pack('V', 36 + $dataSize).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', $dataSize);

        return UploadedFile::fake()->createWithContent('assessment.wav', $header.$data);
    }

    private function createDraft(string $base, string $token, Language $language, Level $lower, Level $upper): int
    {
        return (int) $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/admin/placement-tests", $this->definitionPayload($language, $lower, $upper))
            ->assertCreated()->json('data.id');
    }

    private function createStimulus(string $base, int $testId, string $token, string $kind): array
    {
        return $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
                'kind' => $kind,
                'title' => 'Gate test stimulus',
                ...($kind === PlacementStimulus::READING
                    ? ['reading_content' => ['blocks' => [['type' => 'paragraph', 'text' => 'Fixture passage content.']]]]
                    : ['transcript' => 'Private test fixture transcript.']),
                'attribution' => 'Test fixture',
                'content_license' => 'Test fixture',
            ])->assertCreated()->json('data');
    }

    private function linkQuestionToStimulus(string $base, int $testId, string $token, string $skill, int $stimulusId): void
    {
        $questions = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/admin/placement-tests/{$testId}")->assertOk()->json('data.questions');
        foreach ($questions as &$question) {
            if ($question['assessment_skill'] === $skill) {
                $question['placement_stimulus_id'] = $stimulusId;
            }
            $question = array_intersect_key($question, array_flip([
                'id', 'prompt', 'question_type', 'assessment_skill', 'target_cefr_level_template_id',
                'placement_stimulus_id', 'answer_config', 'explanation', 'points', 'sort_order', 'options',
            ]));
        }
        unset($question);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("{$base}/admin/placement-tests/{$testId}", ['questions' => $questions])->assertOk();
    }

    private function assertReviewerApprovalAndPublicationAreRejected(string $base, int $testId, string $token): void
    {
        $path = "{$base}/admin/placement-tests/{$testId}";
        $revisionId = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson($path)->assertOk()->json('data.draft_revision.id');
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$path}/revisions/{$revisionId}/approve")->assertUnprocessable();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$path}/publish")->assertUnprocessable();
        $this->assertSame(PlacementTest::STATUS_DRAFT, PlacementTest::query()->findOrFail($testId)->status);
    }

    private function createPublishedTest(Center $center, User $admin, Language $language, Level $lower, Level $upper): PlacementTest
    {
        $base = "/api/centers/{$center->slug}";
        $created = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $this->definitionPayload($language, $lower, $upper))->assertCreated();
        $testId = (int) $created->json('data.id');
        $this->publishTest($base, $testId, $this->tokenFor($admin))->assertOk();

        return PlacementTest::query()->findOrFail($testId);
    }

    private function publishTest(string $base, int $testId, string $token): TestResponse
    {
        $this->ensurePublicationStimulusFixtures($base, $testId, $token);
        $path = "{$base}/admin/placement-tests/{$testId}";
        $revisionId = $this->withHeader('Authorization', "Bearer {$token}")->getJson($path)->assertOk()->json('data.draft_revision.id');
        $this->withHeader('Authorization', "Bearer {$token}")->postJson("{$path}/revisions/{$revisionId}/approve")->assertOk();

        return $this->withHeader('Authorization', "Bearer {$token}")->postJson("{$path}/publish");
    }

    private function ensurePublicationStimulusFixtures(string $base, int $testId, string $token): void
    {
        $test = PlacementTest::query()->with('exercise.questions')->findOrFail($testId);
        $questions = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/admin/placement-tests/{$testId}")->assertOk()->json('data.questions');
        $readingStimulus = PlacementStimulus::query()->where('center_id', $test->center_id)
            ->where('exercise_id', $test->exercise_id)->where('kind', PlacementStimulus::READING)->orderBy('id')->first();
        if ($readingStimulus === null || ! $this->validReadingFixture($readingStimulus->reading_content)) {
            $readingStimulus = PlacementStimulus::query()->create([
                'center_id' => $test->center_id, 'exercise_id' => $test->exercise_id,
                'kind' => PlacementStimulus::READING, 'title' => 'Test reading passage',
                'reading_content' => ['blocks' => [['type' => 'paragraph', 'text' => 'Fixture passage for publication tests.']]],
                'attribution' => 'Test fixture', 'content_license' => 'Test fixture',
            ]);
        }

        $listeningStimulus = PlacementStimulus::query()->where('center_id', $test->center_id)
            ->where('exercise_id', $test->exercise_id)->where('kind', PlacementStimulus::LISTENING)->orderBy('id')->first();
        if ($listeningStimulus === null) {
            $listeningStimulus = PlacementStimulus::query()->create([
                'center_id' => $test->center_id, 'exercise_id' => $test->exercise_id,
                'kind' => PlacementStimulus::LISTENING, 'title' => 'Test listening audio',
                'transcript' => 'Private test fixture transcript.', 'attribution' => 'Test fixture', 'content_license' => 'Test fixture',
            ]);
        }
        $asset = $listeningStimulus->mediaAsset;
        $audioIsAvailable = $asset !== null && $asset->status === PlacementMediaAsset::STATUS_ACTIVE
            && in_array($asset->storage_disk, config('learning.media.allowed_disks', []), true)
            && in_array($asset->storage_disk, ['private', 's3'], true)
            && Storage::disk($asset->storage_disk)->exists($asset->storage_key);
        if (! $audioIsAvailable) {
            $this->withHeader('Authorization', "Bearer {$token}")->post("{$base}/admin/placement-tests/{$testId}/stimuli/{$listeningStimulus->id}/audio", [
                'file' => $this->waveUpload(),
            ])->assertCreated();
        }

        $needsQuestionUpdate = false;
        foreach ($questions as &$question) {
            if ($question['assessment_skill'] === 'reading') {
                $needsQuestionUpdate = $needsQuestionUpdate || (int) ($question['placement_stimulus_id'] ?? 0) !== (int) $readingStimulus->id;
                $question['placement_stimulus_id'] = $readingStimulus->id;
            } elseif ($question['assessment_skill'] === 'listening') {
                $needsQuestionUpdate = $needsQuestionUpdate || (int) ($question['placement_stimulus_id'] ?? 0) !== (int) $listeningStimulus->id;
                $question['placement_stimulus_id'] = $listeningStimulus->id;
            }
            $question = array_intersect_key($question, array_flip([
                'id', 'prompt', 'question_type', 'assessment_skill', 'target_cefr_level_template_id',
                'placement_stimulus_id', 'answer_config', 'explanation', 'points', 'sort_order', 'options',
            ]));
        }
        unset($question);

        if ($needsQuestionUpdate) {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->putJson("{$base}/admin/placement-tests/{$testId}", ['questions' => $questions])->assertOk();
        }
    }

    private function validReadingFixture(mixed $content): bool
    {
        $blocks = is_array($content) ? ($content['blocks'] ?? null) : null;

        return is_array($blocks) && $blocks !== [] && collect($blocks)->every(fn (array $block): bool => in_array($block['type'] ?? null, ['paragraph', 'heading', 'list'], true)
            && (($block['type'] === 'list' && is_array($block['items'] ?? null) && $block['items'] !== [])
                || (in_array($block['type'], ['paragraph', 'heading'], true) && is_string($block['text'] ?? null) && trim($block['text']) !== ''))
        );
    }

    private function context(): array
    {
        $center = Center::factory()->create();
        $admin = $this->userWithRole($center, 'center_admin');
        $admin->centerMemberships()->firstOrFail()->roles()->attach(Role::query()->where('key', 'assessment_reviewer')->value('id'));
        $student = $this->userWithRole($center, 'student');
        $profile = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $student->id)->firstOrFail();
        $language = Language::factory()->for($center)->create(['code' => 'pl', 'name' => 'Polish']);
        $lower = Level::factory()->for($center)->create(['code' => 'A1', 'level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id')]);
        $upper = Level::factory()->for($center)->create(['code' => 'B1', 'level_template_id' => LevelTemplate::query()->where('code', 'B1')->value('id')]);
        Course::factory()->forCenter($center)->withLanguage($language)->withLevel($lower)->create();
        Course::factory()->forCenter($center)->withLanguage($language)->withLevel($upper)->create();

        return [$center, $admin, $student, $profile, $language, $lower, $upper];
    }

    private function userWithRole(Center $center, string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active']);
        $membership->roles()->attach(Role::query()->where('key', $role)->firstOrFail()->id);
        if ($role === 'student') {
            StudentProfile::factory()->forMembership($membership)->create();
        }

        return $user;
    }

    private function profileWithRole(Center $center, string $role): StudentProfile
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active']);
        $membership->roles()->attach(Role::query()->where('key', $role)->firstOrFail()->id);

        return StudentProfile::factory()->forMembership($membership)->create();
    }

    private function tokenFor(User $user): string
    {
        /** @var JWTGuard $guard */
        $guard = auth('api');

        return $guard->login($user);
    }

    private function definitionPayload(Language $language, Level $lower, Level $upper): array
    {
        return [
            'language_id' => $language->id,
            'title' => 'Placement Test',
            'instructions' => 'Answer all questions.',
            'max_attempts' => 1,
            'scoring_rules' => ['bands' => [
                ['min_score' => 0, 'max_score' => 49.99, 'level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id')],
                ['min_score' => 50, 'max_score' => 100, 'level_template_id' => LevelTemplate::query()->where('code', 'B1')->value('id')],
            ]],
            'blueprint' => [
                'skills' => [
                    'grammar' => ['required' => true, 'min_questions' => 1],
                    'vocabulary' => ['required' => true, 'min_questions' => 1],
                    'reading' => ['required' => true, 'min_questions' => 1],
                    'listening' => ['required' => true, 'min_questions' => 1],
                ],
            ],
            'questions' => array_map(fn (string $skill): array => [
                'prompt' => "Choose the {$skill} answer.",
                'question_type' => 'single_choice',
                'assessment_skill' => $skill,
                'target_cefr_level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id'),
                'points' => $skill === 'grammar' ? 1 : 0.01,
                'options' => [
                    ['option_text' => 'Correct', 'is_correct' => true],
                    ['option_text' => 'Incorrect', 'is_correct' => false],
                ],
            ], ['grammar', 'vocabulary', 'reading', 'listening']),
        ];
    }
}
