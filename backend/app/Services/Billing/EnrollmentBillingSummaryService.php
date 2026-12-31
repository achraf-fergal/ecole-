<?php

namespace App\Services\Billing;

use App\Models\Center;
use App\Models\Enrollment;
use App\Models\EnrollmentPayment;
use App\Support\BillingAmount;
use App\Support\CenterTimezoneResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class EnrollmentBillingSummaryService
{
    public function __construct(private CenterTimezoneResolver $timezones) {}

    /** @return array<string, mixed> */
    public function summarize(Center $center, Enrollment $enrollment): array
    {
        return $this->summarizeMany($center, collect([$enrollment]))[$enrollment->id];
    }

    /** @param Collection<int, Enrollment> $enrollments @return array<int, array<string, mixed>> */
    public function summarizeMany(Center $center, Collection $enrollments): array
    {
        if ($enrollments->isEmpty()) {
            return [];
        }

        $rootIds = $enrollments->map(fn (Enrollment $enrollment): int => (int) ($enrollment->billing_origin_enrollment_id ?? $enrollment->id))->unique()->values();
        $lineage = Enrollment::query()->forCenter($center->id)
            ->where(fn ($query) => $query->whereIn('id', $rootIds)->orWhereIn('billing_origin_enrollment_id', $rootIds))
            ->get([
                'id',
                'billing_origin_enrollment_id',
                'monthly_billing_enabled_snapshot',
                'monthly_fee_amount_snapshot',
                'monthly_fee_currency_snapshot',
                'billing_anchor_date',
                'monthly_billing_activated_at',
            ]);
        $lineageIds = $lineage->pluck('id');
        $lineageRootByEnrollment = $lineage->mapWithKeys(fn (Enrollment $item): array => [
            $item->id => (int) ($item->billing_origin_enrollment_id ?? $item->id),
        ]);
        $payments = EnrollmentPayment::query()->where('center_id', $center->id)
            ->whereIn('enrollment_id', $lineageIds)->whereNull('voided_at')
            ->get(['enrollment_id', 'amount', 'months_covered']);
        $totals = [];

        foreach ($payments as $payment) {
            $rootId = $lineageRootByEnrollment[$payment->enrollment_id] ?? null;
            if ($rootId === null) {
                continue;
            }
            $totals[$rootId]['months'] = ($totals[$rootId]['months'] ?? 0) + (int) $payment->months_covered;
            $totals[$rootId]['amount_cents'] = ($totals[$rootId]['amount_cents'] ?? 0) + BillingAmount::toCents((string) $payment->amount);
        }

        $roots = $lineage->filter(fn (Enrollment $item): bool => $item->billing_origin_enrollment_id === null)->keyBy('id');
        $today = CarbonImmutable::parse(now($this->timezones->resolve($center))->toDateString());
        $summaries = [];

        foreach ($enrollments as $enrollment) {
            $rootId = (int) ($enrollment->billing_origin_enrollment_id ?? $enrollment->id);
            $root = $roots->get($rootId) ?? $enrollment;
            $monthsPaid = $totals[$rootId]['months'] ?? 0;
            $amountCents = $totals[$rootId]['amount_cents'] ?? 0;
            $anchor = $root->billing_anchor_date?->toDateString();
            $coverageUntil = $anchor === null ? null : CarbonImmutable::parse($anchor)->addMonthsNoOverflow($monthsPaid)->toDateString();
            $status = ! $root->monthly_billing_enabled_snapshot ? 'not_configured'
                : ($anchor !== null && $anchor > $today->toDateString()
                    ? 'upcoming'
                    : ($coverageUntil === null ? 'due' : ($today->toDateString() < $coverageUntil ? 'covered' : ($today->toDateString() === $coverageUntil ? 'due' : 'overdue'))));

            $summaries[$enrollment->id] = [
                'monthly_billing_enabled' => (bool) $root->monthly_billing_enabled_snapshot,
                'monthly_fee_amount' => $root->monthly_fee_amount_snapshot,
                'currency' => $root->monthly_fee_currency_snapshot,
                'monthly_billing_activated_at' => $root->monthly_billing_activated_at?->utc()->toIso8601String(),
                'billing_anchor_date' => $anchor,
                'billing_lineage_id' => $rootId,
                'months_paid' => $monthsPaid,
                'total_amount_paid' => BillingAmount::format($amountCents),
                'coverage_until' => $coverageUntil,
                'status' => $status,
                'expiring_soon' => $status === 'covered' && $coverageUntil !== null
                    && CarbonImmutable::parse($coverageUntil)->lessThanOrEqualTo($today->addDays(7)),
            ];
        }

        return $summaries;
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
