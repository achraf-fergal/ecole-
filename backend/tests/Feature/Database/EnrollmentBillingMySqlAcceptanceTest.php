<?php

namespace Tests\Feature\Database;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentPayment;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Billing\EnrollmentPaymentService;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EnrollmentBillingMySqlAcceptanceTest extends TestCase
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
        DB::setDefaultConnection('mysql_acceptance');

        Artisan::call('migrate:fresh', ['--database' => 'mysql_acceptance', '--force' => true]);
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        $this->assertStringStartsWith('8.', $version, 'Monthly billing acceptance requires MySQL 8.');
        $this->seed(RoleSeeder::class);
    }

    protected function tearDown(): void
    {
        Config::set('database.default', $this->previousDefaultConnection);
        DB::purge('mysql_acceptance');
        DB::setDefaultConnection($this->previousDefaultConnection);

        parent::tearDown();
    }

    public function test_mysql_payment_idempotency_concurrency_immutability_and_latest_only_void(): void
    {
        [$center, $admin, $enrollment] = $this->createBillingFixture();
        $key = 'concurrent-'.Str::uuid();
        $results = $this->runConcurrentPaymentWorkers($center, $enrollment, $admin, $key);

        $this->assertSame($results[0]['payment_id'], $results[1]['payment_id']);
        $this->assertNotSame($results[0]['replayed'], $results[1]['replayed']);
        $this->assertDatabaseCount('enrollment_payments', 1);
        $first = EnrollmentPayment::query()->firstOrFail();
        $this->assertSame('2027-01-31', $first->coverage_from->toDateString());
        $this->assertSame('2027-02-28', $first->coverage_until->toDateString());

        try {
            $first->forceFill(['note' => 'rewritten'])->save();
            $this->fail('MySQL allowed mutation of immutable payment content.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('immutable', strtolower($exception->getMessage()));
        }

        try {
            $first->delete();
            $this->fail('MySQL allowed deletion of a payment record.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('cannot be deleted', strtolower($exception->getMessage()));
        }

        $service = app(EnrollmentPaymentService::class);
        $second = $service->record($center, $enrollment, $admin, $this->paymentInput('second-'.Str::uuid()));
        try {
            $service->void($center, $enrollment, $first, $admin, 'Older payment');
            $this->fail('A non-latest payment was voided.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }

        $voided = $service->void($center, $enrollment, $second['payment'], $admin, 'Duplicate receipt');
        $this->assertNotNull($voided['payment']->voided_at);
        $this->assertSame('Duplicate receipt', $voided['payment']->void_reason);
        $replayedVoid = $service->void($center, $enrollment, $second['payment'], $admin, 'Duplicate receipt');
        $this->assertTrue($replayedVoid['replayed']);
        $this->assertSame(1, $replayedVoid['summary']['months_paid']);
    }

    public function test_mysql_center_admin_authorization_center_isolation_and_free_course_validation(): void
    {
        [$center, $admin, $enrollment, $course] = $this->createBillingFixture(includeCourse: true);
        [$otherCenter, , $otherEnrollment] = $this->createBillingFixture();

        $this->withHeader('Authorization', 'Bearer '.auth('api')->login($admin))
            ->getJson("/api/centers/{$center->slug}/admin/enrollments/{$otherEnrollment->id}/billing")
            ->assertNotFound();

        $teacher = $this->createMember($center, 'teacher');
        $this->withHeader('Authorization', 'Bearer '.auth('api')->login($teacher))
            ->getJson("/api/centers/{$center->slug}/admin/enrollments/{$enrollment->id}/billing")
            ->assertForbidden();

        $this->withHeader('Authorization', 'Bearer '.auth('api')->login($admin))
            ->patchJson("/api/centers/{$center->slug}/admin/courses/{$course->slug}/settings", [
                'pricing_mode' => Course::PRICING_FREE,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('monthly_billing_enabled');
        $this->assertSame(Course::PRICING_UPON_REQUEST, $course->fresh()->pricing_mode);
        $this->assertSame($otherCenter->id, $otherEnrollment->center_id);
    }

    /** @return array{Center, User, Enrollment, Course} */
    private function createBillingFixture(bool $includeCourse = false): array
    {
        $center = Center::factory()->create();
        $admin = $this->createMember($center, 'center_admin');
        $student = $this->createMember($center, 'student');
        $profile = StudentProfile::factory()->create(['center_id' => $center->id, 'user_id' => $student->id]);
        $course = Course::factory()->forCenter($center)->create([
            'pricing_mode' => Course::PRICING_UPON_REQUEST,
            'monthly_billing_enabled' => true,
            'monthly_fee_amount' => '100.00',
        ]);
        $enrollment = Enrollment::factory()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'student_profile_id' => $profile->id,
            'monthly_billing_enabled_snapshot' => true,
            'monthly_fee_amount_snapshot' => '100.00',
            'monthly_fee_currency_snapshot' => 'MAD',
            'billing_anchor_date' => '2027-01-31',
            'monthly_billing_activated_at' => now('UTC'),
            'monthly_billing_activated_by_user_id' => $admin->id,
        ]);

        return [$center, $admin, $enrollment, $course];
    }

    private function createMember(Center $center, string $roleKey): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::query()->where('key', $roleKey)->firstOrFail()->id);

        return $user;
    }

    /** @return array<string, mixed> */
    private function paymentInput(string $key): array
    {
        return [
            'months_covered' => 1,
            'amount' => '100.00',
            'payment_method' => 'cash',
            'idempotency_key' => $key,
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function runConcurrentPaymentWorkers(Center $center, Enrollment $enrollment, User $actor, string $key): array
    {
        $workerPath = base_path('tests/fixtures/concurrent_enrollment_payment_worker.php');
        $releaseFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'billing-release-'.Str::uuid();
        $processes = [];

        try {
            foreach ([0, 1] as $index) {
                $readyFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'billing-ready-'.Str::uuid();
                $command = [PHP_BINARY, $workerPath, (string) $center->id, (string) $enrollment->id, (string) $actor->id, $key, $readyFile, $releaseFile];
                $pipes = [];
                $process = proc_open($command, [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ], $pipes, base_path());
                $this->assertIsResource($process);
                fclose($pipes[0]);
                $processes[] = ['process' => $process, 'pipes' => $pipes, 'ready' => $readyFile, 'index' => $index];
            }

            $deadline = microtime(true) + 20;
            while (microtime(true) < $deadline) {
                if (collect($processes)->every(fn (array $worker): bool => file_exists($worker['ready']))) {
                    break;
                }
                usleep(10000);
            }
            foreach ($processes as $worker) {
                $this->assertFileExists($worker['ready'], 'Payment worker did not reach the concurrency barrier.');
            }
            touch($releaseFile);

            $results = [];
            foreach ($processes as $worker) {
                $stdout = stream_get_contents($worker['pipes'][1]);
                $stderr = stream_get_contents($worker['pipes'][2]);
                fclose($worker['pipes'][1]);
                fclose($worker['pipes'][2]);
                $this->assertSame(0, proc_close($worker['process']), 'Payment worker failed: '.$stderr);
                $results[$worker['index']] = json_decode((string) $stdout, true);
                $this->assertIsArray($results[$worker['index']], 'Payment worker returned invalid JSON: '.$stdout.' '.$stderr);
            }

            ksort($results);

            return array_values($results);
        } finally {
            touch($releaseFile);
            foreach ($processes as $worker) {
                if (is_resource($worker['process'])) {
                    @proc_terminate($worker['process']);
                    @proc_close($worker['process']);
                }
                @unlink($worker['ready']);
            }
            @unlink($releaseFile);
        }
    }
}
