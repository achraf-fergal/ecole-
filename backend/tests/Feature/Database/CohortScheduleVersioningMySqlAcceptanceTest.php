<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CohortScheduleVersioningMySqlAcceptanceTest extends TestCase
{
    protected string $previousDefaultConnection = 'sqlite';

    protected function setUp(): void
    {
        parent::setUp();

        if (app()->environment('production')) {
            throw new \RuntimeException('SAFETY VIOLATION: MySQL acceptance tests cannot run in production.');
        }

        $this->previousDefaultConnection = config('database.default', 'sqlite');
        $host = trim((string) env('ACCEPTANCE_DB_HOST', ''));
        $port = env('ACCEPTANCE_DB_PORT', '3306');
        $database = trim((string) env('ACCEPTANCE_DB_DATABASE', ''));
        $username = trim((string) env('ACCEPTANCE_DB_USERNAME', ''));
        $password = env('ACCEPTANCE_DB_PASSWORD');

        if ($host === '' || $username === '' || $password === null || ! str_starts_with($database, 'school_saas_g5_acceptance_')) {
            $this->markTestSkipped('MySQL acceptance DB not configured.');
        }

        Config::set('database.connections.mysql_acceptance', [
            'driver' => 'mysql',
            'host' => $host,
            'port' => (int) $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => 'InnoDB',
        ]);

        Config::set('database.default', 'mysql_acceptance');
        DB::purge('mysql_acceptance');
    }

    protected function tearDown(): void
    {
        Config::set('database.default', $this->previousDefaultConnection);
        DB::purge('mysql_acceptance');

        parent::tearDown();
    }

    public function test_mysql_8_schedule_version_constraints_and_immutability_triggers(): void
    {
        Artisan::call('migrate:fresh', ['--database' => 'mysql_acceptance', '--force' => true]);

        $centerId = DB::table('centers')->insertGetId([
            'name' => 'MySQL Acceptance Center',
            'slug' => 'mysql-acc-'.Str::random(6),
            'status' => 'active',
            'timezone' => 'Africa/Casablanca',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $teacherId = DB::table('users')->insertGetId([
            'name' => 'MySQL Teacher',
            'email' => 'mysql-teacher-'.Str::random(6).'@example.com',
            'status' => 'active',
            'email_verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('center_user')->insert([
            'center_id' => $centerId,
            'user_id' => $teacherId,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $languageId = DB::table('languages')->insertGetId([
            'center_id' => $centerId,
            'code' => 'en',
            'name' => 'English',
            'native_name' => 'English',
            'is_active' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $levelId = DB::table('levels')->insertGetId([
            'center_id' => $centerId,
            'code' => 'a1',
            'name' => 'A1',
            'is_active' => true,
            'sort_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $courseId = DB::table('courses')->insertGetId([
            'center_id' => $centerId,
            'language_id' => $languageId,
            'level_id' => $levelId,
            'source_locale' => 'en',
            'title' => 'MySQL Course',
            'slug' => 'mysql-course-'.Str::random(6),
            'study_format' => 'in_person',
            'enrollment_mode' => 'cohort_based',
            'status' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cohortId = DB::table('cohorts')->insertGetId([
            'center_id' => $centerId,
            'course_id' => $courseId,
            'name' => 'Cohort M1',
            'capacity' => 15,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $versionId = DB::table('cohort_schedule_versions')->insertGetId([
            'center_id' => $centerId,
            'cohort_id' => $cohortId,
            'version_number' => 1,
            'status' => 'draft',
            'lock_version' => 1,
            'timezone_snapshot' => 'Africa/Casablanca',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $slotId = DB::table('cohort_schedules')->insertGetId([
            'center_id' => $centerId,
            'cohort_id' => $cohortId,
            'schedule_version_id' => $versionId,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assignmentId = DB::table('teaching_assignments')->insertGetId([
            'center_id' => $centerId,
            'teacher_user_id' => $teacherId,
            'course_id' => $courseId,
            'cohort_id' => $cohortId,
            'cohort_schedule_id' => $slotId,
            'assignment_scope' => 'schedule',
            'role' => 'lead',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('cohort_schedule_versions')->where('id', $versionId)->update([
            'status' => 'published',
            'timezone_snapshot' => 'Africa/Casablanca',
            'effective_from_date' => now('UTC')->addDays(5)->toDateString(),
            'effective_from_at_utc' => now('UTC')->addDays(5)->format('Y-m-d H:i:s.u'),
            'published_at' => now(),
        ]);

        $cohortAssignmentId = DB::table('teaching_assignments')->insertGetId([
            'center_id' => $centerId,
            'teacher_user_id' => $teacherId,
            'course_id' => $courseId,
            'cohort_id' => $cohortId,
            'assignment_scope' => 'cohort',
            'role' => 'assistant',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Published version cannot mutate effective_from_date
        try {
            DB::table('cohort_schedule_versions')->where('id', $versionId)->update([
                'effective_from_date' => '2026-12-15',
            ]);
            $this->fail('Expected QueryException mutating published effective_from_date on MySQL.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $draftVersionId = DB::table('cohort_schedule_versions')->insertGetId([
            'center_id' => $centerId,
            'cohort_id' => $cohortId,
            'version_number' => 2,
            'status' => 'draft',
            'lock_version' => 1,
            'timezone_snapshot' => 'Africa/Casablanca',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $draftSlotId = DB::table('cohort_schedules')->insertGetId([
            'center_id' => $centerId,
            'cohort_id' => $cohortId,
            'schedule_version_id' => $draftVersionId,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => 3,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // A same-cohort cohort-scope assignment cannot be used as a copied schedule source
        try {
            DB::table('teaching_assignments')->insert([
                'center_id' => $centerId,
                'teacher_user_id' => $teacherId,
                'course_id' => $courseId,
                'cohort_id' => $cohortId,
                'cohort_schedule_id' => $draftSlotId,
                'copied_from_assignment_id' => $cohortAssignmentId,
                'assignment_scope' => 'schedule',
                'role' => 'assistant',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected QueryException copying a cohort-scope assignment into a schedule assignment on MySQL.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $copyUpdateId = DB::table('teaching_assignments')->insertGetId([
            'center_id' => $centerId,
            'teacher_user_id' => $teacherId,
            'course_id' => $courseId,
            'cohort_id' => $cohortId,
            'cohort_schedule_id' => $draftSlotId,
            'assignment_scope' => 'schedule',
            'role' => 'assistant',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::table('teaching_assignments')->where('id', $copyUpdateId)->update([
                'copied_from_assignment_id' => $cohortAssignmentId,
            ]);
            $this->fail('Expected QueryException updating a copied source to a cohort-scope assignment on MySQL.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // A published version cannot be withdrawn without complete audit data
        try {
            DB::table('cohort_schedule_versions')->where('id', $versionId)->update([
                'status' => 'withdrawn',
            ]);
            $this->fail('Expected QueryException withdrawing a published version without audit data on MySQL.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 3. A cohort assignment cannot be converted into a schedule assignment on a published slot
        try {
            DB::table('teaching_assignments')->where('id', $cohortAssignmentId)->update([
                'assignment_scope' => 'schedule',
                'cohort_schedule_id' => $slotId,
            ]);
            $this->fail('Expected QueryException converting a cohort assignment to a published schedule assignment on MySQL.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // A published version cannot transition directly to discarded, even with complete audit data
        try {
            DB::table('cohort_schedule_versions')->where('id', $versionId)->update([
                'status' => 'discarded',
                'discarded_at' => now(),
                'discarded_by_user_id' => $teacherId,
                'discard_reason' => 'Invalid lifecycle transition',
            ]);
            $this->fail('Expected QueryException for published -> discarded transition on MySQL.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 2. Published schedule-scope assignment cannot be updated
        try {
            DB::table('teaching_assignments')->where('id', $assignmentId)->update([
                'status' => 'ended',
            ]);
            $this->fail('Expected QueryException updating published schedule assignment on MySQL.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $auditActorId = DB::table('users')->insertGetId([
            'name' => 'Schedule Audit Actor',
            'email' => 'schedule-audit-'.Str::random(8).'@example.com',
            'status' => 'active',
            'email_verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $validWithdrawal = [
            'status' => 'withdrawn',
            'withdrawn_at' => now(),
            'withdrawn_by_user_id' => $auditActorId,
            'withdraw_reason' => 'Acceptance audit retention check',
        ];

        foreach ([
            'notes' => 'Mutated while withdrawing',
            'lock_version' => 2,
        ] as $column => $value) {
            try {
                DB::table('cohort_schedule_versions')
                    ->where('id', $versionId)
                    ->update($validWithdrawal + [$column => $value]);
                $this->fail("Expected QueryException mutating {$column} during future withdrawal on MySQL.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertDatabaseHas('cohort_schedule_versions', [
            'id' => $versionId,
            'status' => 'published',
            'lock_version' => 1,
            'notes' => null,
        ]);

        DB::table('cohort_schedule_versions')
            ->where('id', $versionId)
            ->update($validWithdrawal);
        DB::table('cohort_schedule_versions')->where('id', $draftVersionId)->update([
            'status' => 'discarded',
            'discarded_at' => now(),
            'discarded_by_user_id' => $auditActorId,
            'discard_reason' => 'Acceptance audit retention check',
        ]);

        try {
            DB::table('users')->where('id', $auditActorId)->delete();
            $this->fail('Expected QueryException deleting a user referenced by withdrawal and discard audit records.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->assertDatabaseHas('cohort_schedule_versions', [
            'id' => $versionId,
            'status' => 'withdrawn',
            'withdrawn_by_user_id' => $auditActorId,
        ]);
        $this->assertDatabaseHas('cohort_schedule_versions', [
            'id' => $draftVersionId,
            'status' => 'discarded',
            'discarded_by_user_id' => $auditActorId,
        ]);
    }
}
