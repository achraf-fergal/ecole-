<?php

namespace Tests\Feature\Learning;

use Carbon\Carbon;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\ExerciseAttemptAnswer;
use App\Models\Language;
use App\Models\Level;
use App\Models\LevelTemplate;
use App\Models\PlacementItemReview;
use App\Models\PlacementMediaAsset;
use App\Models\PlacementPilotRun;
use App\Models\PlacementStimulus;
use App\Models\PlacementTest;
use App\Models\PlacementTestRevision;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestResult;
use App\Models\QuestionOption;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\PlacementPilotAnalyticsService;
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

    public function test_assignment_access_policy_is_grouped_editable_per_student_and_revocable(): void
    {
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        $secondProfile = $this->profileWithRole($center, 'student');
        $test = $this->createPublishedTest($center, $admin, $language, $lower, $upper);
        $base = "/api/centers/{$center->slug}";
        $timezone = $center->timezone ?: 'UTC';
        $this->travelTo(Carbon::parse('2027-01-02 09:25:00', $timezone)->utc());

        // Issue tokens after time travel so the short-lived JWTs are not expired at request time.
        $adminToken = $this->tokenFor($admin);
        $firstStudentToken = $this->tokenFor($student);
        $secondStudentToken = $this->tokenFor($secondProfile->user);

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", [
                'student_profile_id' => $profile->id,
            ])->assertUnprocessable();

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments/bulk", [
                'student_profile_ids' => [$profile->id],
            ])->assertUnprocessable();

        $bulk = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments/bulk", [
                'student_profile_ids' => [$profile->id, $secondProfile->id],
                'max_attempts' => 3,
                'access_starts_at' => '2027-01-02T08:00',
                'access_ends_at' => '2027-01-02T12:00',
            ])->assertOk();

        $this->assertSame(2, $bulk->json('data.created_count'));
        $this->assertSame(3, $bulk->json('data.assignments.0.max_attempts'));
        $this->assertSame('2027-01-02T08:00', $bulk->json('data.assignments.0.access_starts_at_local'));
        $this->assertSame('2027-01-02T12:00', $bulk->json('data.assignments.0.access_ends_at_local'));

        $assignments = collect($bulk->json('data.assignments'))->keyBy('student_profile_id');
        $firstAssignmentId = (int) $assignments[$profile->id]['id'];
        $secondAssignmentId = (int) $assignments[$secondProfile->id]['id'];

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("{$base}/admin/placement-tests/{$test->id}/assignments/{$firstAssignmentId}", [
                'max_attempts' => 4,
                'access_starts_at' => '2027-01-02T09:30',
                'access_ends_at' => '2027-01-02T13:00',
            ])->assertOk()
            ->assertJsonPath('data.max_attempts', 4)
            ->assertJsonPath('data.access_starts_at_local', '2027-01-02T09:30')
            ->assertJsonPath('data.access_ends_at_local', '2027-01-02T13:00');

        $roster = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("{$base}/admin/placement-tests/{$test->id}/assignments")->assertOk();
        $second = collect($roster->json('data'))->firstWhere('id', $secondAssignmentId);
        $this->assertSame(3, $second['max_attempts'], 'Editing one student must not change the group policy for another student.');
        $this->assertSame('2027-01-02T08:00', $second['access_starts_at_local']);
        $this->assertSame('2027-01-02T12:00', $second['access_ends_at_local']);

        $this->withHeader('Authorization', "Bearer {$firstStudentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$firstAssignmentId}/attempts")->assertStatus(409);
        $this->travelTo(Carbon::parse('2027-01-02 09:30:00', $timezone)->utc());
        $this->withHeader('Authorization', "Bearer {$firstStudentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$firstAssignmentId}/attempts")->assertCreated();

        $secondStarted = $this->withHeader('Authorization', "Bearer {$secondStudentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$secondAssignmentId}/attempts")->assertCreated();
        $secondAttemptId = (int) $secondStarted->json('data.id');

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments/{$secondAssignmentId}/revoke")
            ->assertOk()
            ->assertJsonPath('data.access_status', 'revoked');

        // Revocation does not destroy an active attempt; the learner can finish it.
        $this->withHeader('Authorization', "Bearer {$secondStudentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$secondAssignmentId}/attempts")
            ->assertOk()->assertJsonPath('data.id', $secondAttemptId);

        $attempt = ExerciseAttempt::query()->with('answers')->findOrFail($secondAttemptId);
        $answers = $attempt->answers->map(fn (ExerciseAttemptAnswer $answer): array => [
            'question_id' => $answer->question_id,
            'selected_option_id' => $answer->correct_option_id_snapshot,
        ])->all();
        $this->withHeader('Authorization', "Bearer {$secondStudentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$secondAssignmentId}/attempts/{$secondAttemptId}/submit", [
                'answers' => $answers,
            ])->assertOk();

        $this->assertDatabaseHas('placement_test_assignments', [
            'id' => $secondAssignmentId,
            'revoked_by_user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('exercise_attempts', [
            'id' => $secondAttemptId,
            'status' => ExerciseAttempt::STATUS_GRADED,
        ]);
        $this->withHeader('Authorization', "Bearer {$secondStudentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$secondAssignmentId}/attempts")->assertForbidden();

        // Regranting uses the same assignment record but replaces its access policy.
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("{$base}/admin/placement-tests/{$test->id}/assignments/{$secondAssignmentId}", [
                'max_attempts' => 4,
                'access_starts_at' => '2027-01-02T09:00',
                'access_ends_at' => '2027-01-02T13:00',
            ])->assertOk()
            ->assertJsonPath('data.access_status', 'available')
            ->assertJsonPath('data.max_attempts', 4);

        $this->withHeader('Authorization', "Bearer {$secondStudentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$secondAssignmentId}/attempts")
            ->assertCreated();
    }

    public function test_blueprint_v2_approves_exact_skill_cefr_task_response_and_stimulus_cells(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $token = $this->tokenFor($admin);
        $payload = $this->blueprintV2Payload($language, $lowerLevel, $upperLevel);

        $created = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/admin/placement-tests", $payload)
            ->assertCreated();

        $testId = (int) $created->json('data.id');
        $this->ensurePublicationStimulusFixtures($base, $testId, $token);
        $revisionId = (int) $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/admin/placement-tests/{$testId}")
            ->assertOk()->json('data.draft_revision.id');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/revisions/{$revisionId}/approve")
            ->assertForbidden();
        $this->assertNull(PlacementTestRevision::query()->findOrFail($revisionId)->approved_at, 'A creator cannot approve their own draft revision.');

        $reviewerToken = $this->independentReviewerToken($center);
        $this->withHeader('Authorization', "Bearer {$reviewerToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/revisions/{$revisionId}/approve")
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', PlacementTest::STATUS_PUBLISHED);
    }

    public function test_current_revision_editor_is_recorded_and_cannot_approve_their_own_revision(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $payload = $this->blueprintV2Payload($language, $lowerLevel, $upperLevel);

        $created = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $payload)
            ->assertCreated();
        $testId = (int) $created->json('data.id');
        $this->ensurePublicationStimulusFixtures($base, $testId, $adminToken);

        $editor = $this->independentReviewer($center);
        $editorToken = $this->tokenFor($editor);
        $this->withHeader('Authorization', "Bearer {$editorToken}")
            ->putJson("{$base}/admin/placement-tests/{$testId}", ['title' => 'Revision authored by a second administrator'])
            ->assertOk();

        $revisionId = (int) PlacementTest::query()->findOrFail($testId)->draft_revision_id;
        $revision = PlacementTestRevision::query()->findOrFail($revisionId);
        $this->assertSame((int) $editor->id, (int) $revision->created_by_user_id, 'The immutable revision records the actual editor, not just the original test creator.');
        try {
            $revision->update(['created_by_user_id' => $admin->id]);
            $this->fail('A revision author must not be mutable after creation.');
        } catch (\LogicException $exception) {
            $this->assertSame('Placement revision authorship is immutable.', $exception->getMessage());
        }

        $this->withHeader('Authorization', "Bearer {$editorToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/revisions/{$revisionId}/approve")
            ->assertForbidden();
        $this->assertNull($revision->fresh()->approved_at, 'A rejected self-approval leaves the revision unapproved.');

        // The original creator did not author this revision and may review it.
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/revisions/{$revisionId}/approve")
            ->assertOk();
    }

    public function test_blueprint_v2_rejects_cefr_task_and_exact_count_mismatches(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $token = $this->tokenFor($admin);
        $reviewerToken = $this->independentReviewerToken($center);
        $invalidCells = [
            ['cefr_code' => 'B1'],
            ['task_type' => 'gap_fill'],
            ['target_count' => 2],
        ];

        foreach ($invalidCells as $override) {
            $payload = $this->blueprintV2Payload($language, $lowerLevel, $upperLevel);
            $payload['blueprint']['cells'][0] = array_merge($payload['blueprint']['cells'][0], $override);
            if (($override['task_type'] ?? null) === 'gap_fill') {
                $payload['blueprint']['cells'][0]['question_type'] = 'fill_in_the_blanks';
            }

            $created = $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson("{$base}/admin/placement-tests", $payload)
                ->assertCreated();

            $testId = (int) $created->json('data.id');
            $this->ensurePublicationStimulusFixtures($base, $testId, $token);
            $revisionId = (int) $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson("{$base}/admin/placement-tests/{$testId}")
                ->assertOk()->json('data.draft_revision.id');

            $this->withHeader('Authorization', "Bearer {$reviewerToken}")
                ->postJson("{$base}/admin/placement-tests/{$testId}/revisions/{$revisionId}/approve")
                ->assertUnprocessable();
        }
    }

    public function test_blueprint_v2_rejects_incompatible_task_and_response_type_pairs(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $payload = $this->blueprintV2Payload($language, $lowerLevel, $upperLevel);
        $payload['blueprint']['cells'][0]['question_type'] = 'true_false';

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['blueprint.cells.0.question_type']);
    }

    public function test_blueprint_v2_allows_incomplete_draft_but_blocks_approval_until_cells_are_finalized(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $token = $this->tokenFor($admin);
        $reviewerToken = $this->independentReviewerToken($center);
        $payload = $this->definitionPayload($language, $lowerLevel, $upperLevel);
        $payload['blueprint']['version'] = 2;
        $payload['blueprint']['cells'] = [];

        $created = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/admin/placement-tests", $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');

        $testId = (int) $created->json('data.id');
        $revisionId = (int) PlacementTest::query()->findOrFail($testId)->draft_revision_id;

        $this->withHeader('Authorization', "Bearer {$reviewerToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/revisions/{$revisionId}/approve")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['blueprint.cells']);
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
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ->assertJsonMissingPath('test.questions.0.item_author_user_id')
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
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentId}")
            ->assertOk()
            ->assertJsonPath('latest_result.review_status', PlacementTestResult::REVIEW_PENDING)
            ->assertJsonPath('latest_result.confirmed_level', null)
            ->assertJsonPath('latest_result.performance_summary', null)
            ->assertJsonMissingPath('latest_result.skill_scores')
            ->assertJsonMissingPath('latest_result.total_score');

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("{$base}/admin/placement-tests/{$testId}/results")
            ->assertOk()->assertJsonPath('data.0.total_score', 1)
            ->assertJsonPath('data.0.overall_percentage', 25)
            ->assertJsonPath('data.0.skill_scores.grammar.percentage', 100)
            ->assertJsonPath('data.0.skill_scores.grammar.weight_percentage', 25)
            ->assertJsonPath('data.0.skill_score_spread_percentage_points', 100)
            ->assertJsonPath('data.0.recommended_level.id', LevelTemplate::query()->where('code', 'A1')->value('id'));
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
                'review_note' => 'Reviewed after weighted score calculation.',
                'confirmed_center_level_id' => $confirmedCenterLevel->id,
            ])->assertOk()->assertJsonPath('data.review_status', PlacementTestResult::REVIEW_CONFIRMED)
            ->assertJsonPath('data.confirmed_level.code', 'A1')
            ->assertJsonPath('data.confirmed_center_level.id', $confirmedCenterLevel->id)
            ->assertJsonPath('data.review_note', 'Reviewed after weighted score calculation.');
        $reviewedResult = PlacementTestResult::query()->findOrFail($resultId);
        $this->assertSame($admin->id, $reviewedResult->reviewed_by_user_id);
        $this->assertNotNull($reviewedResult->reviewed_at);
        $this->assertSame('Reviewed after weighted score calculation.', $reviewedResult->review_note);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentId}")
            ->assertOk()
            ->assertJsonPath('latest_result.review_status', PlacementTestResult::REVIEW_CONFIRMED)
            ->assertJsonPath('latest_result.confirmed_level.code', 'A1')
            ->assertJsonPath('latest_result.confirmed_center_level.id', $confirmedCenterLevel->id)
            ->assertJsonMissingPath('latest_result.recommended_level')
            ->assertJsonMissingPath('latest_result.skill_scores')
            ->assertJsonPath('latest_result.performance_summary.overall_percentage', 25)
            ->assertJsonPath('latest_result.performance_summary.skills.grammar.points_earned', 1)
            ->assertJsonPath('latest_result.performance_summary.skills.grammar.points_available', 1)
            ->assertJsonPath('latest_result.performance_summary.skills.grammar.percentage', 100)
            ->assertJsonPath('latest_result.performance_summary.skills.vocabulary.points_earned', 0)
            ->assertJsonPath('latest_result.performance_summary.skills.vocabulary.points_available', 0.01)
            ->assertJsonPath('latest_result.performance_summary.skills.vocabulary.percentage', 0)
            ->assertJsonPath('latest_result.performance_summary.skills.reading.points_available', 0.01)
            ->assertJsonPath('latest_result.performance_summary.skills.reading.percentage', 0)
            ->assertJsonPath('latest_result.performance_summary.skills.listening.points_available', 0.01)
            ->assertJsonPath('latest_result.performance_summary.skills.listening.percentage', 0)
            ->assertJsonMissingPath('latest_result.performance_summary.skills.grammar.weight_percentage')
            ->assertJsonMissingPath('latest_result.review_note')
            ->assertJsonMissingPath('latest_result.scoring_rules_snapshot');
        $this->assertSame(0, Enrollment::query()->where('center_id', $center->id)->where('student_profile_id', $profile->id)->count());

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts", [])
            ->assertUnprocessable();
    }

    public function test_controlled_pilot_is_revision_pinned_center_scoped_and_item_reviews_are_append_only(): void
    {
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        [$otherCenter, $otherAdmin] = array_slice($this->context(), 0, 2);
        $test = $this->createPublishedTest($center, $admin, $language, $lower, $upper);
        $revision = $test->publishedRevision()->firstOrFail();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $created = $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$test->id}/pilot-runs", [
            'revision_id' => $revision->id, 'name' => 'A1 teacher-check pilot', 'purpose' => 'Compare diagnostic recommendations with teacher estimates.', 'target_population_notes' => 'Existing students with teacher-estimated levels.',
        ])->assertCreated()->assertJsonPath('data.revision_id', $revision->id);
        $runId = (int) $created->json('data.id');
        $assignment = $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])->assertCreated();
        $assignmentId = (int) $assignment->json('data.id');
        $foreignAdminToken = $this->tokenFor($otherAdmin);
        $foreignBase = "/api/centers/{$otherCenter->slug}";
        $this->withHeader('Authorization', "Bearer {$foreignAdminToken}")->getJson("{$foreignBase}/admin/placement-pilots/{$runId}")->assertNotFound();

        $questionId = (int) $revision->questions_snapshot[0]['id'];
        $checklist = array_fill_keys(['target_alignment', 'objective_alignment', 'linguistic_clarity', 'answer_key', 'distractors', 'fairness_accessibility', 'stimulus_rights_quality'], 'satisfied');
        $reviewUrl = "{$base}/admin/placement-tests/{$test->id}/revisions/{$revision->id}/item-reviews";
        $firstReviewer = $this->userWithRole($center, 'center_admin');
        $firstReviewer->centerMemberships()->firstOrFail()->roles()->attach(Role::query()->where('key', 'assessment_reviewer')->value('id'));
        $firstReviewerToken = $this->tokenFor($firstReviewer);
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson($reviewUrl, [
            'question_id' => $questionId, 'stage' => 'pre_pilot', 'round' => 1, 'decision' => 'approved_for_pilot',
            'note' => 'An item author must not review their own question.', 'checklist' => $checklist,
        ])->assertForbidden();
        $invalidChecklist = $checklist;
        $invalidChecklist['answer_key'] = 'needs_attention';
        $this->withHeader('Authorization', 'Bearer '.$firstReviewerToken)->postJson($reviewUrl, [
            'question_id' => $questionId, 'stage' => 'pre_pilot', 'round' => 1, 'decision' => 'approved_for_pilot',
            'note' => 'This approval must be rejected because a required criterion is unresolved.', 'checklist' => $invalidChecklist,
        ])->assertUnprocessable();
        $invalidDistractors = $checklist;
        $invalidDistractors['distractors'] = 'needs_attention';
        $this->withHeader('Authorization', 'Bearer '.$firstReviewerToken)->postJson($reviewUrl, [
            'question_id' => $questionId, 'stage' => 'pre_pilot', 'round' => 1, 'decision' => 'approved_for_pilot',
            'note' => 'This approval must be rejected because distractors are unresolved.', 'checklist' => $invalidDistractors,
        ])->assertUnprocessable();
        $adminOnly = $this->userWithRole($center, 'center_admin');
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($adminOnly))->postJson($reviewUrl, [
            'question_id' => $questionId, 'stage' => 'pre_pilot', 'round' => 1, 'decision' => 'approved_for_pilot', 'checklist' => $checklist,
        ])->assertForbidden();
        $secondReviewer = $this->userWithRole($center, 'center_admin');
        $secondReviewer->centerMemberships()->firstOrFail()->roles()->attach(Role::query()->where('key', 'assessment_reviewer')->value('id'));
        $review = null;
        foreach ($revision->questions_snapshot as $question) {
            $response = $this->withHeader('Authorization', 'Bearer '.$firstReviewerToken)->postJson($reviewUrl, [
                'question_id' => $question['id'], 'stage' => 'pre_pilot', 'round' => 1, 'decision' => 'approved_for_pilot', 'note' => 'Key and distractors verified.', 'checklist' => $checklist,
            ])->assertCreated()->assertJsonPath('data.revision_id', $revision->id);
            if ((int) $question['id'] === $questionId) {
                $review = $response;
            }
        }
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("{$base}/admin/placement-pilots/{$runId}", ['status' => PlacementPilotRun::OPEN])->assertStatus(409);
        $secondReviewerToken = $this->tokenFor($secondReviewer);
        foreach ($revision->questions_snapshot as $question) {
            $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, [
                'question_id' => $question['id'], 'stage' => 'pre_pilot', 'round' => 1, 'decision' => 'approved_for_pilot',
                'note' => 'Second independent reviewer approved the item.', 'checklist' => $checklist,
            ])->assertCreated();
        }

        // A later non-approval from one of the two reviewers invalidates that reviewer's earlier approval.
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, [
            'question_id' => $questionId, 'stage' => 'pre_pilot', 'round' => 2, 'decision' => 'needs_revision',
            'note' => 'The latest review supersedes the earlier approval.', 'checklist' => $checklist,
        ])->assertCreated();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("{$base}/admin/placement-pilots/{$runId}", ['status' => PlacementPilotRun::OPEN])->assertStatus(409);

        // A new approval from that same reviewer restores the two-person approval quorum.
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, [
            'question_id' => $questionId, 'stage' => 'pre_pilot', 'round' => 3, 'decision' => 'approved_for_pilot',
            'note' => 'The issue was resolved and the item is approved.', 'checklist' => $checklist,
        ])->assertCreated();
        $this->assertDatabaseHas('placement_item_reviews', ['id' => $review->json('data.id'), 'center_id' => $center->id, 'placement_test_revision_id' => $revision->id, 'question_id' => $questionId]);
        try {
            PlacementPilotRun::query()->findOrFail($runId)->update(['status' => PlacementPilotRun::CLOSED, 'closed_at' => now()]);
            $this->fail('A draft pilot run must not transition directly to closed.');
        } catch (\LogicException) {
            $this->assertSame(PlacementPilotRun::DRAFT, PlacementPilotRun::query()->findOrFail($runId)->status);
        }
        try {
            PlacementPilotRun::query()->findOrFail($runId)->update(['status' => PlacementPilotRun::OPEN]);
            $this->fail('Opening a pilot run requires started_at.');
        } catch (\LogicException) {
            $this->assertSame(PlacementPilotRun::DRAFT, PlacementPilotRun::query()->findOrFail($runId)->status);
        }
        $this->withHeader('Authorization', "Bearer {$adminToken}")->patchJson("{$base}/admin/placement-pilots/{$runId}", ['status' => PlacementPilotRun::OPEN])->assertOk();
        try {
            PlacementPilotRun::query()->findOrFail($runId)->update(['status' => PlacementPilotRun::DRAFT]);
            $this->fail('An open pilot run cannot transition backwards to draft.');
        } catch (\LogicException) {
            $this->assertSame(PlacementPilotRun::OPEN, PlacementPilotRun::query()->findOrFail($runId)->status);
        }
        $this->withHeader('Authorization', 'Bearer '.$firstReviewerToken)->postJson($reviewUrl, [
            'question_id' => $questionId, 'stage' => 'pre_pilot', 'round' => 2, 'decision' => 'approved_for_pilot', 'note' => 'Too late.', 'checklist' => $checklist,
        ])->assertStatus(409);
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-pilots/{$runId}/assignments", ['assignment_ids' => [$assignmentId]])->assertOk()->assertJsonPath('data.linked_count', 1);
        $this->assertSame($runId, (int) PlacementTestAssignment::query()->findOrFail($assignmentId)->placement_pilot_run_id);
        $otherTest = $this->createPublishedTest($center, $admin, $language, $lower, $upper);
        $otherAssignment = app(PlacementTestService::class)->assign($center, $otherTest, $profile, $admin, null);
        $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-pilots/{$runId}/assignments", ['assignment_ids' => [$otherAssignment->id]])->assertUnprocessable();
        $this->assertNull($otherAssignment->fresh()->placement_pilot_run_id);
        $postReview = [
            'question_id' => $questionId, 'stage' => 'post_pilot', 'round' => 1, 'decision' => 'retain', 'note' => 'Fixture is not piloted yet.', 'checklist' => $checklist,
        ];
        $this->withHeader('Authorization', 'Bearer '.$firstReviewerToken)->postJson($reviewUrl, $postReview)->assertStatus(409);
        $placements = app(PlacementTestService::class);
        $attempt = $placements->start($student, $center, PlacementTestAssignment::query()->findOrFail($assignmentId));
        $answers = $attempt->answers->map(fn (ExerciseAttemptAnswer $answer): array => ['question_id' => $answer->question_id, 'selected_option_id' => $answer->correct_option_id_snapshot])->all();
        $placements->submit($student, $center, PlacementTestAssignment::query()->findOrFail($assignmentId), (int) $attempt->id, $answers);
        $this->withHeader('Authorization', 'Bearer '.$firstReviewerToken)->postJson($reviewUrl, $postReview)->assertStatus(409);
        $this->withHeader('Authorization', "Bearer {$adminToken}")->patchJson("{$base}/admin/placement-pilots/{$runId}", ['status' => PlacementPilotRun::CLOSED])->assertOk();
        $this->withHeader('Authorization', 'Bearer '.$firstReviewerToken)->postJson($reviewUrl, $postReview)->assertCreated();
        $postReview['round'] = 2;
        $postReview['decision'] = 'revise';
        $this->withHeader('Authorization', 'Bearer '.$firstReviewerToken)->postJson($reviewUrl, $postReview)->assertCreated();
        $coverageRows = app(PlacementPilotAnalyticsService::class)->coverage((int) $center->id);
        $item = $revision->questions_snapshot[0];
        $cell = collect($coverageRows['rows'])->first(fn (array $row): bool => $row['revision_id'] === (int) $revision->id && $row['skill'] === $item['assessment_skill'] && $row['cefr_code'] === ($item['target_cefr_code'] ?? 'A1'));
        $this->assertSame(0, $cell['retained_count'], 'A later revise decision supersedes the same reviewer’s earlier retain decision.');
        $postReview['round'] = 1;
        $postReview['decision'] = 'retain';
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($secondReviewer))->postJson($reviewUrl, $postReview)->assertCreated();
        $coverageRows = app(PlacementPilotAnalyticsService::class)->coverage((int) $center->id);
        $cell = collect($coverageRows['rows'])->first(fn (array $row): bool => $row['revision_id'] === (int) $revision->id && $row['skill'] === $item['assessment_skill'] && $row['cefr_code'] === ($item['target_cefr_code'] ?? 'A1'));
        $this->assertSame(0, $cell['retained_count'], 'Conflicting latest reviewer decisions do not retain an item.');
        $postReview['round'] = 3;
        $this->withHeader('Authorization', 'Bearer '.$firstReviewerToken)->postJson($reviewUrl, $postReview)->assertCreated();
        $coverageRows = app(PlacementPilotAnalyticsService::class)->coverage((int) $center->id);
        $cell = collect($coverageRows['rows'])->first(fn (array $row): bool => $row['revision_id'] === (int) $revision->id && $row['skill'] === $item['assessment_skill'] && $row['cefr_code'] === ($item['target_cefr_code'] ?? 'A1'));
        $this->assertSame(1, $cell['retained_count'], 'The item is retained once every reviewer’s latest decision is retain.');
        $emptyCell = collect($coverageRows['rows'])->first(fn (array $row): bool => $row['revision_id'] === (int) $revision->id && $row['skill'] === 'grammar' && $row['cefr_code'] === 'C2');
        $this->assertSame(0, $emptyCell['question_count']);
        $this->assertFalse($emptyCell['piloted']);
        $this->assertSame(8, PlacementItemReview::query()->forCenter((int) $center->id)->where('question_id', $questionId)->count());
        $this->expectException(\LogicException::class);
        PlacementItemReview::query()->firstOrFail()->update(['note' => 'mutated']);
    }

    public function test_pilot_report_and_coverage_require_assessment_reviewer_role(): void
    {
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        $otherCenter = Center::factory()->create();
        $otherReviewer = $this->userWithRole($otherCenter, 'center_admin');
        $otherReviewer->centerMemberships()->firstOrFail()->roles()->attach(
            Role::query()->where('key', 'assessment_reviewer')->value('id')
        );
        $adminOnly = $this->userWithRole($center, 'center_admin');

        $test = $this->createPublishedTest($center, $admin, $language, $lower, $upper);
        $revision = $test->publishedRevision()->firstOrFail();
        $base = "/api/centers/{$center->slug}";
        $reviewerToken = $this->tokenFor($admin);
        $adminOnlyToken = $this->tokenFor($adminOnly);
        $otherReviewerToken = $this->tokenFor($otherReviewer);

        $runId = (int) $this->withHeader('Authorization', "Bearer {$adminOnlyToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/pilot-runs", [
                'revision_id' => $revision->id,
                'name' => 'Reviewer access run',
                'purpose' => 'Verify report and coverage access control.',
            ])->assertCreated()->json('data.id');

        // Ordinary center_admin is forbidden from answer-key pilot report and coverage.
        $this->withHeader('Authorization', "Bearer {$adminOnlyToken}")
            ->getJson("{$base}/admin/placement-pilots/{$runId}")
            ->assertForbidden();
        $this->withHeader('Authorization', "Bearer {$adminOnlyToken}")
            ->getJson("{$base}/admin/placement-pilot-coverage")
            ->assertForbidden();

        // Active center_admin + assessment_reviewer in the same center succeeds.
        $this->withHeader('Authorization', "Bearer {$reviewerToken}")
            ->getJson("{$base}/admin/placement-pilots/{$runId}")
            ->assertOk();
        $this->withHeader('Authorization', "Bearer {$reviewerToken}")
            ->getJson("{$base}/admin/placement-pilot-coverage")
            ->assertOk();

        // Another center's reviewer cannot access this center's pilot report.
        $this->withHeader('Authorization', "Bearer {$otherReviewerToken}")
            ->getJson("/api/centers/{$otherCenter->slug}/admin/placement-pilots/{$runId}")
            ->assertNotFound();
        $this->withHeader('Authorization', "Bearer {$otherReviewerToken}")
            ->getJson("{$base}/admin/placement-pilots/{$runId}")
            ->assertForbidden();
    }

    public function test_closed_pilot_blocks_new_starts_allows_resume_and_gates_post_pilot_review_and_rounds(): void
    {
        [$center, $admin, $studentStarted, $profileStarted, $language, $lower, $upper] = $this->context();
        $studentUnstarted = $this->userWithRole($center, 'student');
        $profileUnstarted = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $studentUnstarted->id)->firstOrFail();
        $studentOutside = $this->userWithRole($center, 'student');
        $profileOutside = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $studentOutside->id)->firstOrFail();

        $test = $this->createPublishedTest($center, $admin, $language, $lower, $upper);
        $revision = $test->publishedRevision()->firstOrFail();
        $base = "/api/centers/{$center->slug}";
        $adminToken = $this->tokenFor($admin);
        $secondReviewer = $this->userWithRole($center, 'center_admin');
        $secondReviewer->centerMemberships()->firstOrFail()->roles()->attach(Role::query()->where('key', 'assessment_reviewer')->value('id'));
        $secondReviewerToken = $this->tokenFor($secondReviewer);
        $thirdReviewer = $this->userWithRole($center, 'center_admin');
        $thirdReviewer->centerMemberships()->firstOrFail()->roles()->attach(Role::query()->where('key', 'assessment_reviewer')->value('id'));
        $thirdReviewerToken = $this->tokenFor($thirdReviewer);
        $checklist = array_fill_keys(['target_alignment', 'objective_alignment', 'linguistic_clarity', 'answer_key', 'distractors', 'fairness_accessibility', 'stimulus_rights_quality'], 'satisfied');
        $reviewUrl = "{$base}/admin/placement-tests/{$test->id}/revisions/{$revision->id}/item-reviews";
        $questionId = (int) $revision->questions_snapshot[0]['id'];

        foreach ($revision->questions_snapshot as $question) {
            $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson($reviewUrl, [
                'question_id' => $question['id'],
                'stage' => 'pre_pilot',
                'round' => 1,
                'decision' => 'approved_for_pilot',
                'note' => 'The test creator authored this direct question.',
                'checklist' => $checklist,
            ])->assertForbidden();
            $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, [
                'question_id' => $question['id'], 'stage' => 'pre_pilot', 'round' => 1, 'decision' => 'approved_for_pilot',
                'note' => 'First independent reviewer approved the item.', 'checklist' => $checklist,
            ])->assertCreated();
            $this->withHeader('Authorization', 'Bearer '.$thirdReviewerToken)->postJson($reviewUrl, [
                'question_id' => $question['id'], 'stage' => 'pre_pilot', 'round' => 1, 'decision' => 'approved_for_pilot',
                'note' => 'Second independent reviewer approved the item.', 'checklist' => $checklist,
            ])->assertCreated();
        }

        $runA = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/pilot-runs", [
                'revision_id' => $revision->id,
                'name' => 'Pilot Run A',
                'purpose' => 'Test closed-run start gate.',
            ])->assertCreated()->json('data.id');
        $runB = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/pilot-runs", [
                'revision_id' => $revision->id,
                'name' => 'Pilot Run B',
                'purpose' => 'Verify post-pilot review waits for all open runs.',
            ])->assertCreated()->json('data.id');

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("{$base}/admin/placement-pilots/{$runA}", ['status' => PlacementPilotRun::OPEN])->assertOk();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("{$base}/admin/placement-pilots/{$runB}", ['status' => PlacementPilotRun::OPEN])->assertOk();

        $placements = app(PlacementTestService::class);
        $assignmentStarted = $placements->assign($center, $test, $profileStarted, $admin, null);
        $assignmentUnstarted = $placements->assign($center, $test, $profileUnstarted, $admin, null);
        $assignmentOutside = $placements->assign($center, $test, $profileOutside, $admin, null);

        // Link assignments in reverse ID order to exercise deterministic ordering.
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-pilots/{$runA}/assignments", [
                'assignment_ids' => [$assignmentUnstarted->id, $assignmentStarted->id],
            ])->assertOk()->assertJsonPath('data.linked_count', 2);

        // 1. Open run: linked student may start.
        $startedAttempt = $placements->start($studentStarted, $center, $assignmentStarted->fresh());
        $this->assertSame(ExerciseAttempt::STATUS_IN_PROGRESS, $startedAttempt->status);

        // 2. Close Run A: unstarted linked assignment cannot start (409).
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("{$base}/admin/placement-pilots/{$runA}", ['status' => PlacementPilotRun::CLOSED])->assertOk();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($studentUnstarted))
            ->postJson("{$base}/placement-tests/assignments/{$assignmentUnstarted->id}/attempts")
            ->assertStatus(409);

        // 3. Close Run A: existing in-progress attempt can still resume.
        $resumed = $placements->start($studentStarted, $center, $assignmentStarted->fresh());
        $this->assertSame($startedAttempt->id, $resumed->id);

        // 4. Assignment outside any pilot run remains unaffected.
        $outsideAttempt = $placements->start($studentOutside, $center, $assignmentOutside->fresh());
        $this->assertSame(ExerciseAttempt::STATUS_IN_PROGRESS, $outsideAttempt->status);

        // Post-pilot review blocked while Run B is still open AND while Run A has in-progress attempt.
        $postReview = [
            'question_id' => $questionId,
            'stage' => 'post_pilot',
            'round' => 1,
            'decision' => 'retain',
            'note' => 'Post-pilot evaluation.',
            'checklist' => $checklist,
        ];
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, $postReview)->assertStatus(409);

        // Close Run B -> still blocked because startedAttempt in Run A is in progress.
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->patchJson("{$base}/admin/placement-pilots/{$runB}", ['status' => PlacementPilotRun::CLOSED])->assertOk();
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, $postReview)->assertStatus(409);

        // Submit the in-progress attempt after closure -> unstarted assignment in Run A does not block review.
        $answers = $startedAttempt->answers->map(fn (ExerciseAttemptAnswer $answer): array => [
            'question_id' => $answer->question_id,
            'selected_option_id' => $answer->correct_option_id_snapshot,
        ])->all();
        $placements->submit($studentStarted, $center, $assignmentStarted->fresh(), (int) $startedAttempt->id, $answers);

        // Now post-pilot review round 1 succeeds.
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, $postReview)->assertCreated();

        // Monotonic rounds: equal or lower round returns 409; higher round succeeds.
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, [...$postReview, 'round' => 1, 'decision' => 'revise'])->assertStatus(409);
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, [...$postReview, 'round' => 2, 'decision' => 'revise'])->assertCreated();
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, [...$postReview, 'round' => 1, 'decision' => 'retire'])->assertStatus(409);
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, [...$postReview, 'round' => 2, 'decision' => 'retire'])->assertStatus(409);
        $this->withHeader('Authorization', 'Bearer '.$secondReviewerToken)->postJson($reviewUrl, [...$postReview, 'round' => 3, 'decision' => 'retain'])->assertCreated();
    }

    public function test_pilot_report_uses_attempt_and_option_snapshots_and_separates_incomplete_attempts(): void
    {
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $payload = $this->definitionPayload($language, $lower, $upper);
        $payload['max_attempts'] = 3;
        $payload['questions'][1]['question_type'] = 'multiple_select';
        $payload['questions'][1]['options'][1]['is_correct'] = true;
        $extraGrammar = $payload['questions'][0];
        $extraGrammar['prompt'] = 'Second grammar item for corrected item-rest analysis.';
        $payload['questions'][] = $extraGrammar;
        $created = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))->postJson("{$base}/admin/placement-tests", $payload)->assertCreated();
        $test = PlacementTest::query()->findOrFail($created->json('data.id'));
        $this->publishTest($base, (int) $test->id, $this->tokenFor($admin))->assertOk();
        $test->refresh();
        $revision = $test->publishedRevision()->firstOrFail();
        $run = PlacementPilotRun::query()->create(['center_id' => $center->id, 'placement_test_id' => $test->id, 'placement_test_revision_id' => $revision->id, 'created_by_user_id' => $admin->id, 'name' => 'Fixture pilot', 'purpose' => 'Verify snapshot statistics.', 'status' => PlacementPilotRun::DRAFT]);
        $run->update(['status' => PlacementPilotRun::OPEN, 'started_at' => now()]);
        $placements = app(PlacementTestService::class);
        $profiles = [$profile, $this->profileWithRole($center, 'student'), $this->profileWithRole($center, 'student'), $this->profileWithRole($center, 'student')];
        $firstItemScores = [1.0, 0.5, 0.0, 0.0];
        $restItemScores = [1.0, 0.0, 1.0, 0.0];
        $firstAttempt = null;
        foreach ($profiles as $index => $studentProfile) {
            $assignment = $placements->assign($center, $test, $studentProfile, $admin, null);
            $assignment->update(['placement_pilot_run_id' => $run->id]);
            $attempt = $placements->start($studentProfile->user, $center, $assignment);
            $grammarAnswers = $attempt->answers->where('assessment_skill_snapshot', 'grammar')->values();
            foreach ($grammarAnswers as $grammarIndex => $answer) {
                $awarded = $grammarIndex === 0 ? $firstItemScores[$index] : $restItemScores[$index];
                $correctId = (int) $answer->correct_option_id_snapshot;
                $wrongId = (int) collect($answer->options_snapshot)->first(fn (array $option): bool => (int) $option['id'] !== $correctId)['id'];
                $answer->update(['selected_option_id' => $awarded > 0 ? $correctId : $wrongId, 'points_awarded' => $awarded, 'is_correct' => $awarded === 1.0]);
            }
            $attempt->update(['status' => ExerciseAttempt::STATUS_GRADED, 'submitted_at' => now()->addSeconds($index), 'percentage' => 50]);
            if ($index === 0) {
                $firstAttempt = $attempt->fresh('answers');
            }
        }

        $firstGrammarAnswer = $firstAttempt->answers->first(fn ($answer): bool => $answer->assessment_skill_snapshot === 'grammar');
        $firstGrammarAnswer->update(['correct_option_id_snapshot' => $firstGrammarAnswer->options_snapshot[1]['id'], 'correct_option_ids_snapshot' => []]);
        $firstVocabularyAnswer = $firstAttempt->answers->first(fn ($answer): bool => $answer->assessment_skill_snapshot === 'vocabulary');
        $firstVocabularyAnswer->update([
            'correct_option_id_snapshot' => null,
            'correct_option_ids_snapshot' => [(int) $firstVocabularyAnswer->options_snapshot[1]['id']],
        ]);
        QuestionOption::query()->whereKey($firstGrammarAnswer->options_snapshot[0]['id'])->update(['option_text' => 'Changed after attempts were recorded.']);

        $retake = $firstAttempt->replicate();
        $retake->attempt_number = 5;
        $retake->submission_fingerprint = null;
        $retake->submitted_at = $firstAttempt->submitted_at->copy()->addMinute();
        $retake->save();
        foreach ($firstAttempt->answers as $answer) {
            $retakeAnswer = $answer->replicate();
            $retakeAnswer->exercise_attempt_id = $retake->id;
            $retakeAnswer->points_awarded = 0;
            $retakeAnswer->is_correct = false;
            $retakeAnswer->save();
        }
        $incompleteProfile = $this->profileWithRole($center, 'student');
        $incompleteAssignment = $placements->assign($center, $test, $incompleteProfile, $admin, null);
        $incompleteAssignment->update(['placement_pilot_run_id' => $run->id]);
        $placements->start($incompleteProfile->user, $center, $incompleteAssignment);

        $report = app(PlacementPilotAnalyticsService::class)->report($run->fresh(['placementTest', 'revision']));
        $this->assertSame(4, $report['population']['first_attempt_students']);
        $this->assertSame(1, $report['population']['retake_attempts']);
        $this->assertSame(1, $report['population']['incomplete_attempts']);
        $this->assertSame(5, $report['population']['assigned_students']);
        $grammarItem = collect($report['items'])->first(fn (array $item): bool => $item['prompt'] === 'Choose the grammar answer.');
        $this->assertSame(0.375, $grammarItem['facility']['value']);
        $this->assertSame(0.375, $grammarItem['answered_facility']['value']);
        $this->assertNull($grammarItem['facility']['ci95'], 'Partial-credit facility does not use a dichotomous Wilson interval.');
        $this->assertNull($grammarItem['answered_facility']['ci95'], 'Partial-credit answered facility does not use a dichotomous Wilson interval.');
        $this->assertSame(4, $grammarItem['n']);
        $this->assertEqualsWithDelta(0.301511, $grammarItem['corrected_item_rest']['value'], 0.00001);
        $this->assertSame(4, $grammarItem['corrected_item_rest']['n']);
        $this->assertSame(2, $grammarItem['options'][0]['selected_count']);
        $this->assertSame('Correct', $grammarItem['options'][0]['text'], 'Option analysis reads the immutable answer option snapshot.');
        $this->assertFalse($grammarItem['options'][0]['is_correct'], 'Single-choice correctness comes from the attempt answer key snapshot.');
        $vocabularyItem = collect($report['items'])->first(fn (array $item): bool => $item['skill'] === 'vocabulary');
        $this->assertFalse($vocabularyItem['options'][0]['is_correct']);
        $this->assertTrue($vocabularyItem['options'][1]['is_correct'], 'Multiple-select labels use the immutable array answer key snapshot.');
        $this->assertCount(2, $report['breakdowns']['shared_stimulus']);
        $this->assertSame(0, $grammarItem['unanswered_count']);
        $this->assertSame(6, $grammarItem['candidate_exposure']['attempt_exposure_count']);
        $this->assertSame(5, $grammarItem['candidate_exposure']['distinct_candidate_count']);
        $this->assertSame(1, $grammarItem['candidate_exposure']['incomplete_attempt_exposure_count']);
        $this->assertSame(0, $grammarItem['usage']['bank_import_count']);
        $this->assertNull($grammarItem['usage']['source_bank_revision_id']);
        $this->assertArrayNotHasKey('student_id', $grammarItem);

        ExerciseAttempt::query()->whereIn('placement_test_assignment_id', $run->assignments()->select('id'))->with('answers')->get()->each(function (ExerciseAttempt $itemAttempt): void {
            $itemAttempt->answers->where('assessment_skill_snapshot', 'grammar')->each(fn ($answer) => $answer->update(['points_awarded' => $answer->points_possible, 'is_correct' => true]));
        });
        $zeroVariance = collect(app(PlacementPilotAnalyticsService::class)->report($run->fresh(['placementTest', 'revision']))['items'])
            ->first(fn (array $item): bool => $item['prompt'] === 'Choose the grammar answer.');
        $this->assertNull($zeroVariance['corrected_item_rest']['value']);
        $this->assertStringContainsString('zero variance', $zeroVariance['corrected_item_rest']['reason']);

        $placements->update($center, $test, ['title' => 'Version B with unchanged question identity'], $admin);
        $draftRevision = $test->fresh()->draftRevision;
        $this->assertSame($revision->questions_snapshot[0]['id'], $draftRevision->questions_snapshot[0]['id']);
        $placements->approveRevision($center, $test->fresh(), (int) $draftRevision->id, $this->independentReviewer($center));
        $placements->publish($center, $test->fresh());
        $newRevisionAssignment = $placements->assign($center, $test->fresh(), $profiles[0], $admin, null);
        $newRevisionAttempt = $placements->start($student, $center, $newRevisionAssignment);
        $newRevisionAttempt->update(['status' => ExerciseAttempt::STATUS_GRADED, 'submitted_at' => now()->addMinutes(10), 'percentage' => 25]);
        $reportAfterRevisionB = app(PlacementPilotAnalyticsService::class)->report($run->fresh(['placementTest', 'revision']));
        $this->assertSame(4, $reportAfterRevisionB['population']['first_attempt_students']);
        $this->assertSame(5, $reportAfterRevisionB['population']['completed_attempts']);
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
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $otherProfile->id, ...$this->assignmentAccessPolicy()])
            ->assertNotFound();
        $inactiveStudentRoleProfile = $this->profileWithRole($center, 'teacher');
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $inactiveStudentRoleProfile->id, ...$this->assignmentAccessPolicy()])
            ->assertUnprocessable();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($otherAdmin))
            ->getJson("{$base}/admin/placement-tests/{$test->id}")
            ->assertForbidden();

        $assignment = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ->postJson("{$base}/admin/placement-tests/999999/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
        $payload['scoring_rules']['bands'][0]['level_template_id'] = LevelTemplate::query()->where('code', 'B1')->value('id');
        $payload['scoring_rules']['bands'][1]['level_template_id'] = LevelTemplate::query()->where('code', 'A1')->value('id');
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertUnprocessable();

        $payload['scoring_rules']['bands'][0]['level_template_id'] = 999999;
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertUnprocessable();

        $otherLanguage = Language::factory()->for($center)->create();
        $payload['scoring_rules']['bands'][0]['level_template_id'] = LevelTemplate::query()->where('code', 'A1')->value('id');
        $payload['scoring_rules']['bands'][1]['level_template_id'] = LevelTemplate::query()->where('code', 'B1')->value('id');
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
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
        $reviewerToken = $this->independentReviewerToken($center);
        $this->withHeader('Authorization', "Bearer {$reviewerToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/revisions/{$draftRevisionId}/approve")->assertOk();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/publish")->assertOk();
        $this->assertNotSame($pinnedRevisionId, (int) PlacementTest::query()->findOrFail($test->id)->published_revision_id);
        $this->assertSame($pinnedRevisionId, (int) PlacementTestAssignment::query()->findOrFail($assignmentId)->placement_test_revision_id);
        $this->assertSame($pinnedRevisionId, (int) ExerciseAttempt::query()->findOrFail($attemptId)->placement_test_revision_id);
        $nextAssignment = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ->postJson("/api/centers/{$center->slug}/admin/placement-tests/{$test->id}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
            ['min_score' => 0, 'max_score' => 20, 'level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id')],
            ['min_score' => 30, 'max_score' => 100, 'level_template_id' => LevelTemplate::query()->where('code', 'B1')->value('id')],
        ];
        $payload['questions'][] = [
            'prompt' => 'Choose the vocabulary answer.',
            'question_type' => 'single_choice',
            'assessment_skill' => 'vocabulary',
            'target_cefr_level_template_id' => LevelTemplate::query()->where('code', 'A1')->value('id'),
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
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy(2)])
            ->assertCreated()->json('data.id');
        $attemptId = (int) $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated()->json('data.id');
        $answers = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId)->answers;
        $first = $answers[0];
        $second = $answers[1];
        $wrongSecond = collect($second->options_snapshot)->pluck('id')->first(fn ($id) => (int) $id !== (int) $second->correct_option_id_snapshot);

        // The 25% equal-domain score falls in the configured 21-29 gap -> manual_review_required; remaining attempt hides per-question correctness.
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
                ...$this->assignmentAccessPolicy(),
                'source_enrollment_id' => $wrongLangEnrollment->id,
            ])->assertUnprocessable();

        $matchingCourse = Course::factory()->forCenter($center)->withLanguage($language)->withLevel($lowerLevel)->create();
        $matchingEnrollment = Enrollment::factory()->forCenter($center)->forCourse($matchingCourse)->forStudentProfile($profile)->create();
        $assignmentId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$draftId}/assignments", [
                'student_profile_id' => $profile->id,
                ...$this->assignmentAccessPolicy(),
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
                ...$this->assignmentAccessPolicy(),
                'source_enrollment_id' => $foreignEnrollment->id,
            ])->assertNotFound();

        $otherStudentProfile = $this->profileWithRole($center, 'student');
        $otherStudentEnrollment = Enrollment::factory()->forCenter($center)->forCourse($matchingCourse)->forStudentProfile($otherStudentProfile)->create();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$draftId}/assignments", [
                'student_profile_id' => $profile->id,
                ...$this->assignmentAccessPolicy(),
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

    public function test_questions_without_an_active_cefr_target_cannot_be_approved_or_published(): void
    {
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        $payload = $this->definitionPayload($language, $lower, $upper);
        $payload['questions'][0]['target_cefr_level_template_id'] = null;
        $created = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertCreated();
        $testId = (int) $created->json('data.id');
        $this->ensurePublicationStimulusFixtures($base, $testId, $this->tokenFor($admin));
        $revisionId = (int) $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->getJson("{$base}/admin/placement-tests/{$testId}")->assertOk()->json('data.draft_revision.id');
        $this->withHeader('Authorization', 'Bearer '.$this->independentReviewerToken($center))
            ->postJson("{$base}/admin/placement-tests/{$testId}/revisions/{$revisionId}/approve")->assertUnprocessable();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests/{$testId}/publish")->assertUnprocessable();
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
            app(PlacementTestService::class)->contentChanged($center, $test, $admin);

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

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
                'kind' => PlacementStimulus::READING, 'title' => 'HTTP source must be rejected',
                'reading_content' => ['blocks' => [['type' => 'paragraph', 'text' => 'Source URL validation fixture.']]],
                'source_url' => 'http://example.test/source',
                'attribution' => 'E2E source author', 'content_license' => 'Test-only permission',
            ])->assertUnprocessable()->assertJsonValidationErrors(['source_url']);

        $reading = $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
            'kind' => PlacementStimulus::READING, 'title' => 'Shared passage',
            'reading_content' => ['blocks' => [['type' => 'paragraph', 'text' => 'Original passage text.']]],
            'attribution' => 'Original educator content', 'content_license' => 'Original',
        ])->assertCreated()->json('data');
        $listening = $this->withHeader('Authorization', "Bearer {$adminToken}")->postJson("{$base}/admin/placement-tests/{$testId}/stimuli", [
            'kind' => PlacementStimulus::LISTENING, 'title' => 'Shared audio', 'transcript' => 'Private transcript text.',
            'reading_content' => null,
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

            return array_intersect_key($question, array_flip(['id', 'prompt', 'question_type', 'assessment_skill', 'placement_task_type', 'target_cefr_level_template_id', 'placement_stimulus_id', 'answer_config', 'explanation', 'points', 'sort_order', 'options']));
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
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])->assertCreated()->json('data.id');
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
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $studentTwoProfile->id, ...$this->assignmentAccessPolicy()])->assertCreated()->json('data.id');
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
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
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
        app(PlacementTestService::class)->contentChanged($center, $test, $admin);
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $newRevision = PlacementTest::query()->findOrFail($testId)->publishedRevision;
        $this->assertNotContains((int) $unused['id'], collect($newRevision->stimuli_snapshot)->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $studentTwo = $this->userWithRole($center, 'student');
        $studentTwoProfile = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $studentTwo->id)->firstOrFail();
        $assignmentTwo = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $studentTwoProfile->id, ...$this->assignmentAccessPolicy()])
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
                'id', 'prompt', 'question_type', 'assessment_skill', 'placement_task_type', 'target_cefr_level_template_id',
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
        $test = PlacementTest::query()->with('center')->findOrFail($testId);
        $reviewerToken = $this->independentReviewerToken($test->center);
        $this->withHeader('Authorization', "Bearer {$reviewerToken}")
            ->postJson("{$path}/revisions/{$revisionId}/approve")->assertUnprocessable();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$path}/publish")->assertUnprocessable();
        $this->assertSame(PlacementTest::STATUS_DRAFT, PlacementTest::query()->findOrFail($testId)->status);
    }

    public function test_availability_window_blocks_new_attempts_but_allows_an_active_attempt_to_resume_after_close(): void
    {
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        // Resolve the JWT factory only after applying the longer test-only TTL.
        config(['jwt.ttl' => 10080]);
        $adminToken = $this->tokenFor($admin);
        $definition = $this->definitionPayload($language, $lower, $upper);
        $definition['max_attempts'] = 2;
        $definition['time_limit_minutes'] = 60;
        $definition['availability_mode'] = 'date_range';
        $timezone = $center->timezone ?: 'UTC';
        $availabilityDate = Carbon::now($timezone)->addDay()->toDateString();
        $definition['availability_start_date'] = $availabilityDate;
        $definition['availability_end_date'] = $availabilityDate;

        $created = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $definition)->assertCreated();
        $testId = (int) $created->json('data.id');
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $assignmentId = (int) app(PlacementTestService::class)
            ->assign($center, PlacementTest::query()->findOrFail($testId), $profile, $admin, null)->id;

        $this->travelTo(Carbon::parse("{$availabilityDate} 23:30:00", $timezone)->utc());
        $studentToken = $this->tokenFor($student);
        $started = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")
            ->assertCreated()
            ->assertJsonPath('data.time_limit_minutes_snapshot', 60);
        $attemptId = (int) $started->json('data.id');
        $this->assertNotNull($started->json('data.deadline_at'));

        // The availability date has passed, but the student's attempt deadline has not.
        $this->travelTo(Carbon::parse("{$availabilityDate}", $timezone)->addDay()->setTime(0, 5)->utc());
        $studentToken = $this->tokenFor($student);
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")
            ->assertOk()->assertJsonPath('data.id', $attemptId)
            ->assertJsonPath('data.status', ExerciseAttempt::STATUS_IN_PROGRESS);

        $attempt = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId);
        $answers = $attempt->answers->map(fn (ExerciseAttemptAnswer $answer): array => [
            'question_id' => $answer->question_id,
            'selected_option_id' => $answer->correct_option_id_snapshot,
        ])->all();
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}/submit", ['answers' => $answers])
            ->assertOk();

        // A completed attempt cannot be followed by a new attempt outside the availability window.
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")
            ->assertStatus(409);
    }

    public function test_expired_attempt_rejects_late_saves_and_submits_only_previously_saved_answers(): void
    {
        [$center, $admin, $student, $profile, $language, $lower, $upper] = $this->context();
        $base = "/api/centers/{$center->slug}";
        // Resolve the JWT factory only after applying the longer test-only TTL.
        config(['jwt.ttl' => 10080]);
        $adminToken = $this->tokenFor($admin);
        $definition = $this->definitionPayload($language, $lower, $upper);
        $definition['time_limit_minutes'] = 1;

        $created = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests", $definition)->assertCreated();
        $testId = (int) $created->json('data.id');
        $this->publishTest($base, $testId, $adminToken)->assertOk();
        $assignmentId = (int) $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/assignments", ['student_profile_id' => $profile->id, ...$this->assignmentAccessPolicy()])
            ->assertCreated()->json('data.id');

        $timezone = $center->timezone ?: 'UTC';
        $attemptStartsAt = Carbon::now($timezone)->addDay()->startOfDay()->setTime(10, 0);
        $this->travelTo($attemptStartsAt->copy()->utc());
        $studentToken = $this->tokenFor($student);
        $started = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated();
        $attemptId = (int) $started->json('data.id');
        $attempt = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId);
        $answer = $attempt->answers->firstOrFail();
        $correctOptionId = (int) $answer->correct_option_id_snapshot;
        $wrongOption = collect($answer->options_snapshot)->first(fn (array $option): bool => (int) $option['id'] !== $correctOptionId);
        $wrongOptionId = (int) $wrongOption['id'];

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->patchJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}", [
                'answers' => [['question_id' => $answer->question_id, 'selected_option_id' => $correctOptionId]],
            ])->assertOk();

        $this->travelTo($attemptStartsAt->copy()->addMinute()->addSecond()->utc());
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->patchJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}", [
                'answers' => [['question_id' => $answer->question_id, 'selected_option_id' => $wrongOptionId]],
            ])->assertStatus(409);

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}/submit", [
                'answers' => [['question_id' => $answer->question_id, 'selected_option_id' => $wrongOptionId]],
            ])->assertOk();

        $this->assertSame(
            $correctOptionId,
            (int) ExerciseAttemptAnswer::query()->where('exercise_attempt_id', $attemptId)->where('question_id', $answer->question_id)->value('selected_option_id'),
            'An expired submission must grade the last answer saved before the server deadline.'
        );
        $this->assertDatabaseHas('exercise_attempts', [
            'id' => $attemptId,
            'time_limit_minutes_snapshot' => 1,
            'status' => ExerciseAttempt::STATUS_GRADED,
        ]);
    }

    private function assignmentAccessPolicy(int $maxAttempts = 1): array
    {
        return [
            'max_attempts' => $maxAttempts,
            'access_starts_at' => '2020-01-01T00:00',
            'access_ends_at' => '2035-01-01T00:00',
        ];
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
        $test = PlacementTest::query()->with('center')->findOrFail($testId);
        $reviewerToken = $this->independentReviewerToken($test->center);
        $this->withHeader('Authorization', "Bearer {$reviewerToken}")->postJson("{$path}/revisions/{$revisionId}/approve")->assertOk();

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
                'id', 'prompt', 'question_type', 'assessment_skill', 'placement_task_type', 'target_cefr_level_template_id',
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

    private function independentReviewer(Center $center): User
    {
        $reviewer = $this->userWithRole($center, 'center_admin');
        $reviewer->centerMemberships()->firstOrFail()->roles()->attach(
            Role::query()->where('key', 'assessment_reviewer')->value('id')
        );

        return $reviewer;
    }

    private function independentReviewerToken(Center $center): string
    {
        return $this->tokenFor($this->independentReviewer($center));
    }

    private function tokenFor(User $user): string
    {
        /** @var JWTGuard $guard */
        $guard = auth('api');

        return $guard->login($user);
    }

    private function blueprintV2Payload(Language $language, Level $lower, Level $upper): array
    {
        $payload = $this->definitionPayload($language, $lower, $upper);
        $taskTypes = [
            'grammar' => 'selected_response',
            'vocabulary' => 'word_in_context',
            'reading' => 'read_and_select',
            'listening' => 'listen_and_select',
        ];
        $stimulusPolicies = [
            'grammar' => 'none',
            'vocabulary' => 'none',
            'reading' => PlacementStimulus::READING,
            'listening' => PlacementStimulus::LISTENING,
        ];

        foreach ($payload['questions'] as &$question) {
            $question['placement_task_type'] = $taskTypes[$question['assessment_skill']];
        }
        unset($question);

        $payload['blueprint']['version'] = 2;
        $payload['blueprint']['cells'] = [];
        foreach ($taskTypes as $skill => $taskType) {
            $payload['blueprint']['cells'][] = [
                'skill' => $skill,
                'cefr_code' => 'A1',
                'task_type' => $taskType,
                'question_type' => 'single_choice',
                'stimulus_policy' => $stimulusPolicies[$skill],
                'target_count' => 1,
            ];
        }

        return $payload;
    }

    private function definitionPayload(Language $language, Level $lower, Level $upper): array
    {
        return [
            'language_id' => $language->id,
            'title' => 'Placement Test',
            'instructions' => 'Answer all questions.',
            'max_attempts' => 1,
            'time_limit_minutes' => 60,
            'availability_mode' => 'always',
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
