<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentPayment;
use App\Models\StudentProfile;
use App\Services\Billing\EnrollmentBillingSummaryService;
use App\Services\Learning\CenterActiveEnrollmentQuery;
use App\Support\CenterTimezoneResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CenterAdminEnrollmentController extends Controller
{
    public function __construct(
        private CenterActiveEnrollmentQuery $activeEnrollmentQuery,
    ) {}

    public function index(Request $request, CenterTimezoneResolver $timezones, EnrollmentBillingSummaryService $billingSummaries): JsonResponse
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', Rule::in(Enrollment::STATUSES)],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'cohort_id' => ['nullable', 'integer', 'min:1'],
            'active_at' => ['nullable', Rule::in(['1', '0', 'true', 'false', true, false])],
            'sort' => ['nullable', Rule::in(['expiry', 'course', 'paid_at', 'student'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $now = now('UTC');
        $query = Enrollment::query()
            ->forCenter($center->id)
            ->with([
                'studentProfile:id,center_id,user_id,student_code,status',
                'studentProfile.user:id,name,email,status',
                'course:id,center_id,title,slug,status,pricing_mode,enrollment_mode,study_format,price,monthly_billing_enabled,monthly_fee_amount,currency',
                'cohort:id,center_id,course_id,name,code,status',
            ])
            ->when(isset($validated['status']), fn ($builder) => $builder->where('status', $validated['status']))
            ->when(isset($validated['course_id']), fn ($builder) => $builder->where('course_id', (int) $validated['course_id']))
            ->when(isset($validated['cohort_id']), fn ($builder) => $builder->where('cohort_id', (int) $validated['cohort_id']));

        $query->whereNotExists(function ($newerEnrollments): void {
            $newerEnrollments->selectRaw('1')->from('enrollments as newer_enrollments')
                ->whereColumn('newer_enrollments.center_id', 'enrollments.center_id')
                ->whereRaw('COALESCE(newer_enrollments.billing_origin_enrollment_id, newer_enrollments.id) = COALESCE(enrollments.billing_origin_enrollment_id, enrollments.id)')
                ->whereColumn('newer_enrollments.id', '>', 'enrollments.id');
        });

        if (filter_var($validated['active_at'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->activeEnrollmentQuery->apply($query, $center, $now);
        }

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $query->where(function ($builder) use ($search): void {
                $builder->whereHas('studentProfile', function ($profiles) use ($search): void {
                    $profiles->where('student_code', 'like', "%{$search}%")
                        ->orWhereHas('user', fn ($users) => $users
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%"));
                })->orWhereHas('course', fn ($courses) => $courses->where('title', 'like', "%{$search}%"));
            });
        }

        $lineageEnrollmentIds = static function ($builder): void {
            $builder->select('lineage_enrollments.id')->from('enrollments as lineage_enrollments')
                ->whereColumn('lineage_enrollments.center_id', 'enrollments.center_id')
                ->whereRaw('COALESCE(lineage_enrollments.billing_origin_enrollment_id, lineage_enrollments.id) = COALESCE(enrollments.billing_origin_enrollment_id, enrollments.id)');
        };
        $query->select('enrollments.*')
            ->selectSub(EnrollmentPayment::query()->selectRaw('MAX(coverage_until)')
                ->whereColumn('center_id', 'enrollments.center_id')->whereNull('voided_at')
                ->whereIn('enrollment_id', $lineageEnrollmentIds), 'latest_coverage_until')
            ->selectSub(EnrollmentPayment::query()->selectRaw('MAX(paid_at)')
                ->whereColumn('center_id', 'enrollments.center_id')->whereNull('voided_at')
                ->whereIn('enrollment_id', $lineageEnrollmentIds), 'latest_paid_at');

        match ($validated['sort'] ?? 'expiry') {
            'course' => $query->orderBy(Course::query()->select('title')->whereColumn('courses.id', 'enrollments.course_id'))
                ->orderByDesc('enrollments.id'),
            'paid_at' => $query->orderByDesc('latest_paid_at')->orderByDesc('enrollments.id'),
            'student' => $query->orderBy(StudentProfile::query()->join('users', 'users.id', '=', 'student_profiles.user_id')->select('users.name')
                ->whereColumn('student_profiles.id', 'enrollments.student_profile_id'))
                ->orderByDesc('enrollments.id'),
            default => $query->orderByRaw('CASE WHEN COALESCE(latest_coverage_until, enrollments.billing_anchor_date) IS NULL THEN 1 ELSE 0 END')
                ->orderByRaw('COALESCE(latest_coverage_until, enrollments.billing_anchor_date) ASC')
                ->orderByDesc('enrollments.id'),
        };

        $enrollments = $query
            ->paginate((int) ($validated['per_page'] ?? 20))
            ->withQueryString();

        $summaryByEnrollment = $billingSummaries->summarizeMany($center, collect($enrollments->items()));
        $enrollments->through(function (Enrollment $enrollment) use ($summaryByEnrollment): array {
            $student = $enrollment->studentProfile;
            $user = $student?->user;

            return [
                'id' => $enrollment->id,
                'billing_lineage_id' => (int) ($enrollment->billing_origin_enrollment_id ?? $enrollment->id),
                'billing_summary' => $summaryByEnrollment[$enrollment->id] ?? null,
                'last_paid_at' => $enrollment->latest_paid_at,
                'status' => $enrollment->status,
                'start_at' => $enrollment->start_at?->toIso8601String(),
                'end_at' => $enrollment->end_at?->toIso8601String(),
                'financial_confirmed_at' => $enrollment->financial_confirmed_at?->toIso8601String(),
                'student' => $student ? [
                    'id' => $student->id,
                    'student_code' => $student->student_code,
                    'status' => $student->status,
                    'name' => $user?->name,
                    'email' => $user?->email,
                ] : null,
                'course' => $enrollment->course ? [
                    'id' => $enrollment->course->id,
                    'title' => $enrollment->course->title,
                    'slug' => $enrollment->course->slug,
                    'status' => $enrollment->course->status,
                    'pricing_mode' => $enrollment->course->pricing_mode,
                    'enrollment_mode' => $enrollment->course->enrollment_mode,
                    'study_format' => $enrollment->course->study_format,
                    'price' => $enrollment->course->price === null ? null : (string) $enrollment->course->price,
                    'monthly_billing_enabled' => (bool) $enrollment->course->monthly_billing_enabled,
                    'monthly_fee_amount' => $enrollment->course->monthly_fee_amount === null ? null : (string) $enrollment->course->monthly_fee_amount,
                    'currency' => $enrollment->course->currency,
                ] : null,
                'cohort' => $enrollment->cohort ? [
                    'id' => $enrollment->cohort->id,
                    'name' => $enrollment->cohort->name,
                    'code' => $enrollment->cohort->code,
                    'status' => $enrollment->cohort->status,
                ] : null,
            ];
        });

        return response()->json([
            'center' => [
                'id' => $center->id,
                'name' => $center->name,
                'slug' => $center->slug,
                'timezone' => $timezones->resolve($center),
            ],
            'enrollments' => $enrollments,
        ]);
    }
}
