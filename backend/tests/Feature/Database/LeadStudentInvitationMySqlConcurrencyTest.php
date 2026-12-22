<?php

namespace Tests\Feature\Database;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadStudentInvitation;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Notifications\LeadStudentInvitationNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LeadStudentInvitationMySqlConcurrencyTest extends TestCase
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
        Notification::fake();
    }

    protected function tearDown(): void
    {
        if (config('database.default') === 'mysql_acceptance') {
            if ($this->trackedCenterIds !== []) {
                DB::table('lead_activities')->whereIn('center_id', $this->trackedCenterIds)->delete();
                DB::table('lead_student_invitations')->whereIn('center_id', $this->trackedCenterIds)->delete();
                DB::table('leads')->whereIn('center_id', $this->trackedCenterIds)->delete();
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

    public function test_concurrent_accept_versus_cancel_leaves_consistent_state(): void
    {
        [$center, $admin, $lead, $user, $rawToken] = $this->seedInvitationScenario('accept_cancel_' . uniqid());

        [$acceptOut, $cancelOut] = $this->runWorkers([
            ['accept', $rawToken, $user->id, $center->id, $lead->id, $admin->id],
            ['cancel', $rawToken, $user->id, $center->id, $lead->id, $admin->id],
        ]);

        $this->assertNotSame('error', $acceptOut['status'] ?? 'error', json_encode($acceptOut));
        $this->assertNotSame('error', $cancelOut['status'] ?? 'error', json_encode($cancelOut));

        // Exactly one succeeded, the other saw the locked post-commit state
        $this->assertTrue(
            ($acceptOut['status'] === 'ok' && $cancelOut['status'] === 'validation_error')
            || ($cancelOut['status'] === 'ok' && $acceptOut['status'] === 'validation_error'),
            'Expected mutually exclusive accept vs cancel outcome: ' . json_encode([$acceptOut, $cancelOut])
        );

        $lead->refresh();
        if ($acceptOut['status'] === 'ok') {
            $this->assertSame(Lead::STATUS_CONVERTED, $lead->status);
            $this->assertSame(1, StudentProfile::query()->where('center_id', $center->id)->where('user_id', $user->id)->count());
        } else {
            $this->assertSame(Lead::STATUS_NEW, $lead->status);
            $this->assertSame(0, StudentProfile::query()->where('center_id', $center->id)->where('user_id', $user->id)->count());
        }
    }

    public function test_concurrent_accept_versus_resend_leaves_consistent_state(): void
    {
        [$center, $admin, $lead, $user, $rawToken] = $this->seedInvitationScenario('accept_resend_' . uniqid());

        [$acceptOut, $resendOut] = $this->runWorkers([
            ['accept', $rawToken, $user->id, $center->id, $lead->id, $admin->id],
            ['resend', $rawToken, $user->id, $center->id, $lead->id, $admin->id],
        ]);

        $this->assertNotSame('error', $acceptOut['status'] ?? 'error', json_encode($acceptOut));
        $this->assertNotSame('error', $resendOut['status'] ?? 'error', json_encode($resendOut));

        $this->assertTrue(
            ($acceptOut['status'] === 'ok' && $resendOut['status'] === 'validation_error')
            || ($resendOut['status'] === 'ok' && $acceptOut['status'] === 'validation_error'),
            'Expected mutually exclusive accept vs resend outcome: ' . json_encode([$acceptOut, $resendOut])
        );
    }

    public function test_two_concurrent_acceptance_attempts_create_single_profile_and_membership(): void
    {
        [$center, $admin, $lead, $user, $rawToken] = $this->seedInvitationScenario('double_accept_' . uniqid());

        [$out1, $out2] = $this->runWorkers([
            ['accept', $rawToken, $user->id, $center->id, $lead->id, $admin->id],
            ['accept', $rawToken, $user->id, $center->id, $lead->id, $admin->id],
        ]);

        $this->assertSame('ok', $out1['status'] ?? null, json_encode($out1));
        $this->assertSame('ok', $out2['status'] ?? null, json_encode($out2));
        $this->assertSame($out1['student_profile_id'], $out2['student_profile_id']);

        $this->assertSame(1, StudentProfile::query()->where('center_id', $center->id)->where('user_id', $user->id)->count());
        $this->assertSame(1, CenterUser::query()->where('center_id', $center->id)->where('user_id', $user->id)->count());
        $this->assertSame(1, LeadActivity::query()->where('lead_id', $lead->id)->where('type', LeadActivity::TYPE_STUDENT_CONVERTED)->count());
    }

    public function test_two_different_invitations_accepted_concurrently_by_same_user_create_one_profile(): void
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;

        $admin = User::factory()->create(['email_verified_at' => now()]);
        $this->trackedUserIds[] = $admin->id;
        $adminMembership = CenterUser::create(['center_id' => $center->id, 'user_id' => $admin->id, 'status' => 'active']);
        $adminMembership->roles()->attach(Role::where('key', 'center_admin')->firstOrFail()->id);

        $email = 'sameuser_' . uniqid() . '@example.com';
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now()]);
        $this->trackedUserIds[] = $user->id;

        $lead1 = Lead::factory()->create(['center_id' => $center->id, 'email' => $email]);
        $lead2 = Lead::factory()->create(['center_id' => $center->id, 'email' => $email]);

        $service = app(\App\Services\Admissions\LeadStudentConversionService::class);
        $service->createInvitation($center, $lead1, $admin);
        $service->createInvitation($center, $lead2, $admin);

        $sent = Notification::sent(new AnonymousNotifiable, LeadStudentInvitationNotification::class);
        $tokens = [];
        foreach ($sent as $notification) {
            $mail = $notification->toMail(new AnonymousNotifiable);
            if (preg_match('/\/student-invitations\/([A-Za-z0-9_-]+)/', (string) $mail->actionUrl, $matches)) {
                $tokens[] = urldecode($matches[1]);
            }
        }
        $this->assertCount(2, $tokens);

        [$out1, $out2] = $this->runWorkers([
            ['accept', $tokens[0], $user->id, $center->id, $lead1->id, $admin->id],
            ['accept', $tokens[1], $user->id, $center->id, $lead2->id, $admin->id],
        ]);

        $this->assertSame('ok', $out1['status'] ?? null, json_encode($out1));
        $this->assertSame('ok', $out2['status'] ?? null, json_encode($out2));
        $this->assertSame($out1['student_profile_id'], $out2['student_profile_id']);

        $this->assertSame(1, StudentProfile::query()->where('center_id', $center->id)->where('user_id', $user->id)->count());
        $this->assertSame(1, CenterUser::query()->where('center_id', $center->id)->where('user_id', $user->id)->count());
        $this->assertSame(Lead::STATUS_CONVERTED, $lead1->fresh()->status);
        $this->assertSame(Lead::STATUS_CONVERTED, $lead2->fresh()->status);
    }

    /** @return array{Center, User, Lead, User, string} */
    private function seedInvitationScenario(string $prefix): array
    {
        $center = Center::factory()->create();
        $this->trackedCenterIds[] = $center->id;

        $admin = User::factory()->create(['email_verified_at' => now()]);
        $this->trackedUserIds[] = $admin->id;
        $adminMembership = CenterUser::create(['center_id' => $center->id, 'user_id' => $admin->id, 'status' => 'active']);
        $adminMembership->roles()->attach(Role::where('key', 'center_admin')->firstOrFail()->id);

        $email = "{$prefix}@example.com";
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now()]);
        $this->trackedUserIds[] = $user->id;

        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => $email]);
        app(\App\Services\Admissions\LeadStudentConversionService::class)->createInvitation($center, $lead, $admin);

        $sent = Notification::sent(new AnonymousNotifiable, LeadStudentInvitationNotification::class)->last();
        $mail = $sent->toMail(new AnonymousNotifiable);
        preg_match('/\/student-invitations\/([A-Za-z0-9_-]+)/', (string) $mail->actionUrl, $matches);

        return [$center, $admin, $lead, $user, urldecode($matches[1])];
    }

    /**
     * @param  array<int, array<int, string|int>>  $workerArgsList
     * @return array<int, array<string, mixed>>
     */
    private function runWorkers(array $workerArgsList): array
    {
        $workerPath = base_path('tests/fixtures/concurrent_invitation_worker.php');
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
