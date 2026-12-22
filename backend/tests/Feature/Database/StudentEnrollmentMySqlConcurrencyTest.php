<?php

namespace Tests\Feature\Database;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Language;
use App\Models\Level;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentEnrollmentMySqlConcurrencyTest extends TestCase
{
    /** @var array<int> */
    protected array $trackedCenterIds = [];

    /** @var array<int> */
    protected array $trackedUserIds = [];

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

        config([
            'database.connections.mysql_acceptance' => [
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
                'engine' => null,
            ],
            'database.default' => 'mysql_acceptance',
        ]);

        DB::purge('mysql_acceptance');
        DB::setDefaultConnection('mysql_acceptance');
        $this->seed(RoleSeeder::class);
    }

    protected function tearDown(): void
    {
        if (config('database.default') === 'mysql_acceptance') {
            if ($this->trackedCenterIds !== []) {
                DB::table('enrollments')->whereIn('center_id', $this->trackedCenterIds)->delete();
                DB::table('cohorts')->whereIn('center_id', $this->trackedCenterIds)->delete();
                DB::table('courses')->whereIn('center_id', $this->trackedCenterIds)->delete();
                DB::table('languages')->whereIn('center_id', $this->trackedCenterIds)->delete();
                DB::table('levels')->whereIn('center_id', $this->trackedCenterIds)->delete();
                DB::table('student_profiles')->whereIn('center_id', $this->trackedCenterIds)->delete();
                $membershipIds = DB::table('center_user')->whereIn('center_id', $this->trackedCenterIds)->pluck('id');
                if ($membershipIds->isNotEmpty()) {
                    DB::table('center_user_role')->whereIn('center_user_id', $membershipIds)->delete();
                }
                DB::table('center_user')->whereIn('center_id', $this->trackedCenterIds)->delete();
                DB::table('centers')->whereIn('id', $this->trackedCenterIds)->delete();
            }
            if ($this->trackedUserIds !== []) {
                DB::table('users')->whereIn('id', $this->trackedUserIds)->delete();
            }
        }

        DB::setDefaultConnection($this->previousDefaultConnection);
        parent::tearDown();
    }

    public function test_concurrent_cohort_enrollment_respects_capacity_of_one(): void
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;

        $admin = $this->createMember($center, 'center_admin');
        [, $profile1] = $this->createStudent($center);
        [, $profile2] = $this->createStudent($center);

        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $course = Course::factory()->create([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => $center->default_locale,
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FREE,
            'enrollment_mode' => 'cohort_based',
        ]);
        $cohort = Cohort::factory()->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 1]);

        [$out1, $out2] = $this->runWorkers([
            [$center->id, $profile1->id, $course->id, $admin->id, $cohort->id],
            [$center->id, $profile2->id, $course->id, $admin->id, $cohort->id],
        ]);

        $this->assertNotSame('error', $out1['status'] ?? 'error', json_encode($out1));
        $this->assertNotSame('error', $out2['status'] ?? 'error', json_encode($out2));
        $this->assertTrue(
            ($out1['status'] === 'ok' && $out2['status'] === 'validation_error')
            || ($out2['status'] === 'ok' && $out1['status'] === 'validation_error'),
            'Expected exactly one seat to be granted: ' . json_encode([$out1, $out2])
        );
        $this->assertSame(1, Enrollment::query()->where('cohort_id', $cohort->id)->activeAt()->count());
    }

    public function test_concurrent_same_student_enrollment_is_idempotent(): void
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;

        $admin = $this->createMember($center, 'center_admin');
        [, $profile] = $this->createStudent($center);

        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $course = Course::factory()->create([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => $center->default_locale,
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FREE,
            'enrollment_mode' => 'individual',
        ]);

        [$out1, $out2] = $this->runWorkers([
            [$center->id, $profile->id, $course->id, $admin->id, 'null'],
            [$center->id, $profile->id, $course->id, $admin->id, 'null'],
        ]);

        $this->assertSame('ok', $out1['status'] ?? null, json_encode($out1));
        $this->assertSame('ok', $out2['status'] ?? null, json_encode($out2));
        $this->assertSame($out1['enrollment_id'], $out2['enrollment_id']);
        $this->assertSame(1, Enrollment::query()->where('center_id', $center->id)->where('course_id', $course->id)->where('student_profile_id', $profile->id)->count());
    }

    public function test_legacy_and_handoff_enrollment_paths_serialize_for_the_same_student(): void
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;
        $admin = $this->createMember($center, 'center_admin');
        [, $profile] = $this->createStudent($center);
        $course = $this->createPublishedCourse($center, 'individual');

        [$handoff, $legacy] = $this->runWorkers([
            [$center->id, $profile->id, $course->id, $admin->id, 'null'],
            [$center->id, $profile->id, $course->id, $admin->id, 'null', 'legacy'],
        ]);

        $this->assertSame('ok', $handoff['status'] ?? null, json_encode($handoff));
        $this->assertSame('ok', $legacy['status'] ?? null, json_encode($legacy));
        $this->assertSame($handoff['enrollment_id'], $legacy['enrollment_id'], json_encode([$handoff, $legacy]));
        $this->assertSame(1, Enrollment::query()->where('center_id', $center->id)->where('course_id', $course->id)->count());
    }

    public function test_capacity_reduction_serializes_with_a_new_enrollment(): void
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;
        $admin = $this->createMember($center, 'center_admin');
        [, $existingProfile] = $this->createStudent($center);
        [, $newProfile] = $this->createStudent($center);
        $course = $this->createPublishedCourse($center, 'cohort_based');
        $cohort = Cohort::factory()->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 2]);
        app(\App\Services\Admissions\StudentEnrollmentHandoffService::class)->enrollStudent($center, $existingProfile, $course, $admin, $cohort->id);

        [$enrollment, $capacity] = $this->runWorkers([
            [$center->id, $newProfile->id, $course->id, $admin->id, $cohort->id],
            [$center->id, $existingProfile->id, $course->id, $admin->id, $cohort->id, 'capacity', 1],
        ]);

        $this->assertContains($enrollment['status'] ?? null, ['ok', 'validation_error'], json_encode($enrollment));
        $this->assertContains($capacity['status'] ?? null, ['ok', 'validation_error'], json_encode($capacity));
        $this->assertLessThanOrEqual((int) $cohort->fresh()->capacity, Enrollment::query()->where('cohort_id', $cohort->id)->activeAt()->count());
    }

    public function test_cohort_cancellation_serializes_with_enrollment(): void
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;
        $admin = $this->createMember($center, 'center_admin');
        [, $profile] = $this->createStudent($center);
        $course = $this->createPublishedCourse($center, 'cohort_based');
        $cohort = Cohort::factory()->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 2]);

        [$enrollment, $cancel] = $this->runWorkers([
            [$center->id, $profile->id, $course->id, $admin->id, $cohort->id],
            [$center->id, $profile->id, $course->id, $admin->id, $cohort->id, 'cancel_cohort'],
        ]);

        $this->assertContains($enrollment['status'] ?? null, ['ok', 'validation_error'], json_encode($enrollment));
        $this->assertContains($cancel['status'] ?? null, ['ok', 'validation_error'], json_encode($cancel));
        $this->assertFalse($cohort->fresh()->status === Cohort::STATUS_CANCELLED && Enrollment::query()->where('cohort_id', $cohort->id)->activeAt()->exists());
    }

    public function test_course_unpublishing_serializes_with_enrollment(): void
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;
        $admin = $this->createMember($center, 'center_admin');
        [, $profile] = $this->createStudent($center);
        $course = $this->createPublishedCourse($center, 'individual');

        [$enrollment, $unpublish] = $this->runWorkers([
            [$center->id, $profile->id, $course->id, $admin->id, 'null'],
            [$center->id, $profile->id, $course->id, $admin->id, 'null', 'unpublish_course'],
        ]);

        $this->assertContains($enrollment['status'] ?? null, ['ok', 'validation_error'], json_encode($enrollment));
        $this->assertSame('ok', $unpublish['status'] ?? null, json_encode($unpublish));
        if (($enrollment['status'] ?? null) === 'validation_error') {
            $this->assertSame(0, Enrollment::query()->where('course_id', $course->id)->activeAt()->count());
        }
    }

    public function test_center_suspension_serializes_with_enrollment(): void
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;
        $admin = $this->createMember($center, 'center_admin');
        [, $profile] = $this->createStudent($center);
        $course = $this->createPublishedCourse($center, 'individual');

        [$enrollment, $suspension] = $this->runWorkers([
            [$center->id, $profile->id, $course->id, $admin->id, 'null'],
            [$center->id, $profile->id, $course->id, $admin->id, 'null', 'suspend_center'],
        ]);

        $this->assertContains($enrollment['status'] ?? null, ['ok', 'validation_error'], json_encode($enrollment));
        $this->assertSame('ok', $suspension['status'] ?? null, json_encode($suspension));
        $this->assertSame('suspended', $center->fresh()->status);
        if (($enrollment['status'] ?? null) === 'validation_error') {
            $this->assertSame(0, Enrollment::query()->where('course_id', $course->id)->activeAt()->count());
        }
    }

    public function test_cohort_move_serializes_with_a_concurrent_handoff(): void
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;
        $admin = $this->createMember($center, 'center_admin');
        [, $profile] = $this->createStudent($center);
        $course = $this->createPublishedCourse($center, 'cohort_based');
        $source = Cohort::factory()->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 3]);
        $target = Cohort::factory()->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 3]);
        $existing = app(\App\Services\Admissions\StudentEnrollmentHandoffService::class)->enrollStudent($center, $profile, $course, $admin, $source->id)['enrollment'];

        [$move, $handoff] = $this->runWorkers([
            [$center->id, $profile->id, $course->id, $admin->id, $target->id, 'move', $existing->id],
            [$center->id, $profile->id, $course->id, $admin->id, $source->id],
        ]);

        $this->assertContains($move['status'] ?? null, ['ok', 'validation_error'], json_encode($move));
        $this->assertContains($handoff['status'] ?? null, ['ok', 'validation_error'], json_encode($handoff));
        $this->assertSame(1, Enrollment::query()->where('center_id', $center->id)->where('course_id', $course->id)->activeAt()->count());
    }

    private function createPublishedCourse(Center $center, string $enrollmentMode): Course
    {
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();

        return Course::factory()->create([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => $center->default_locale,
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FREE,
            'enrollment_mode' => $enrollmentMode,
        ]);
    }

    private function createMember(Center $center, string $roleKey): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->trackedUserIds[] = $user->id;
        $membership = CenterUser::create(['center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active']);
        $membership->roles()->attach(Role::where('key', $roleKey)->firstOrFail()->id);

        return $user;
    }

    /** @return array{User, StudentProfile} */
    private function createStudent(Center $center): array
    {
        $user = $this->createMember($center, 'student');
        $profile = StudentProfile::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'student_code' => 'STU-' . uniqid(),
            'status' => StudentProfile::STATUS_ACTIVE,
        ]);

        return [$user, $profile];
    }

    /**
     * @param  array<int, array<int, string|int>>  $workerArgsList
     * @return array<int, array<string, mixed>>
     */
    private function runWorkers(array $workerArgsList): array
    {
        $workerPath = base_path('tests/fixtures/concurrent_enrollment_worker.php');
        $processes = [];
        $pipesList = [];

        foreach ($workerArgsList as $args) {
            $cmd = array_merge([PHP_BINARY, $workerPath], array_map('strval', $args));
            $process = proc_open($cmd, [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, base_path());
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = $process;
            $pipesList[] = $pipes;
        }

        $results = [];
        foreach ($processes as $index => $process) {
            $stdout = stream_get_contents($pipesList[$index][1]);
            $stderr = stream_get_contents($pipesList[$index][2]);
            fclose($pipesList[$index][1]);
            fclose($pipesList[$index][2]);
            proc_close($process);

            $decoded = json_decode((string) $stdout, true);
            $results[] = is_array($decoded) ? $decoded : ['status' => 'error', 'raw' => $stdout, 'stderr' => $stderr];
        }

        return $results;
    }
}
