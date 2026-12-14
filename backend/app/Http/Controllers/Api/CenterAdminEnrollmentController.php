<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Enrollment;
use App\Services\Learning\CenterActiveEnrollmentQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CenterAdminEnrollmentController extends Controller
{
    public function __construct(
        private CenterActiveEnrollmentQuery $activeEnrollmentQuery,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', Rule::in(Enrollment::STATUSES)],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'cohort_id' => ['nullable', 'integer', 'min:1'],
            'active_at' => ['nullable', Rule::in(['1', '0', 'true', 'false', true, false])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $now = now('UTC');
        $query = Enrollment::query()
            ->forCenter($center->id)
            ->with([
                'studentProfile:id,center_id,user_id,student_code,status',
                'studentProfile.user:id,name,email,status',
                'course:id,center_id,title,slug,status',
                'cohort:id,center_id,course_id,name,code,status',
            ])
            ->when(isset($validated['status']), fn ($builder) => $builder->where('status', $validated['status']))
            ->when(isset($validated['course_id']), fn ($builder) => $builder->where('course_id', (int) $validated['course_id']))
            ->when(isset($validated['cohort_id']), fn ($builder) => $builder->where('cohort_id', (int) $validated['cohort_id']));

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

        $enrollments = $query
            ->orderByDesc('start_at')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 20))
            ->withQueryString();

        $enrollments->through(function (Enrollment $enrollment): array {
            $student = $enrollment->studentProfile;
            $user = $student?->user;

            return [
                'id' => $enrollment->id,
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
            'center' => ['id' => $center->id, 'name' => $center->name, 'slug' => $center->slug],
            'enrollments' => $enrollments,
        ]);
    }
}
