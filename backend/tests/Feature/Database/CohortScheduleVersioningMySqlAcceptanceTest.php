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
            'effective_from_date' => '2026-12-10',
            'effective_from_at_utc' => '2026-12-10 09:00:00.123456',
            'published_at' => now(),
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

        // 2. Published schedule-scope assignment cannot be updated
        try {
            DB::table('teaching_assignments')->where('id', $assignmentId)->update([
                'status' => 'ended',
            ]);
            $this->fail('Expected QueryException updating published schedule assignment on MySQL.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
