<?php

namespace App\Services\Billing;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Support\BillingAmount;
use App\Support\CenterTimezoneResolver;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class EnrollmentMonthlyBillingService
{
    public function __construct(private CenterTimezoneResolver $timezones) {}

    /** @return array<string, mixed> */
    public function newEnrollmentSnapshot(
        Center $center,
        Course $course,
        User $actor,
        CarbonInterface $startAt,
        bool $isNewEnrollment
    ): array {
        if (! $isNewEnrollment || ! $course->monthly_billing_enabled) {
            return [];
        }

        $membership = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', $actor->id)
            ->where('status', 'active')
            ->first();

        if (! $membership) {
            throw ValidationException::withMessages([
                'actor' => ['An active center membership is required to activate monthly billing for a new enrollment.'],
            ]);
        }

        $this->assertBillableCourse($course);
        $amount = $this->normalizePositiveAmount($course->monthly_fee_amount);
        $timezone = $this->timezones->resolve($center);
        $billingAnchorDate = Carbon::instance(\DateTime::createFromInterface($startAt))
            ->setTimezone($timezone)
            ->toDateString();

        return [
            'monthly_billing_enabled_snapshot' => true,
            'monthly_fee_amount_snapshot' => $amount,
            'monthly_fee_currency_snapshot' => strtoupper((string) $course->currency),
            'billing_anchor_date' => $billingAnchorDate,
            'monthly_billing_activated_at' => now('UTC'),
            'monthly_billing_activated_by_user_id' => $actor->id,
        ];
    }

    public function activateExisting(
        Center $center,
        Enrollment $enrollment,
        User $actor,
        string $billingAnchorDate
    ): Enrollment {
        abort_unless((int) $enrollment->center_id === (int) $center->id, 404, 'Enrollment not found.');

        return DB::transaction(function () use ($center, $enrollment, $actor, $billingAnchorDate): Enrollment {
            $lockedEnrollment = Enrollment::query()->forCenter($center->id)
                ->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            $course = Course::query()->forCenter($center->id)
                ->whereKey($lockedEnrollment->course_id)->lockForUpdate()->firstOrFail();
            $membership = CenterUser::query()
                ->where('center_id', $center->id)
                ->where('user_id', $actor->id)
                ->where('status', 'active')
                ->whereHas('roles', fn ($roles) => $roles->where('key', 'center_admin'))
                ->lockForUpdate()
                ->first();

            if (! $actor->isActive() || (! $actor->isPlatformAdmin() && ! $membership)) {
                abort(403, 'An active center administrator membership is required.');
            }

            $this->assertBillableCourse($course);
            $monthlyFeeAmount = $this->normalizePositiveAmount($course->monthly_fee_amount);
            if ($lockedEnrollment->monthly_billing_enabled_snapshot || $lockedEnrollment->monthly_billing_activated_at !== null) {
                throw ValidationException::withMessages([
                    'monthly_billing' => ['Monthly billing is already activated for this enrollment and cannot be activated again.'],
                ]);
            }

            $lockedEnrollment->forceFill([
                'monthly_billing_enabled_snapshot' => true,
                'monthly_fee_amount_snapshot' => $monthlyFeeAmount,
                'monthly_fee_currency_snapshot' => strtoupper((string) $course->currency),
                'billing_anchor_date' => $billingAnchorDate,
                'monthly_billing_activated_at' => now('UTC'),
                'monthly_billing_activated_by_user_id' => $actor->id,
            ])->save();

            return $lockedEnrollment->fresh();
        }, 3);
    }

    private function assertBillableCourse(Course $course): void
    {
        if (! $course->monthly_billing_enabled) {
            throw ValidationException::withMessages([
                'monthly_billing' => ['Enable monthly billing and configure the monthly fee in course settings before activating it for an enrollment.'],
            ]);
        }

        if (! in_array($course->study_format, ['in_person', 'hybrid'], true)) {
            throw ValidationException::withMessages([
                'monthly_billing' => ['Monthly billing is available only for in-person and hybrid courses.'],
            ]);
        }

        if ($course->pricing_mode === Course::PRICING_FREE) {
            throw ValidationException::withMessages([
                'monthly_billing' => ['Monthly billing is incompatible with free courses.'],
            ]);
        }
    }

    private function normalizePositiveAmount(mixed $amount): string
    {
        try {
            $cents = BillingAmount::toCents($amount);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'monthly_fee_amount' => ['Monthly fee must be a positive amount with at most two decimal places.'],
            ]);
        }

        if ($cents <= 0) {
            throw ValidationException::withMessages([
                'monthly_fee_amount' => ['Monthly fee must be greater than zero.'],
            ]);
        }

        return BillingAmount::format($cents);
    }
}
