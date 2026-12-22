<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Enrollment;
use App\Models\EnrollmentPayment;
use App\Services\Billing\EnrollmentBillingSummaryService;
use App\Services\Billing\EnrollmentMonthlyBillingService;
use App\Services\Billing\EnrollmentPaymentService;
use App\Support\CenterTimezoneResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class CenterAdminEnrollmentBillingController extends Controller
{
    public function show(Request $request, string $center, int $enrollment, CenterTimezoneResolver $timezones): JsonResponse
    {
        $center = $this->currentCenter($request);
        $record = Enrollment::query()->forCenter($center->id)->whereKey($enrollment)->firstOrFail();
        $lineage = app(EnrollmentBillingSummaryService::class)->lineage($center, $record);
        $payments = EnrollmentPayment::query()->where('center_id', $center->id)
            ->whereIn('enrollment_id', $lineage->pluck('id'))->with('recordedBy:id,name')->orderBy('coverage_from')->orderBy('id')->get();

        $voidablePaymentId = $this->voidablePaymentId($center, $lineage);

        return response()->json(['data' => [
            'enrollment_id' => $record->id,
            'billing_lineage_id' => (int) ($lineage->first(fn (Enrollment $item) => $item->billing_origin_enrollment_id === null)?->id ?? $record->id),
            'center_timezone' => $timezones->resolve($center),
            'voidable_payment_id' => $voidablePaymentId === null ? null : (int) $voidablePaymentId,
            'summary' => app(EnrollmentBillingSummaryService::class)->summarize($center, $record),
            'payments' => $payments->map(fn (EnrollmentPayment $payment): array => $this->paymentPayload($payment))->values(),
        ]]);
    }

    public function activate(Request $request, string $center, int $enrollment, EnrollmentMonthlyBillingService $billing): JsonResponse
    {
        $centerModel = $this->currentCenter($request);
        $data = $request->validate([
            'billing_anchor_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $record = Enrollment::query()->forCenter($centerModel->id)->whereKey($enrollment)->firstOrFail();
        $updated = $billing->activateExisting($centerModel, $record, $request->user(), $data['billing_anchor_date']);

        return response()->json(['data' => [
            'enrollment_id' => $updated->id,
            'summary' => app(EnrollmentBillingSummaryService::class)->summarize($centerModel, $updated),
            'voidable_payment_id' => $this->voidablePaymentIdForEnrollment($centerModel, $updated),
        ]]);
    }

    public function storePayment(Request $request, string $center, int $enrollment, EnrollmentPaymentService $payments): JsonResponse
    {
        $centerModel = $this->currentCenter($request);
        $data = $request->validate([
            'months_covered' => ['required', 'integer', 'min:1', 'max:1200'],
            'amount' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'payment_method' => ['required', 'string', 'max:100'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'note' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'idempotency_key' => ['required', 'string', 'max:120'],
        ]);
        $record = Enrollment::query()->forCenter($centerModel->id)->whereKey($enrollment)->firstOrFail();
        $result = $payments->record($centerModel, $record, $request->user(), $data);
        $lineage = app(EnrollmentBillingSummaryService::class)->lineage($centerModel, $record);

        return response()->json(['data' => [
            'payment' => $this->paymentPayload($result['payment']),
            'summary' => $result['summary'],
            'voidable_payment_id' => $this->voidablePaymentId($centerModel, $lineage),
            'replayed' => $result['replayed'],
        ]], $result['replayed'] ? 200 : 201);
    }

    public function voidPayment(Request $request, string $center, int $enrollment, int $payment, EnrollmentPaymentService $payments): JsonResponse
    {
        $centerModel = $this->currentCenter($request);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $record = Enrollment::query()->forCenter($centerModel->id)->whereKey($enrollment)->firstOrFail();
        $lineage = app(EnrollmentBillingSummaryService::class)->lineage($centerModel, $record);
        $paymentRecord = EnrollmentPayment::query()->where('center_id', $centerModel->id)
            ->whereIn('enrollment_id', $lineage->pluck('id'))->whereKey($payment)->firstOrFail();
        $result = $payments->void($centerModel, $record, $paymentRecord, $request->user(), $data['reason']);

        return response()->json(['data' => [
            'payment' => $this->paymentPayload($result['payment']),
            'summary' => $result['summary'],
            'voidable_payment_id' => $this->voidablePaymentId($centerModel, $lineage),
            'replayed' => $result['replayed'],
        ]]);
    }

    public function correctPayment(Request $request, string $center, int $enrollment, int $payment, EnrollmentPaymentService $payments): JsonResponse
    {
        $centerModel = $this->currentCenter($request);
        $data = $request->validate([
            'months_covered' => ['required', 'integer', 'min:1', 'max:1200'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'payment_method' => ['required', 'string', 'max:100'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'note' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'paid_at' => ['required', 'date'],
            'idempotency_key' => ['required', 'string', 'max:120'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $record = Enrollment::query()->forCenter($centerModel->id)->whereKey($enrollment)->firstOrFail();
        $lineage = app(EnrollmentBillingSummaryService::class)->lineage($centerModel, $record);
        $paymentRecord = EnrollmentPayment::query()->where('center_id', $centerModel->id)
            ->whereIn('enrollment_id', $lineage->pluck('id'))->whereKey($payment)->firstOrFail();
        $result = $payments->correct($centerModel, $record, $paymentRecord, $request->user(), $data, $data['reason']);

        return response()->json(['data' => [
            'payment' => $this->paymentPayload($result['payment']),
            'voided_payment' => $this->paymentPayload($result['voided_payment']),
            'summary' => $result['summary'],
            'voidable_payment_id' => $this->voidablePaymentId($centerModel, $lineage),
            'replayed' => $result['replayed'],
        ]], $result['replayed'] ? 200 : 201);
    }

    private function currentCenter(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center not found.');

        return $center;
    }

    /** @param Collection<int, Enrollment> $lineage */
    private function voidablePaymentId(Center $center, Collection $lineage): ?int
    {
        $id = EnrollmentPayment::query()->where('center_id', $center->id)
            ->whereIn('enrollment_id', $lineage->pluck('id'))->whereNull('voided_at')
            ->orderByDesc('coverage_until')->orderByDesc('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    private function voidablePaymentIdForEnrollment(Center $center, Enrollment $enrollment): ?int
    {
        $lineage = app(EnrollmentBillingSummaryService::class)->lineage($center, $enrollment);

        return $this->voidablePaymentId($center, $lineage);
    }

    /** @return array<string, mixed> */
    private function paymentPayload(EnrollmentPayment $payment): array
    {
        $payment->loadMissing('recordedBy:id,name');

        return [
            'id' => $payment->id, 'enrollment_id' => $payment->enrollment_id,
            'amount' => (string) $payment->amount, 'currency' => $payment->currency,
            'months_covered' => (int) $payment->months_covered,
            'coverage_from' => $payment->coverage_from->toDateString(), 'coverage_until' => $payment->coverage_until->toDateString(),
            'paid_at' => $payment->paid_at?->utc()->toIso8601String(), 'payment_method' => $payment->payment_method,
            'reference' => $payment->reference, 'note' => $payment->note,
            'recorded_by_user_id' => $payment->recorded_by_user_id,
            'recorded_by_name' => $payment->recordedBy?->name,
            'voided_at' => $payment->voided_at?->utc()->toIso8601String(),
            'voided_by_user_id' => $payment->voided_by_user_id, 'void_reason' => $payment->void_reason,
        ];
    }
}
