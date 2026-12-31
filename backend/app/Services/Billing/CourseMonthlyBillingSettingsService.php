<?php

namespace App\Services\Billing;

use App\Models\Course;
use App\Support\BillingAmount;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CourseMonthlyBillingSettingsService
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'monthly_billing_enabled' => ['sometimes', 'boolean'],
            'monthly_fee_amount' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
        ];
    }

    public function assertValid(string $studyFormat, bool $enabled, mixed $monthlyFeeAmount, ?string $pricingMode = null): void
    {
        if ($monthlyFeeAmount !== null) {
            try {
                $amountCents = BillingAmount::toCents($monthlyFeeAmount);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'monthly_fee_amount' => ['Monthly fee must be a positive amount with at most two decimal places.'],
                ]);
            }

            if ($amountCents === 0) {
                throw ValidationException::withMessages([
                    'monthly_fee_amount' => ['Monthly fee must be greater than zero.'],
                ]);
            }
        }

        if ($enabled && ! in_array($studyFormat, ['in_person', 'hybrid'], true)) {
            throw ValidationException::withMessages([
                'monthly_billing_enabled' => ['Monthly billing is available only for in-person and hybrid courses.'],
            ]);
        }

        if ($enabled && $monthlyFeeAmount === null) {
            throw ValidationException::withMessages([
                'monthly_fee_amount' => ['A positive monthly fee is required when monthly billing is enabled.'],
            ]);
        }

        if ($enabled && $pricingMode === Course::PRICING_FREE) {
            throw ValidationException::withMessages([
                'monthly_billing_enabled' => ['Monthly billing is incompatible with free courses.'],
            ]);
        }
    }

    /** @param array<string, mixed> $changes */
    public function assertValidCourseChanges(Course $course, array $changes): void
    {
        $this->assertValid(
            (string) ($changes['study_format'] ?? $course->study_format),
            (bool) ($changes['monthly_billing_enabled'] ?? $course->monthly_billing_enabled),
            array_key_exists('monthly_fee_amount', $changes) ? $changes['monthly_fee_amount'] : $course->monthly_fee_amount,
            (string) ($changes['pricing_mode'] ?? $course->pricing_mode ?? Course::PRICING_UPON_REQUEST)
        );
    }
}
