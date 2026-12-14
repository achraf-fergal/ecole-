<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Certificate;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class CenterAdminCertificateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(['all', 'issued', 'revoked'])],
            'period' => ['nullable', Rule::in(['7d', '30d', '90d', 'all'])],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $timezone = is_string($center->timezone) ? trim($center->timezone) : '';
        if ($timezone === '' || ! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            report(new \InvalidArgumentException("Center {$center->id} has an invalid IANA timezone."));
            abort(500, 'Center timezone configuration is invalid.');
        }

        $centerNow = Carbon::now($timezone);

        $nowUtc = $centerNow->copy()->utc();
        $period = $validated['period'] ?? '30d';
        $days = match ($period) {
            '7d' => 7,
            '90d' => 90,
            default => 30,
        };
        $startUtc = $centerNow->copy()->subDays($days)->utc();

        $certificates = Certificate::query()
            ->where('center_id', $center->id)
            ->with([
                'course' => fn ($query) => $query->where('center_id', $center->id)->select(['id', 'center_id', 'title', 'slug']),
                'studentProfile' => fn ($query) => $query->where('center_id', $center->id)->select(['id', 'center_id', 'user_id', 'student_code']),
                'studentProfile.user:id,name,email',
            ])
            ->when(($validated['status'] ?? 'all') === 'issued', fn (Builder $query) => $query
                ->where('status', Certificate::STATUS_ISSUED)->whereNull('revoked_at'))
            ->when(($validated['status'] ?? 'all') === 'revoked', fn (Builder $query) => $query->where(function (Builder $sub): void {
                $sub->where('status', Certificate::STATUS_REVOKED)->orWhereNotNull('revoked_at');
            }))
            ->when($period !== 'all', fn (Builder $query) => $query
                ->where('issued_at', '>=', $startUtc)->where('issued_at', '<=', $nowUtc))
            ->when(! empty($validated['course_id']), fn (Builder $query) => $query->where('course_id', (int) $validated['course_id']))
            ->when(! empty($validated['search']), function (Builder $query) use ($validated, $center): void {
                $term = '%'.trim((string) $validated['search']).'%';
                $query->where(function (Builder $sub) use ($term, $center): void {
                    $sub->where('certificate_number', 'like', $term)
                        ->orWhere('student_name_snapshot', 'like', $term)
                        ->orWhere('course_title_snapshot', 'like', $term)
                        ->orWhereHas('studentProfile', function (Builder $profile) use ($center, $term): void {
                            $profile->where('center_id', $center->id)
                                ->whereHas('user', fn (Builder $user) => $user->where('name', 'like', $term)->orWhere('email', 'like', $term));
                        });
                });
            })
            ->orderByDesc('issued_at')->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 15))->withQueryString();

        $certificates->through(function (Certificate $certificate): array {
            $revoked = $certificate->status === Certificate::STATUS_REVOKED || $certificate->revoked_at !== null;

            return [
                'id' => $certificate->id,
                'certificate_number' => $certificate->certificate_number,
                'status' => $revoked ? 'revoked' : 'issued',
                'issued_at' => $certificate->issued_at?->toIso8601String(),
                'revoked_at' => $certificate->revoked_at?->toIso8601String(),
                'revocation_reason' => $certificate->revocation_reason,
                'student' => [
                    'id' => $certificate->student_profile_id,
                    'student_code' => $certificate->studentProfile?->student_code,
                    'name' => $certificate->student_name_snapshot ?: $certificate->studentProfile?->user?->name,
                    'email' => $certificate->studentProfile?->user?->email,
                ],
                'course' => [
                    'id' => $certificate->course_id,
                    'title' => $certificate->course_title_snapshot ?: $certificate->course?->title,
                    'slug' => $certificate->course?->slug,
                ],
            ];
        });

        return response()->json([
            'center' => ['id' => $center->id, 'name' => $center->name, 'slug' => $center->slug, 'timezone' => $center->timezone],
            'reporting_period' => [
                'key' => $period,
                'starts_at' => $period === 'all' ? null : $startUtc->toIso8601String(),
                'ends_at' => $nowUtc->toIso8601String(),
            ],
            'certificates' => $certificates,
            'filter_options' => ['courses' => $center->courses()->orderBy('title')->get(['id', 'title', 'slug', 'status'])],
        ]);
    }
}
