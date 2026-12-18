<?php

namespace App\Services\Billing;

use App\Models\Center;
use App\Models\Enrollment;
use App\Models\EnrollmentPayment;
use App\Support\BillingAmount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class EnrollmentBillingSummaryService
{
    /** @return array<string, mixed> */
    public function summarize(Center $center, Enrollment $enrollment): array
    {
        $lineage = $this->lineage($center, $enrollment);
        $root = $lineage->first(fn (Enrollment $item) => $item->billing_origin_enrollment_id === null) ?? $enrollment;
        $payments = EnrollmentPayment::query()->where('center_id', $center->id)
            ->whereIn('enrollment_id', $lineage->pluck('id'))
            ->whereNull('voided_at')->orderBy('coverage_from')->orderBy('id')->get();

        $monthsPaid = (int) $payments->sum('months_covered');
        $amountCents = $payments->sum(fn (EnrollmentPayment $payment): int => BillingAmount::toCents((string) $payment->amount));
        $anchor = $root->billing_anchor_date?->toDateString();
        $coverageUntil = $anchor === null ? null : CarbonImmutable::parse($anchor)->addMonthsNoOverflow($monthsPaid)->toDateString();
        $today = now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
        $status = ! $root->monthly_billing_enabled_snapshot ? 'not_configured'
            : ($coverageUntil === null ? 'due' : ($today < $coverageUntil ? 'covered' : ($today === $coverageUntil ? 'due' : 'overdue')));

        return [
            'monthly_billing_enabled' => (bool) $root->monthly_billing_enabled_snapshot,
            'monthly_fee_amount' => $root->monthly_fee_amount_snapshot,
            'currency' => $root->monthly_fee_currency_snapshot,
            'billing_anchor_date' => $anchor,
            'months_paid' => $monthsPaid,
            'total_amount_paid' => BillingAmount::format($amountCents),
            'coverage_until' => $coverageUntil,
            'status' => $status,
        ];
    }

    /** @return Collection<int, Enrollment> */
    public function lineage(Center $center, Enrollment $enrollment)
    {
        $rootId = $enrollment->billing_origin_enrollment_id ?: $enrollment->id;

        return Enrollment::query()->forCenter($center->id)
            ->where(fn ($query) => $query->whereKey($rootId)->orWhere('billing_origin_enrollment_id', $rootId))
            ->orderBy('id')->get();
    }
}
