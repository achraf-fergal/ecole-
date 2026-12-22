<?php

namespace Tests\Feature\Database;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use App\Models\PlatformAdmin;
use App\Models\Role;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Learning\PublishCohortScheduleVersionService;
use App\Services\Learning\TeachingAssignmentService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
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

    /**
     * @return array{center: Center, teacher: User, admin: User, effective_date: string, cohorts: array<int, array{cohort: Cohort, version: CohortScheduleVersion}>}
     */
    private function createConcurrentPublicationFixture(int $cohortCount): array
    {
        Artisan::call('migrate:fresh', ['--database' => 'mysql_acceptance', '--force' => true]);
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertStringStartsWith('8.', $version, 'Concurrency acceptance requires MySQL 8.');

        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $teacher = User::factory()->create(['email_verified_at' => now()]);
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $teacherMembership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $teacher->id,
            'status' => 'active',
        ]);
        $teacherRole = Role::firstOrCreate(['key' => 'teacher'], ['name' => 'Teacher']);
        $studentRole = Role::firstOrCreate(['key' => 'student'], ['name' => 'Student']);
        $teacherMembership->roles()->syncWithoutDetaching([$teacherRole->id, $studentRole->id]);
        $adminMembership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $admin->id,
            'status' => 'active',
        ]);
        $adminRole = Role::firstOrCreate(['key' => 'center_admin'], ['name' => 'Center Admin']);
        Role::firstOrCreate(['key' => 'student'], ['name' => 'Student']);
        $adminMembership->roles()->syncWithoutDetaching([$adminRole->id]);

        $effectiveDate = now('Africa/Casablanca')->addDays(7)->toDateString();
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $effectiveLocalStart = Carbon::parse($effectiveDate, 'Africa/Casablanca')->startOfDay();
        $endUtc = $effectiveLocalStart->copy()->addMonths(2)->utc();
        $dayOfWeek = $effectiveLocalStart->dayOfWeekIso;
        $cohorts = [];

        for ($index = 0; $index < $cohortCount; $index++) {
            $course = Course::factory()
                ->forCenter($center)
                ->withLanguage($language)
                ->withLevel($level)
                ->create();
            $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => $effectiveLocalStart->copy()->utc(),
                'ends_at' => $endUtc,
                'name' => 'Concurrent cohort '.$index,
            ]);
            $scheduleVersion = CohortScheduleVersion::create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'effective_from_date' => $effectiveDate,
                'lock_version' => 1,
                'timezone_snapshot' => $center->timezone,
            ]);
            CohortSchedule::create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'schedule_version_id' => $scheduleVersion->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => $dayOfWeek,
                'start_time' => '10:00:00',
                'end_time' => '11:00:00',
            ]);
            TeachingAssignment::create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_SCHEDULED,
                'effective_from' => $effectiveDate,
                'assigned_by_user_id' => $admin->id,
            ]);
            $cohorts[] = ['cohort' => $cohort, 'version' => $scheduleVersion];
        }

        return [
            'center' => $center,
            'teacher' => $teacher,
            'admin' => $admin,
            'effective_date' => $effectiveDate,
            'cohorts' => $cohorts,
        ];
    }

    /**
     * @param  array<int, array{action: string, center_id: int, cohort_id: ?int, version_id: ?int, target_user_id: int, actor_id: int, effective_date: ?string}>  $workers
     * @return array<int, array<string, mixed>>
     */
    private function runConcurrentWorkers(array $workers): array
    {
        $workerPath = dirname(__DIR__, 2).'/fixtures/concurrent_membership_schedule_worker.php';
        $releaseFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pr4c-release-'.Str::uuid();
        $processes = [];

        try {
            foreach ($workers as $index => $worker) {
                $readyFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pr4c-ready-'.Str::uuid();
                $command = [
                    PHP_BINARY,
                    $workerPath,
                    $worker['action'],
                    (string) $worker['center_id'],
                    (string) ($worker['cohort_id'] ?? ''),
                    (string) ($worker['version_id'] ?? ''),
                    (string) $worker['target_user_id'],
                    (string) $worker['actor_id'],
                    (string) ($worker['effective_date'] ?? ''),
                    $readyFile,
                    $releaseFile,
                ];
                $pipes = [];
                $process = proc_open($command, [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ], $pipes, base_path());

                if (! is_resource($process)) {
                    throw new RuntimeException('Unable to start a MySQL concurrency worker.');
                }

                fclose($pipes[0]);
                stream_set_blocking($pipes[1], true);
                stream_set_blocking($pipes[2], true);
                $processes[] = [
                    'process' => $process,
                    'pipes' => $pipes,
                    'ready_file' => $readyFile,
                    'index' => $index,
                ];
            }

            $deadline = microtime(true) + 20;
            while (microtime(true) < $deadline) {
                $allReady = true;
                foreach ($processes as $process) {
                    $allReady = $allReady && file_exists($process['ready_file']);
                }
                if ($allReady) {
                    break;
                }
                usleep(10000);
            }

            foreach ($processes as $process) {
                $this->assertFileExists($process['ready_file'], 'Concurrency worker did not reach the start barrier.');
            }

            touch($releaseFile);
            $results = [];
            foreach ($processes as $process) {
                $stdout = stream_get_contents($process['pipes'][1]);
                $stderr = stream_get_contents($process['pipes'][2]);
                fclose($process['pipes'][1]);
                fclose($process['pipes'][2]);
                $exitCode = proc_close($process['process']);
                $this->assertSame(0, $exitCode, 'Worker failed: '.$stderr.' '.$stdout);
                $decoded = json_decode((string) $stdout, true);
                $this->assertIsArray($decoded, 'Worker returned invalid JSON: '.$stdout.' '.$stderr);
                $results[$process['index']] = $decoded;
            }

            ksort($results);

            return array_values($results);
        } finally {
            touch($releaseFile);
            foreach ($processes as $process) {
                if (is_resource($process['process'])) {
                    @proc_terminate($process['process']);
                    @proc_close($process['process']);
                }
                @unlink($process['ready_file']);
            }
            @unlink($releaseFile);
        }
    }

    public function test_mysql_concurrent_publication_rejects_one_conflicting_teacher_schedule(): void
    {
        $fixture = $this->createConcurrentPublicationFixture(2);
        $workers = [];
        foreach ($fixture['cohorts'] as $cohortFixture) {
            $workers[] = [
                'action' => 'publish',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $cohortFixture['cohort']->id,
                'version_id' => $cohortFixture['version']->id,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ];
        }

        $results = $this->runConcurrentWorkers($workers);
        $this->assertCount(1, array_filter($results, fn ($result) => $result['status'] === 'success'));
        $this->assertCount(1, array_filter(
            $results,
            fn ($result) => $result['status'] === 'conflict'
                && $result['http_status'] === 409
                && $result['error_code'] === 'teacher_schedule_conflict'
        ));
    }

    public function test_mysql_concurrent_cohort_assignment_and_publication_cannot_both_book_the_teacher(): void
    {
        $fixture = $this->createConcurrentPublicationFixture(2);
        $targetToAssign = $fixture['cohorts'][1];
        $assignment = TeachingAssignment::query()
            ->where('cohort_id', $targetToAssign['cohort']->id)
            ->where('teacher_user_id', $fixture['teacher']->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
            ->firstOrFail();
        $assignment->update(['status' => TeachingAssignment::STATUS_ENDED]);

        app(PublishCohortScheduleVersionService::class)->publish(
            $fixture['center'],
            $targetToAssign['cohort'],
            $targetToAssign['version'],
            $fixture['admin'],
            ['effective_from_date' => $fixture['effective_date']],
        );

        $results = $this->runConcurrentWorkers([
            [
                'action' => 'publish',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $fixture['cohorts'][0]['cohort']->id,
                'version_id' => $fixture['cohorts'][0]['version']->id,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
            [
                'action' => 'assign_cohort_teacher',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $targetToAssign['cohort']->id,
                'version_id' => null,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
        ]);

        $this->assertCount(1, array_filter(
            $results,
            fn ($result) => in_array($result['status'], ['success', 'response'], true)
        ));
        $this->assertCount(1, array_filter(
            $results,
            fn ($result) => $result['status'] === 'conflict'
                && $result['http_status'] === 409
                && $result['error_code'] === 'teacher_schedule_conflict'
        ));
    }

    public function test_mysql_concurrent_teacher_suspension_and_publication_are_serialized(): void
    {
        $fixture = $this->createConcurrentPublicationFixture(1);
        $target = $fixture['cohorts'][0];
        $results = $this->runConcurrentWorkers([
            [
                'action' => 'publish',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $target['cohort']->id,
                'version_id' => $target['version']->id,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
            [
                'action' => 'suspend_teacher',
                'center_id' => $fixture['center']->id,
                'cohort_id' => null,
                'version_id' => null,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => null,
            ],
        ]);

        $this->assertSame('response', $results[1]['status']);
        $this->assertSame(200, $results[1]['http_status']);
        $this->assertSame('disabled', $fixture['teacher']->fresh()->status);
        $this->assertContains($results[0]['status'], ['success', 'validation']);
        if ($results[0]['status'] === 'validation') {
            $this->assertSame(422, $results[0]['http_status']);
            $this->assertDatabaseHas('cohort_schedule_versions', [
                'id' => $target['version']->id,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
            ]);
        } else {
            $this->assertDatabaseHas('cohort_schedule_versions', [
                'id' => $target['version']->id,
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            ]);
        }
    }

    public function test_mysql_concurrent_removal_of_two_different_center_admins_keeps_one_active(): void
    {
        Artisan::call('migrate:fresh', ['--database' => 'mysql_acceptance', '--force' => true]);
        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $role = Role::firstOrCreate(['key' => 'center_admin'], ['name' => 'Center Admin']);
        $admins = [];
        foreach (range(1, 2) as $index) {
            $user = User::factory()->create(['email_verified_at' => now()]);
            $membership = CenterUser::create([
                'center_id' => $center->id,
                'user_id' => $user->id,
                'status' => 'active',
            ]);
            $membership->roles()->syncWithoutDetaching([$role->id]);
            $admins[] = ['user' => $user, 'membership' => $membership];
        }

        $results = $this->runConcurrentWorkers([
            [
                'action' => 'remove_admin',
                'center_id' => $center->id,
                'cohort_id' => null,
                'version_id' => null,
                'target_user_id' => $admins[0]['user']->id,
                'actor_id' => $admins[0]['user']->id,
                'effective_date' => null,
            ],
            [
                'action' => 'remove_admin',
                'center_id' => $center->id,
                'cohort_id' => null,
                'version_id' => null,
                'target_user_id' => $admins[1]['user']->id,
                'actor_id' => $admins[1]['user']->id,
                'effective_date' => null,
            ],
        ]);

        $this->assertCount(1, array_filter($results, fn ($result) => $result['status'] === 'response' && $result['http_status'] === 200));
        $this->assertCount(1, array_filter($results, fn ($result) => $result['status'] === 'validation' && $result['http_status'] === 422));
        $this->assertSame(1, CenterUser::query()
            ->where('center_id', $center->id)
            ->where('status', 'active')
            ->whereHas('roles', fn ($query) => $query->where('key', 'center_admin'))
            ->count());
    }

    public function test_mysql_concurrent_platform_role_replacement_cannot_remove_the_last_center_admin(): void
    {
        Artisan::call('migrate:fresh', ['--database' => 'mysql_acceptance', '--force' => true]);
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertStringStartsWith('8.', $version, 'Concurrency acceptance requires MySQL 8.');

        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $adminRole = Role::firstOrCreate(['key' => 'center_admin'], ['name' => 'Center Admin']);
        Role::firstOrCreate(['key' => 'student'], ['name' => 'Student']);
        $admins = [];
        foreach (range(1, 2) as $index) {
            $user = User::factory()->create(['email_verified_at' => now()]);
            $membership = CenterUser::create([
                'center_id' => $center->id,
                'user_id' => $user->id,
                'status' => 'active',
            ]);
            $membership->roles()->syncWithoutDetaching([$adminRole->id]);
            $admins[] = $user;
        }

        $platformAdmin = User::factory()->create(['email_verified_at' => now()]);
        PlatformAdmin::create(['user_id' => $platformAdmin->id]);

        $results = $this->runConcurrentWorkers([
            [
                'action' => 'platform_assign_center',
                'center_id' => $center->id,
                'cohort_id' => null,
                'version_id' => null,
                'target_user_id' => $admins[0]->id,
                'actor_id' => $platformAdmin->id,
                'effective_date' => null,
            ],
            [
                'action' => 'platform_assign_center',
                'center_id' => $center->id,
                'cohort_id' => null,
                'version_id' => null,
                'target_user_id' => $admins[1]->id,
                'actor_id' => $platformAdmin->id,
                'effective_date' => null,
            ],
        ]);

        $this->assertCount(1, array_filter(
            $results,
            fn ($result) => $result['status'] === 'response' && $result['http_status'] === 200
        ));
        $this->assertCount(1, array_filter(
            $results,
            fn ($result) => $result['status'] === 'validation' && $result['http_status'] === 422
        ));
        $this->assertSame(1, CenterUser::query()
            ->where('center_id', $center->id)
            ->where('status', 'active')
            ->whereHas('roles', fn ($query) => $query->where('key', 'center_admin'))
            ->count());
    }

    public function test_mysql_concurrent_teacher_role_change_and_publication_are_serialized(): void
    {
        $fixture = $this->createConcurrentPublicationFixture(1);
        $target = $fixture['cohorts'][0];
        $results = $this->runConcurrentWorkers([
            [
                'action' => 'publish',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $target['cohort']->id,
                'version_id' => $target['version']->id,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
            [
                'action' => 'remove_teacher_role',
                'center_id' => $fixture['center']->id,
                'cohort_id' => null,
                'version_id' => null,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => null,
            ],
        ]);

        $this->assertSame('response', $results[1]['status']);
        $this->assertSame(200, $results[1]['http_status']);
        $this->assertContains($results[0]['status'], ['success', 'validation']);
        if ($results[0]['status'] === 'validation') {
            $this->assertSame(422, $results[0]['http_status']);
            $this->assertDatabaseHas('cohort_schedule_versions', [
                'id' => $target['version']->id,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
            ]);
        } else {
            $this->assertDatabaseHas('cohort_schedule_versions', [
                'id' => $target['version']->id,
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            ]);
        }
    }

    public function test_mysql_concurrent_schedule_assignment_versus_publication_and_cross_cohort_conflict(): void
    {
        $fixture = $this->createConcurrentPublicationFixture(2);
        $first = $fixture['cohorts'][0];
        $second = $fixture['cohorts'][1];

        // Remove cohort-level assignments so we test pure schedule-level assignment concurrency.
        DB::table('teaching_assignments')->where('center_id', $fixture['center']->id)->delete();

        // 1. Concurrent schedule assignment vs publication on first cohort.
        $results1 = $this->runConcurrentWorkers([
            [
                'action' => 'assign_schedule_teacher',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $first['cohort']->id,
                'version_id' => $first['version']->id,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
            [
                'action' => 'publish',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $first['cohort']->id,
                'version_id' => $first['version']->id,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
        ]);

        $this->assertSame('success', $results1[1]['status']);
        $this->assertContains($results1[0]['status'], ['response', 'conflict']);
        if ($results1[0]['status'] === 'conflict') {
            $this->assertSame('invalid_lifecycle_state', $results1[0]['error_code']);
        }

        // Ensure first cohort has the published schedule assignment for the cross-cohort conflict test.
        if ($results1[0]['status'] === 'conflict') {
            $secondSlot = CohortSchedule::query()->where('schedule_version_id', $second['version']->id)->firstOrFail();
            app(TeachingAssignmentService::class)->assignScheduleTeacher(
                $fixture['center'],
                $second['cohort'],
                $second['version'],
                $secondSlot,
                $fixture['teacher'],
                $fixture['admin'],
                TeachingAssignment::ROLE_LEAD,
                [
                    'effective_from' => $fixture['effective_date'],
                    'lock_version' => (int) $second['version']->lock_version,
                ]
            );
            $this->assertDatabaseHas('teaching_assignments', [
                'cohort_schedule_id' => $secondSlot->id,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            ]);
        } else {
            // First cohort is published with the schedule assignment. The second cohort's
            // publication succeeds, while its concurrent assignment is rejected. Depending on
            // which operation gets the Cohort lock first, either conflict code is valid.
            $results2 = $this->runConcurrentWorkers([
                [
                    'action' => 'assign_schedule_teacher',
                    'center_id' => $fixture['center']->id,
                    'cohort_id' => $second['cohort']->id,
                    'version_id' => $second['version']->id,
                    'target_user_id' => $fixture['teacher']->id,
                    'actor_id' => $fixture['admin']->id,
                    'effective_date' => $fixture['effective_date'],
                ],
                [
                    'action' => 'publish',
                    'center_id' => $fixture['center']->id,
                    'cohort_id' => $second['cohort']->id,
                    'version_id' => $second['version']->id,
                    'target_user_id' => $fixture['teacher']->id,
                    'actor_id' => $fixture['admin']->id,
                    'effective_date' => $fixture['effective_date'],
                ],
            ]);

            $this->assertSame('success', $results2[1]['status']);
            $this->assertSame('conflict', $results2[0]['status']);
            $this->assertContains($results2[0]['error_code'], [
                'teacher_schedule_conflict',
                'invalid_lifecycle_state',
            ]);

            $firstSlot = CohortSchedule::query()
                ->where('schedule_version_id', $first['version']->id)
                ->firstOrFail();
            $this->assertDatabaseHas('teaching_assignments', [
                'center_id' => $fixture['center']->id,
                'teacher_user_id' => $fixture['teacher']->id,
                'cohort_id' => $first['cohort']->id,
                'cohort_schedule_id' => $firstSlot->id,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            ]);
            $this->assertDatabaseMissing('teaching_assignments', [
                'center_id' => $fixture['center']->id,
                'teacher_user_id' => $fixture['teacher']->id,
                'cohort_id' => $second['cohort']->id,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            ]);
        }
    }

    public function test_mysql_simultaneous_draft_changes_concurrent_override_removal_and_rollback(): void
    {
        $fixture = $this->createConcurrentPublicationFixture(2);
        $first = $fixture['cohorts'][0];
        $second = $fixture['cohorts'][1];
        $secondTeacher = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $fixture['center']->id,
            'user_id' => $secondTeacher->id,
            'status' => 'active',
        ]);
        $teacherRole = Role::firstOrCreate(['key' => 'teacher'], ['name' => 'Teacher']);
        $membership->roles()->syncWithoutDetaching([$teacherRole->id]);

        DB::table('teaching_assignments')->where('center_id', $fixture['center']->id)->delete();

        // 1. Simultaneous changes to the same Draft with lock_version=1: exactly 1 succeeds (201), 1 gets 409 stale_version.
        $results = $this->runConcurrentWorkers([
            [
                'action' => 'assign_schedule_teacher_lock1',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $first['cohort']->id,
                'version_id' => $first['version']->id,
                'target_user_id' => $fixture['teacher']->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
            [
                'action' => 'assign_schedule_teacher_lock1',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $first['cohort']->id,
                'version_id' => $first['version']->id,
                'target_user_id' => $secondTeacher->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
        ]);

        $this->assertCount(1, array_filter($results, fn ($r) => $r['status'] === 'response' && $r['http_status'] === 201));
        $this->assertCount(1, array_filter($results, fn ($r) => $r['status'] === 'conflict' && $r['error_code'] === 'stale_version'));
        $this->assertSame(2, CohortScheduleVersion::query()->findOrFail($first['version']->id)->lock_version);

        // 2. Concurrent override removal and publication on second cohort.
        $secondSlot = CohortSchedule::query()->where('schedule_version_id', $second['version']->id)->firstOrFail();
        $override = app(TeachingAssignmentService::class)->assignScheduleTeacher(
            $fixture['center'],
            $second['cohort'],
            $second['version'],
            $secondSlot,
            $secondTeacher,
            $fixture['admin'],
            TeachingAssignment::ROLE_LEAD,
            [
                'effective_from' => $fixture['effective_date'],
                'lock_version' => (int) $second['version']->lock_version,
            ]
        );

        $removalResults = $this->runConcurrentWorkers([
            [
                'action' => 'end_schedule_assignment',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $second['cohort']->id,
                'version_id' => $second['version']->id,
                'target_user_id' => $secondTeacher->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
            [
                'action' => 'publish',
                'center_id' => $fixture['center']->id,
                'cohort_id' => $second['cohort']->id,
                'version_id' => $second['version']->id,
                'target_user_id' => $secondTeacher->id,
                'actor_id' => $fixture['admin']->id,
                'effective_date' => $fixture['effective_date'],
            ],
        ]);

        $this->assertSame('success', $removalResults[1]['status']);
        $this->assertContains($removalResults[0]['status'], ['response', 'conflict']);
        if ($removalResults[0]['status'] === 'conflict') {
            $this->assertSame('invalid_lifecycle_state', $removalResults[0]['error_code']);
            $this->assertContains($override->fresh()->status, [
                TeachingAssignment::STATUS_ACTIVE,
                TeachingAssignment::STATUS_SCHEDULED,
            ]);
        } else {
            $this->assertSame(TeachingAssignment::STATUS_ENDED, $override->fresh()->status);
        }

        // 3. Rollback leaves no partial assignment or lock_version changes.
        $thirdCohort = Cohort::factory()->forCenter($fixture['center'])->forCourse($first['cohort']->course)->create([
            'status' => Cohort::STATUS_OPEN,
            'starts_at' => now('UTC')->addDay(),
            'ends_at' => now('UTC')->addMonths(2),
        ]);
        $thirdDraft = CohortScheduleVersion::query()->create([
            'center_id' => $fixture['center']->id,
            'cohort_id' => $thirdCohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'effective_from_date' => $fixture['effective_date'],
            'lock_version' => 1,
            'timezone_snapshot' => 'Africa/Casablanca',
        ]);
        $thirdSlot = CohortSchedule::query()->create([
            'center_id' => $fixture['center']->id,
            'cohort_id' => $thirdCohort->id,
            'schedule_version_id' => $thirdDraft->id,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => CohortSchedule::FRIDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);

        $rollbackTeacher = User::factory()->create(['email_verified_at' => now()]);
        $rollbackMembership = CenterUser::create([
            'center_id' => $fixture['center']->id,
            'user_id' => $rollbackTeacher->id,
            'status' => 'active',
        ]);
        $rollbackMembership->roles()->syncWithoutDetaching([$teacherRole->id]);

        try {
            DB::transaction(function () use ($fixture, $thirdCohort, $thirdDraft, $thirdSlot, $rollbackTeacher): void {
                app(TeachingAssignmentService::class)->assignScheduleTeacher(
                    $fixture['center'],
                    $thirdCohort,
                    $thirdDraft,
                    $thirdSlot,
                    $rollbackTeacher,
                    $fixture['admin'],
                    TeachingAssignment::ROLE_LEAD,
                    [
                        'effective_from' => $fixture['effective_date'],
                        'lock_version' => (int) $thirdDraft->lock_version,
                    ]
                );
                throw new \RuntimeException('Forced rollback');
            });
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('Forced rollback', $e->getMessage());
        }

        $this->assertDatabaseMissing('teaching_assignments', ['cohort_schedule_id' => $thirdSlot->id]);
        $this->assertSame(1, $thirdDraft->fresh()->lock_version);
    }
}
