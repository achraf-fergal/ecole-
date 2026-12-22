<?php

namespace Tests\Feature\Database;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Exercise;
use App\Models\Language;
use App\Models\PlacementItemReview;
use App\Models\PlacementPilotRun;
use App\Models\PlacementTest;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestRevision;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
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
