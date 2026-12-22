<?php

namespace App\Services\Billing;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Enrollment;
use App\Models\EnrollmentPayment;
use App\Models\User;
use App\Support\BillingAmount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class EnrollmentPaymentService
{
    public function __construct(private EnrollmentBillingSummaryService $summaries) {}

    /** @param array<string, mixed> $input @return array{payment: EnrollmentPayment, summary: array<string, mixed>, replayed: bool} */
    public function record(Center $center, Enrollment $enrollment, User $actor, array $input): array
    {
        return DB::transaction(function () use ($center, $enrollment, $actor, $input): array {
            $locked = Enrollment::query()->forCenter($center->id)->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            $this->assertAdmin($center, $actor);
            $lineage = $this->summaries->lineage($center, $locked);
            $root = $lineage->first(fn (Enrollment $item) => $item->billing_origin_enrollment_id === null) ?? $locked;
            $root = Enrollment::query()->forCenter($center->id)->whereKey($root->id)->lockForUpdate()->firstOrFail();
            if (! $root->monthly_billing_enabled_snapshot || ! $root->billing_anchor_date) {
                throw ValidationException::withMessages(['monthly_billing' => ['Monthly billing must be activated before recording a payment.']]);
            }

            $months = (int) $input['months_covered'];
            if ($months < 1 || $months > 1200) {
                throw ValidationException::withMessages(['months_covered' => ['Months covered must be between 1 and 1200.']]);
            }
            $feeCents = BillingAmount::toCents((string) $root->monthly_fee_amount_snapshot);
            $amountCents = BillingAmount::multiply($feeCents, $months);
            $amount = $this->positiveAmount($input['amount'] ?? BillingAmount::format($amountCents));
            $paidAt = isset($input['paid_at']) ? CarbonImmutable::parse($input['paid_at'])->utc() : null;
            if ($amount !== $amountCents) {
                throw ValidationException::withMessages(['amount' => ['Payment amount must exactly equal the monthly fee multiplied by full months covered.']]);
            }
            $key = trim((string) $input['idempotency_key']);
            $canonical = [
                'enrollment_id' => (int) $locked->id,
                'months_covered' => $months,
                'amount' => BillingAmount::format($amount),
                'payment_method' => trim((string) $input['payment_method']),
                'reference' => isset($input['reference']) ? trim((string) $input['reference']) : null,
                'note' => isset($input['note']) ? trim((string) $input['note']) : null,
            ];
            if ($canonical['payment_method'] === '') {
                throw ValidationException::withMessages(['payment_method' => ['Payment method is required.']]);
            }
            if ($key === '') {
                throw ValidationException::withMessages(['idempotency_key' => ['An idempotency key is required.']]);
            }
            foreach (['reference', 'note'] as $field) {
                if ($canonical[$field] === '') {
                    $canonical[$field] = null;
                }
            }
            if ($paidAt !== null) {
                $canonical['paid_at'] = $paidAt->toIso8601String();
            }
            $hash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
            $existing = EnrollmentPayment::query()->where('center_id', $center->id)->where('idempotency_key', $key)->first();
            if ($existing) {
                if (! hash_equals($existing->request_hash, $hash)) {
                    throw ValidationException::withMessages(['idempotency_key' => ['This idempotency key was already used for a different request.']]);
                }

                return ['payment' => $existing, 'summary' => $this->summaries->summarize($center, $locked), 'replayed' => true];
            }

            $paidMonths = (int) EnrollmentPayment::query()->where('center_id', $center->id)
                ->whereIn('enrollment_id', $lineage->pluck('id'))->whereNull('voided_at')->sum('months_covered');
            $from = CarbonImmutable::parse($root->billing_anchor_date->toDateString())->addMonthsNoOverflow($paidMonths);
            $until = CarbonImmutable::parse($root->billing_anchor_date->toDateString())
                ->addMonthsNoOverflow($paidMonths + $months);
            $payment = EnrollmentPayment::query()->create([
                'center_id' => $center->id, 'enrollment_id' => $locked->id,
                'amount' => BillingAmount::format($amount), 'currency' => $root->monthly_fee_currency_snapshot,
                'months_covered' => $months, 'coverage_from' => $from->toDateString(), 'coverage_until' => $until->toDateString(),
                'paid_at' => $paidAt ?? now('UTC'), 'payment_method' => $canonical['payment_method'],
                'reference' => $canonical['reference'], 'note' => $canonical['note'],
                'recorded_by_user_id' => $actor->id, 'idempotency_key' => $key, 'request_hash' => $hash,
            ]);

            return ['payment' => $payment, 'summary' => $this->summaries->summarize($center, $locked), 'replayed' => false];
        }, 3);
    }

    /** @param array<string, mixed> $input @return array{payment: EnrollmentPayment, voided_payment: EnrollmentPayment, summary: array<string, mixed>, replayed: bool} */
    public function correct(Center $center, Enrollment $enrollment, EnrollmentPayment $payment, User $actor, array $input, string $reason): array
    {
        return DB::transaction(function () use ($center, $enrollment, $payment, $actor, $input, $reason): array {
            $voidResult = $this->void($center, $enrollment, $payment, $actor, $reason);
            $recorded = $this->record($center, $enrollment, $actor, $input);
            if ($voidResult['replayed'] && ! $recorded['replayed']) {
                throw ValidationException::withMessages(['payment' => ['This payment was already corrected. Retry with the original idempotency key to retrieve the saved correction.']]);
            }

            return [
                'payment' => $recorded['payment'],
                'voided_payment' => $voidResult['payment'],
                'summary' => $recorded['summary'],
                'replayed' => $recorded['replayed'],
            ];
        }, 3);
    }

    /** @return array{payment: EnrollmentPayment, summary: array<string, mixed>, replayed: bool} */
    public function void(Center $center, Enrollment $enrollment, EnrollmentPayment $payment, User $actor, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => ['A reason is required to void a payment.']]);
        }

        return DB::transaction(function () use ($center, $enrollment, $payment, $actor, $reason): array {
            $lockedEnrollment = Enrollment::query()->forCenter($center->id)->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            $this->assertAdmin($center, $actor);
            $lineage = $this->summaries->lineage($center, $lockedEnrollment);
            $lockedPayment = EnrollmentPayment::query()->where('center_id', $center->id)
                ->whereIn('enrollment_id', $lineage->pluck('id'))->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($lockedPayment->voided_at !== null) {
                if ($lockedPayment->void_reason !== $reason) {
                    throw ValidationException::withMessages(['reason' => ['This payment was already voided with a different reason.']]);
                }

                return ['payment' => $lockedPayment, 'summary' => $this->summaries->summarize($center, $lockedEnrollment), 'replayed' => true];
            }
            $rootId = $lineage->first(fn (Enrollment $item) => $item->billing_origin_enrollment_id === null)?->id ?? $lockedEnrollment->id;
            Enrollment::query()->forCenter($center->id)->whereKey($rootId)->lockForUpdate()->firstOrFail();
            $latest = EnrollmentPayment::query()->where('center_id', $center->id)->whereIn('enrollment_id', $lineage->pluck('id'))
                ->whereNull('voided_at')->orderByDesc('coverage_until')->orderByDesc('id')->lockForUpdate()->first();
            if (! $latest || (int) $latest->id !== (int) $lockedPayment->id) {
                throw ValidationException::withMessages(['payment' => ['Only the latest non-voided payment can be voided.']]);
            }
            $lockedPayment->forceFill(['voided_at' => now('UTC'), 'voided_by_user_id' => $actor->id, 'void_reason' => $reason])->save();

            return ['payment' => $lockedPayment->fresh(), 'summary' => $this->summaries->summarize($center, $lockedEnrollment), 'replayed' => false];
        }, 3);
    }

    private function assertAdmin(Center $center, User $actor): void
    {
        $membership = CenterUser::query()->where('center_id', $center->id)->where('user_id', $actor->id)
            ->where('status', 'active')->whereHas('roles', fn ($query) => $query->where('key', 'center_admin'))->first();
        abort_unless($actor->isActive() && ($actor->isPlatformAdmin() || $membership), 403, 'An active center administrator membership is required.');
    }

    private function positiveAmount(mixed $amount): int
    {
        try {
            $cents = BillingAmount::toCents($amount);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['amount' => ['Amount must be a valid decimal with at most two fractional digits.']]);
        }
        if ($cents <= 0) {
            throw ValidationException::withMessages(['amount' => ['Amount must be greater than zero.']]);
        }

        return $cents;
    }
}
