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
use App\Models\PlacementTest;
use App\Models\PlacementTestResult;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use Tests\TestCase;

class PlacementTestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_center_admin_can_assign_and_review_existing_student_without_course_enrollment(): void
    {
        [$center, $admin, $student, $profile, $language, $lowerLevel, $upperLevel] = $this->context();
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

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');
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
            ->assertJsonMissingPath('test.scoring_rules')
            ->assertJsonMissingPath('test.scoring_rules_snapshot');

        $started = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")->assertCreated();
        $attemptId = (int) $started->json('data.id');
        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->getJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts")
            ->assertOk()->assertJsonPath('data.0.id', $attemptId);
        $attempt = ExerciseAttempt::query()->with('answers')->findOrFail($attemptId);
        $answer = $attempt->answers->firstOrFail();
        $this->assertSame('grammar', $answer->assessment_skill_snapshot);
        $this->assertSame(1, $attempt->placement_scoring_version);
        $this->assertSame($upperLevel->id, $attempt->placement_scoring_rules_snapshot['bands'][1]['level_id']);

        $exercise->questions()->firstOrFail()->update(['prompt' => 'Changed after the attempt began.']);
        $newRules = ['bands' => [
            ['min_score' => 0, 'max_score' => 100, 'level_id' => $lowerLevel->id],
        ]];
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->putJson("{$base}/admin/placement-tests/{$testId}", ['scoring_rules' => $newRules])
            ->assertOk()->assertJsonPath('data.scoring_version', 2);

        $submitted = $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts/{$attemptId}/submit", [
                'answers' => [['question_id' => $answer->question_id, 'selected_option_id' => $answer->correct_option_id_snapshot]],
            ])->assertOk()->assertJsonPath('data.recommended_level.id', $upperLevel->id)
            ->assertJsonPath('data.skill_scores.grammar.percentage', 100)
            ->assertJsonPath('data.scoring_version', 1)
            ->assertJsonPath('data.language_id', $language->id);
        $this->assertSame($answer->prompt_snapshot, $submitted->json('attempt.questions.0.prompt'));
        $this->assertSame(1, ExerciseAttempt::query()->findOrFail($attemptId)->placement_scoring_version);

        $resultId = (int) $submitted->json('data.id');
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("{$base}/admin/placement-tests/{$testId}/results")
            ->assertOk()->assertJsonPath('data.0.total_score', 1)
            ->assertJsonPath('data.0.skill_scores.grammar.percentage', 100)
            ->assertJsonPath('data.0.recommended_level.id', $upperLevel->id);
        $otherLanguage = Language::factory()->for($center)->create();
        $otherLanguageLevel = Level::factory()->for($center)->create();
        Course::factory()->forCenter($center)->withLanguage($otherLanguage)->withLevel($otherLanguageLevel)->create();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/results/{$resultId}/review", ['confirmed_level_id' => $otherLanguageLevel->id])
            ->assertUnprocessable();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/results/{$resultId}/review", ['confirmed_level_id' => $lowerLevel->id])
            ->assertUnprocessable();
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("{$base}/admin/placement-tests/{$testId}/results/{$resultId}/review", [
                'confirmed_level_id' => $lowerLevel->id,
                'review_note' => 'Override after reviewing the speaking interview separately.',
            ])->assertOk()->assertJsonPath('data.review_status', PlacementTestResult::REVIEW_OVERRIDDEN)
            ->assertJsonPath('data.confirmed_level.id', $lowerLevel->id)
            ->assertJsonPath('data.review_note', 'Override after reviewing the speaking interview separately.');
        $reviewedResult = PlacementTestResult::query()->findOrFail($resultId);
        $this->assertSame($admin->id, $reviewedResult->reviewed_by_user_id);
        $this->assertNotNull($reviewedResult->reviewed_at);
        $this->assertSame('Override after reviewing the speaking interview separately.', $reviewedResult->review_note);
        $this->assertSame(0, Enrollment::query()->where('center_id', $center->id)->where('student_profile_id', $profile->id)->count());

        $this->withHeader('Authorization', "Bearer {$studentToken}")
            ->postJson("{$base}/placement-tests/assignments/{$assignmentId}/attempts", [])
            ->assertUnprocessable();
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
        $payload['scoring_rules']['bands'][0]['level_id'] = $otherCenterLevel->id;
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertUnprocessable();

        $otherLanguage = Language::factory()->for($center)->create();
        $payload['scoring_rules']['bands'][0]['level_id'] = $lowerLevel->id;
        $payload['language_id'] = $otherLanguage->id;
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertUnprocessable();

        $payload['language_id'] = $language->id;
        $created = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson("{$base}/admin/placement-tests", $payload)->assertCreated();
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->putJson("{$base}/admin/placement-tests/{$created->json('data.id')}", ['language_id' => $otherLanguage->id])
            ->assertUnprocessable();
    }

    private function createPublishedTest(Center $center, User $admin, Language $language, Level $lower, Level $upper): PlacementTest
    {
        $base = "/api/centers/{$center->slug}/admin/placement-tests";
        $created = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))
            ->postJson($base, $this->definitionPayload($language, $lower, $upper))->assertCreated();
        $testId = (int) $created->json('data.id');
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($admin))->postJson("{$base}/{$testId}/publish")->assertOk();

        return PlacementTest::query()->findOrFail($testId);
    }

    private function context(): array
    {
        $center = Center::factory()->create();
        $admin = $this->userWithRole($center, 'center_admin');
        $student = $this->userWithRole($center, 'student');
        $profile = StudentProfile::query()->where('center_id', $center->id)->where('user_id', $student->id)->firstOrFail();
        $language = Language::factory()->for($center)->create(['code' => 'pl', 'name' => 'Polish']);
        $lower = Level::factory()->for($center)->create(['code' => 'A1']);
        $upper = Level::factory()->for($center)->create(['code' => 'B1']);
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
                ['min_score' => 0, 'max_score' => 49.99, 'level_id' => $lower->id],
                ['min_score' => 50, 'max_score' => 100, 'level_id' => $upper->id],
            ]],
            'questions' => [[
                'prompt' => 'Choose the correct grammar answer.',
                'question_type' => 'single_choice',
                'assessment_skill' => 'grammar',
                'points' => 1,
                'options' => [
                    ['option_text' => 'Correct', 'is_correct' => true],
                    ['option_text' => 'Incorrect', 'is_correct' => false],
                ],
            ]],
        ];
    }
}
