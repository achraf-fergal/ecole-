<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Billing\EnrollmentMonthlyBillingService;
use App\Services\Billing\EnrollmentPaymentService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EnrollmentMonthlyBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_payment_periods_use_anchor_no_overflow_and_idempotent_recording_and_latest_void(): void
    {
        [$center, $admin] = $this->createCenterAdmin();
        $profile = $this->createStudent($center);
        $course = $this->createCourse($center, ['monthly_billing_enabled' => true, 'monthly_fee_amount' => '100.00']);
        $enrollment = Enrollment::factory()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'student_profile_id' => $profile->id,
            'monthly_billing_enabled_snapshot' => true, 'monthly_fee_amount_snapshot' => '100.00',
            'monthly_fee_currency_snapshot' => 'MAD', 'billing_anchor_date' => '2027-01-31',
            'monthly_billing_activated_at' => now('UTC'), 'monthly_billing_activated_by_user_id' => $admin->id,
        ]);
        $service = app(EnrollmentPaymentService::class);
        $first = $service->record($center, $enrollment, $admin, $this->paymentInput('first'));
        $this->assertSame('2027-01-31', $first['payment']->coverage_from->toDateString());
        $this->assertSame('2027-02-28', $first['payment']->coverage_until->toDateString());
        $this->assertSame('100.00', $first['summary']['total_amount_paid']);

        $replay = $service->record($center, $enrollment, $admin, $this->paymentInput('first'));
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['payment']->id, $replay['payment']->id);

        $second = $service->record($center, $enrollment, $admin, $this->paymentInput('second'));
        $this->assertSame('2027-02-28', $second['payment']->coverage_from->toDateString());
        $this->assertSame('2027-03-31', $second['payment']->coverage_until->toDateString());
        $void = $service->void($center, $enrollment, $second['payment'], $admin, 'Duplicate receipt');
        $this->assertSame('2027-02-28', $void['summary']['coverage_until']);

        $replacement = $service->record($center, $enrollment, $admin, $this->paymentInput('replacement'));
        $this->assertSame('2027-02-28', $replacement['payment']->coverage_from->toDateString());
        $this->assertSame('2027-03-31', $replacement['payment']->coverage_until->toDateString());
        $this->expectException(ValidationException::class);
        $service->void($center, $enrollment, $first['payment'], $admin, 'Cannot void older payment');
    }

    public function test_legacy_enrollment_can_be_explicitly_activated_once_by_center_admin(): void
    {
        [$center, $admin] = $this->createCenterAdmin();
        $profile = $this->createStudent($center);
        $course = $this->createCourse($center);
        $enrollment = Enrollment::factory()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'student_profile_id' => $profile->id,
        ]);
        $service = app(EnrollmentMonthlyBillingService::class);
        $activated = $service->activateExisting($center, $enrollment, $admin, '80.50', '2026-12-01');

        $this->assertTrue($activated->monthly_billing_enabled_snapshot);
        $this->assertSame('80.50', $activated->monthly_fee_amount_snapshot);
        $this->assertSame('2026-12-01', $activated->billing_anchor_date->toDateString());
        $this->assertDatabaseCount('enrollment_payments', 0);

        $this->expectException(ValidationException::class);
        $service->activateExisting($center, $activated, $admin, '90.00', '2026-12-01');
    }

    public function test_billing_history_api_is_scoped_to_the_current_center(): void
    {
        [$center, $admin] = $this->createCenterAdmin();
        [$otherCenter] = $this->createCenterAdmin();
        $profile = $this->createStudent($center);
        $otherProfile = $this->createStudent($otherCenter);
        $course = $this->createCourse($center);
        $otherCourse = $this->createCourse($otherCenter);
        $enrollment = Enrollment::factory()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'student_profile_id' => $profile->id,
            'monthly_billing_enabled_snapshot' => true, 'monthly_fee_amount_snapshot' => '35.00',
            'monthly_fee_currency_snapshot' => 'MAD', 'billing_anchor_date' => '2026-12-18',
            'monthly_billing_activated_at' => now('UTC'), 'monthly_billing_activated_by_user_id' => $admin->id,
        ]);
        $otherEnrollment = Enrollment::factory()->create([
            'center_id' => $otherCenter->id, 'course_id' => $otherCourse->id, 'student_profile_id' => $otherProfile->id,
        ]);
        $this->withHeader('Authorization', 'Bearer '.auth('api')->login($admin));

        $this->getJson("/api/centers/{$center->slug}/admin/enrollments/{$enrollment->id}/billing")
            ->assertOk()->assertJsonPath('data.summary.monthly_fee_amount', '35.00');
        $this->getJson("/api/centers/{$center->slug}/admin/enrollments/{$otherEnrollment->id}/billing")
            ->assertNotFound();
    }

    /** @return array{Center, User} */
    private function createCenterAdmin(): array
    {
        $center = Center::factory()->create();
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $admin->id, 'status' => 'active']);
        $membership->roles()->attach(Role::query()->where('key', 'center_admin')->firstOrFail()->id);

        return [$center, $admin];
    }

    private function createStudent(Center $center): StudentProfile
    {
        $student = User::factory()->create(['email_verified_at' => now()]);
        CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $student->id, 'status' => 'active']);

        return StudentProfile::factory()->create(['center_id' => $center->id, 'user_id' => $student->id]);
    }

    private function createCourse(Center $center, array $attributes = []): Course
    {
        $course = Course::factory()->forCenter($center)->create($attributes + ['currency' => 'MAD']);

        return $course;
    }

    /** @return array<string, mixed> */
    private function paymentInput(string $key): array
    {
        return ['months_covered' => 1, 'amount' => '100.00', 'payment_method' => 'cash', 'idempotency_key' => $key];
    }
}
