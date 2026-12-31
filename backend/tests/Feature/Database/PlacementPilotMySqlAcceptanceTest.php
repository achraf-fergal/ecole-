<?php

namespace Tests\Feature\Database;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Language;
use App\Models\PlacementItemReview;
use App\Models\PlacementPilotRun;
use App\Models\PlacementTest;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestRevision;
use App\Models\Question;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\ExerciseAttemptService;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PlacementPilotMySqlAcceptanceTest extends TestCase
{
    private string $previousDefaultConnection = 'sqlite';

    protected function setUp(): void
    {
        parent::setUp();
        if (app()->environment('production')) {
            throw new \RuntimeException('MySQL acceptance tests cannot run in production.');
        }

        $host = trim((string) env('ACCEPTANCE_DB_HOST', ''));
        $database = trim((string) env('ACCEPTANCE_DB_DATABASE', ''));
        $username = trim((string) env('ACCEPTANCE_DB_USERNAME', ''));
        $password = env('ACCEPTANCE_DB_PASSWORD');
        if ($host === '' || $username === '' || $password === null || ! str_starts_with($database, 'school_saas_g5_acceptance_')) {
            $this->markTestSkipped('Dedicated MySQL acceptance database not configured.');
        }

        $this->previousDefaultConnection = config('database.default', 'sqlite');
        Config::set('database.connections.mysql_acceptance', [
            'driver' => 'mysql', 'host' => $host, 'port' => (int) env('ACCEPTANCE_DB_PORT', 3306), 'database' => $database,
            'username' => $username, 'password' => $password, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'prefix_indexes' => true, 'strict' => true, 'engine' => 'InnoDB',
        ]);
        Config::set('database.default', 'mysql_acceptance');
        DB::purge('mysql_acceptance');
        DB::setDefaultConnection('mysql_acceptance');
        Artisan::call('migrate:fresh', ['--database' => 'mysql_acceptance', '--force' => true]);
        $this->assertStringStartsWith('8.', (string) DB::selectOne('SELECT VERSION() AS version')->version);
    }

    protected function tearDown(): void
    {
        Config::set('database.default', $this->previousDefaultConnection);
        DB::purge('mysql_acceptance');
        DB::setDefaultConnection($this->previousDefaultConnection);
        parent::tearDown();
    }

    public function test_mysql_pilot_assignment_foreign_key_pins_center_test_and_revision(): void
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active']);
        $language = Language::factory()->for($center)->create();
        $exerciseA = $this->placementExercise($center);
        $exerciseB = $this->placementExercise($center);
        $testA = $this->placementTest($center, $language, $exerciseA, $user);
        $testB = $this->placementTest($center, $language, $exerciseB, $user);
        $revisionA = $this->revision($testA);
        $revisionB = $this->revision($testB);
        $run = PlacementPilotRun::query()->create([
            'center_id' => $center->id, 'placement_test_id' => $testA->id, 'placement_test_revision_id' => $revisionA->id,
            'created_by_user_id' => $user->id, 'name' => 'MySQL FK run', 'purpose' => 'Acceptance fixture.', 'status' => 'draft',
        ]);
        $studentUser = User::factory()->create(['email_verified_at' => now()]);
        $studentMembership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $studentUser->id, 'status' => 'active']);
        $student = StudentProfile::factory()->forMembership($studentMembership)->create();
        $assignment = PlacementTestAssignment::query()->create([
            'center_id' => $center->id, 'placement_test_id' => $testB->id, 'placement_test_revision_id' => $revisionB->id,
            'student_profile_id' => $student->id, 'assigned_by_user_id' => $user->id, 'assigned_at' => now(),
        ]);

        try {
            DB::table('placement_test_assignments')->where('id', $assignment->id)->update(['placement_pilot_run_id' => $run->id]);
            $this->fail('MySQL allowed an assignment from another test/revision into this pilot run.');
        } catch (QueryException) {
            $this->assertDatabaseHas('placement_test_assignments', ['id' => $assignment->id, 'placement_pilot_run_id' => null]);
        }

        $foreignCenter = Center::factory()->create();
        $foreignCreator = User::factory()->create(['email_verified_at' => now()]);
        CenterUser::query()->create(['center_id' => $foreignCenter->id, 'user_id' => $foreignCreator->id, 'status' => 'active']);
        $foreignLanguage = Language::factory()->for($foreignCenter)->create();
        $foreignExercise = $this->placementExercise($foreignCenter);
        $foreignTest = $this->placementTest($foreignCenter, $foreignLanguage, $foreignExercise, $foreignCreator);
        $foreignRevision = $this->revision($foreignTest);
        $foreignStudentUser = User::factory()->create(['email_verified_at' => now()]);
        $foreignStudentMembership = CenterUser::query()->create(['center_id' => $foreignCenter->id, 'user_id' => $foreignStudentUser->id, 'status' => 'active']);
        $foreignStudent = StudentProfile::factory()->forMembership($foreignStudentMembership)->create();
        $foreignAssignment = PlacementTestAssignment::query()->create([
            'center_id' => $foreignCenter->id, 'placement_test_id' => $foreignTest->id, 'placement_test_revision_id' => $foreignRevision->id,
            'student_profile_id' => $foreignStudent->id, 'assigned_by_user_id' => $foreignCreator->id, 'assigned_at' => now(),
        ]);
        try {
            DB::table('placement_test_assignments')->where('id', $foreignAssignment->id)->update(['placement_pilot_run_id' => $run->id]);
            $this->fail('MySQL allowed a cross-center assignment into this pilot run.');
        } catch (QueryException) {
            $this->assertDatabaseHas('placement_test_assignments', ['id' => $foreignAssignment->id, 'placement_pilot_run_id' => null]);
        }

        $review = PlacementItemReview::query()->create([
            'center_id' => $center->id, 'placement_test_revision_id' => $revisionA->id, 'question_id' => 7001, 'reviewer_user_id' => $user->id,
            'stage' => 'pre_pilot', 'round' => 1, 'checklist' => ['target_alignment' => 'satisfied'],
            'decision' => 'approved_for_pilot', 'note' => 'Acceptance fixture.', 'reviewed_at' => now(),
        ]);
        try {
            DB::table('placement_item_reviews')->where('id', $review->id)->update(['note' => 'Changed history.']);
            $this->fail('MySQL allowed an item review history row to change.');
        } catch (QueryException) {
            $this->assertDatabaseHas('placement_item_reviews', ['id' => $review->id, 'note' => 'Acceptance fixture.']);
        }
    }

    public function test_mysql_closed_pilot_blocks_new_start_and_allows_existing_in_progress_resume(): void
    {
        $this->seed(RoleSeeder::class);
        $center = Center::factory()->create();
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $adminMembership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $admin->id, 'status' => 'active']);
        $adminMembership->roles()->attach(Role::query()->where('key', 'center_admin')->value('id'));

        $studentRoleId = Role::query()->where('key', 'student')->value('id');
        $studentStarted = User::factory()->create(['email_verified_at' => now()]);
        $mStarted = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $studentStarted->id, 'status' => 'active']);
        $mStarted->roles()->attach($studentRoleId);
        $profileStarted = StudentProfile::factory()->forMembership($mStarted)->create();

        $studentUnstarted = User::factory()->create(['email_verified_at' => now()]);
        $mUnstarted = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $studentUnstarted->id, 'status' => 'active']);
        $mUnstarted->roles()->attach($studentRoleId);
        $profileUnstarted = StudentProfile::factory()->forMembership($mUnstarted)->create();

        $language = Language::factory()->for($center)->create();
        $exercise = $this->placementExercise($center);
        $question = Question::query()->create([
            'center_id' => $center->id,
            'exercise_id' => $exercise->id,
            'question_type' => Question::TYPE_SINGLE_CHOICE,
            'assessment_skill' => 'grammar',
            'prompt' => 'MySQL pilot gate question',
            'points' => 1,
            'sort_order' => 0,
        ]);
        $optA = $question->options()->create(['center_id' => $center->id, 'option_text' => 'Yes', 'is_correct' => true, 'sort_order' => 0]);
        $optB = $question->options()->create(['center_id' => $center->id, 'option_text' => 'No', 'is_correct' => false, 'sort_order' => 1]);

        $test = $this->placementTest($center, $language, $exercise, $admin);
        $revision = PlacementTestRevision::query()->create([
            'center_id' => $center->id,
            'placement_test_id' => $test->id,
            'version_number' => 1,
            'status' => PlacementTestRevision::PUBLISHED,
            'title' => 'MySQL published rev',
            'instructions' => '',
            'max_attempts' => 1,
            'scoring_version' => 1,
            'scoring_rules_snapshot' => ['bands' => []],
            'blueprint_version' => 1,
            'blueprint_snapshot' => ['skills' => []],
            'questions_snapshot' => [[
                'id' => $question->id,
                'question_type' => $question->question_type,
                'assessment_skill' => $question->assessment_skill,
                'prompt' => $question->prompt,
                'points' => 1,
                'sort_order' => 0,
                'answer_config' => null,
                'explanation' => null,
                'options' => [
                    ['id' => $optA->id, 'option_text' => 'Yes', 'is_correct' => true, 'sort_order' => 0],
                    ['id' => $optB->id, 'option_text' => 'No', 'is_correct' => false, 'sort_order' => 1],
                ],
            ]],
            'stimuli_snapshot' => [],
            'approved_by_user_id' => $admin->id,
            'approved_at' => now(),
            'published_at' => now(),
        ]);

        $run = PlacementPilotRun::query()->create([
            'center_id' => $center->id,
            'placement_test_id' => $test->id,
            'placement_test_revision_id' => $revision->id,
            'created_by_user_id' => $admin->id,
            'name' => 'MySQL lock-order run',
            'purpose' => 'Verify closed-run start rejection and resume invariant.',
            'status' => PlacementPilotRun::DRAFT,
        ]);
        $run->update(['status' => PlacementPilotRun::OPEN, 'started_at' => now()]);

        $assignmentStarted = PlacementTestAssignment::query()->create([
            'center_id' => $center->id,
            'placement_test_id' => $test->id,
            'placement_test_revision_id' => $revision->id,
            'placement_pilot_run_id' => $run->id,
            'student_profile_id' => $profileStarted->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);
        $assignmentUnstarted = PlacementTestAssignment::query()->create([
            'center_id' => $center->id,
            'placement_test_id' => $test->id,
            'placement_test_revision_id' => $revision->id,
            'placement_pilot_run_id' => $run->id,
            'student_profile_id' => $profileUnstarted->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        $attempts = app(ExerciseAttemptService::class);
        $startedAttempt = $attempts->startOrResumePlacementAttempt($studentStarted, $center, $assignmentStarted);
        $this->assertSame(ExerciseAttempt::STATUS_IN_PROGRESS, $startedAttempt->status);

        // Close the run and verify invariants.
        $run->update(['status' => PlacementPilotRun::CLOSED, 'closed_at' => now()]);

        $resumed = $attempts->startOrResumePlacementAttempt($studentStarted, $center, $assignmentStarted);
        $this->assertSame($startedAttempt->id, $resumed->id);

        try {
            $attempts->startOrResumePlacementAttempt($studentUnstarted, $center, $assignmentUnstarted);
            $this->fail('Unstarted assignment in closed pilot run must be rejected with 409.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame(0, ExerciseAttempt::query()->where('placement_test_assignment_id', $assignmentUnstarted->id)->count());
    }

    private function placementExercise(Center $center): Exercise
    {
        return Exercise::factory()->create([
            'center_id' => $center->id, 'lesson_id' => null, 'assessment_type' => Exercise::TYPE_PLACEMENT,
            'course_final_exam_course_id' => null,
        ]);
    }

    private function placementTest(Center $center, Language $language, Exercise $exercise, User $creator): PlacementTest
    {
        return PlacementTest::query()->create([
            'center_id' => $center->id, 'language_id' => $language->id, 'exercise_id' => $exercise->id, 'created_by_user_id' => $creator->id,
            'title' => 'MySQL test', 'status' => PlacementTest::STATUS_DRAFT, 'max_attempts' => 1,
            'scoring_version' => 1, 'scoring_rules_snapshot' => ['bands' => []], 'blueprint_version' => 1,
            'blueprint_approved' => false, 'blueprint_snapshot' => ['skills' => []],
        ]);
    }

    private function revision(PlacementTest $test): PlacementTestRevision
    {
        return PlacementTestRevision::query()->create([
            'center_id' => $test->center_id, 'placement_test_id' => $test->id, 'version_number' => 1, 'status' => PlacementTestRevision::DRAFT,
            'title' => 'MySQL draft', 'instructions' => '', 'max_attempts' => 1, 'scoring_version' => 1,
            'scoring_rules_snapshot' => ['bands' => []], 'blueprint_version' => 1, 'blueprint_snapshot' => ['skills' => []],
            'questions_snapshot' => [], 'stimuli_snapshot' => [],
        ]);
    }
}
