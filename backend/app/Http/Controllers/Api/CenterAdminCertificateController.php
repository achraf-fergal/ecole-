<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Certificate;
use App\Models\User;
use App\Services\Learning\CenterReportingPeriodResolver;
use App\Services\Learning\LearningAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CenterAdminCertificateController extends Controller
{
    public function __construct(
        private CenterReportingPeriodResolver $reportingPeriods,
        private LearningAccessService $learningAccess,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        $timezone = $center->timezone ?: config('app.timezone', 'UTC');
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            abort(500, 'Center timezone configuration is invalid.');
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', Rule::in(['issued', 'revoked'])],
            'period' => ['nullable', 'string', Rule::in(['7d', '30d', '90d', 'all'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Certificate::query()
            ->where('center_id', $center->id)
            ->with([
                'course:id,center_id,title,slug,status',
                'studentProfile:id,center_id,user_id,student_code',
            ])
            ->when(isset($validated['course_id']), fn ($builder) => $builder->where('course_id', (int) $validated['course_id']));

        if (($validated['status'] ?? null) === 'issued') {
            $query->where('status', Certificate::STATUS_ISSUED)->whereNull('revoked_at');
        } elseif (($validated['status'] ?? null) === 'revoked') {
            $query->where(function ($builder): void {
                $builder->where('status', Certificate::STATUS_REVOKED)
                    ->orWhereNotNull('revoked_at');
            });
        }

        if (! empty($validated['period']) && $validated['period'] !== 'all') {
            $window = $this->reportingPeriods->resolve($center, $validated['period']);
            $query->where('issued_at', '>=', $window['starts_at'])
                ->where('issued_at', '<=', $window['ends_at']);
        }

        if (! empty($validated['search'])) {
            $search = trim((string) $validated['search']);
            $query->where(function ($builder) use ($search): void {
                $builder->where('certificate_number', 'like', "%{$search}%")
                    ->orWhere('student_name_snapshot', 'like', "%{$search}%")
                    ->orWhere('course_title_snapshot', 'like', "%{$search}%")
                    ->orWhereHas('studentProfile', fn ($profiles) => $profiles->where('student_code', 'like', "%{$search}%"));
            });
        }

        $records = $query->orderByDesc('issued_at')->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 20))
            ->withQueryString();

        $records->through(function (Certificate $certificate): array {
            return [
                'id' => $certificate->id,
                'certificate_number' => $certificate->certificate_number,
                'student_name' => $certificate->student_name_snapshot,
                'student_code' => $certificate->studentProfile?->student_code,
                'student_id' => $certificate->student_profile_id,
                'course_title' => $certificate->course_title_snapshot,
                'course_slug' => $certificate->course?->slug,
                'status' => $certificate->status,
                'issued_at' => $certificate->issued_at?->toIso8601String(),
                'revoked_at' => $certificate->revoked_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'center' => ['id' => $center->id, 'name' => $center->name, 'slug' => $center->slug],
            'certificates' => $records,
        ]);
    }

    public function revoke(Request $request): JsonResponse
    {
        $center = $request->attributes->get('current_center');
        $actor = $request->user();

        abort_unless(
            $center instanceof Center
                && $actor instanceof User
                && $this->learningAccess->isCenterOperationalAdmin($actor, $center),
            403,
            'Center administrator access required.'
        );

        $certificateId = (string) $request->route('certificate');
        abort_unless(ctype_digit($certificateId), 404, 'Certificate not found.');

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $record = DB::transaction(function () use ($center, $certificateId, $validated): Certificate {
            $certificate = Certificate::query()
                ->where('center_id', $center->id)
                ->whereKey((int) $certificateId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($certificate->status !== Certificate::STATUS_REVOKED || $certificate->revoked_at === null) {
                $certificate->forceFill([
                    'status' => Certificate::STATUS_REVOKED,
                    'revoked_at' => now(),
                    'revocation_reason' => $validated['reason'] ?? null,
                ])->save();
            }

            return $certificate->refresh();
        }, 3);

        return response()->json([
            'data' => [
                'id' => $record->id,
                'status' => $record->status,
                'revoked_at' => $record->revoked_at?->toIso8601String(),
            ],
        ]);
    }
}
