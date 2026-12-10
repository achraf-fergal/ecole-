<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Learning\LearningAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CenterAdminTeacherController extends Controller
{
    public function __construct(
        private LearningAccessService $learningAccess,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $actor = $request->user();
        abort_unless(
            $actor instanceof User && $this->learningAccess->isCenterOperationalAdmin($actor, $center),
            403,
            'Center administrator access required.'
        );

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'in:active,suspended,inactive'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $centerDate = $this->centerDate($center);

        $memberships = CenterUser::query()
            ->where('center_id', $center->id)
            ->whereHas('roles', fn ($roles) => $roles->where('key', 'teacher'))
            ->with([
                'user:id,name,email,status,created_at',
                'roles:id,key,name',
            ])
            ->when(! empty($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(! empty($validated['search']), function ($query) use ($validated): void {
                $search = trim((string) $validated['search']);
                $query->whereHas('user', function ($userQuery) use ($search): void {
                    $userQuery->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 15))
            ->withQueryString();

        $teacherUserIds = $memberships->getCollection()
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();

        $assignmentsByTeacher = $teacherUserIds === []
            ? collect()
            : TeachingAssignment::query()
                ->forCenter($center->id)
                ->whereIn('teacher_user_id', $teacherUserIds)
                ->get([
                    'id',
                    'teacher_user_id',
                    'course_id',
                    'cohort_id',
                    'assignment_scope',
                    'status',
                    'effective_from',
                    'effective_until',
                ])
                ->groupBy('teacher_user_id');

        $memberships->through(function (CenterUser $membership) use ($assignmentsByTeacher, $centerDate): array {
            $assignments = $assignmentsByTeacher->get($membership->user_id, collect());
            $summary = $this->summarizeAssignments($assignments, $centerDate);

            return [
                'user' => $membership->user ? [
                    'id' => $membership->user->id,
                    'name' => $membership->user->name,
                    'email' => $membership->user->email,
                    'status' => $membership->user->status,
                    'created_at' => $membership->user->created_at?->toIso8601String(),
                ] : null,
                'membership' => [
                    'id' => $membership->id,
                    'status' => $membership->status,
                    'roles' => $membership->roles->pluck('key')->values()->all(),
                    'joined_at' => $membership->created_at?->toIso8601String(),
                ],
                'assignment_counts' => $summary,
            ];
        });

        return response()->json([
            'center' => $this->centerPayload($center, $centerDate),
            'teachers' => $memberships,
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $actor = $request->user();
        abort_unless(
            $actor instanceof User && $this->learningAccess->isCenterOperationalAdmin($actor, $center),
            403,
            'Center administrator access required.'
        );

        $teacherId = (string) $request->route('teacher');
        abort_unless(ctype_digit($teacherId), 404, 'Teacher not found.');

        $membership = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', (int) $teacherId)
            ->whereHas('roles', fn ($roles) => $roles->where('key', 'teacher'))
            ->with([
                'user:id,name,email,status,created_at',
                'roles:id,key,name',
            ])
            ->firstOrFail();

        $centerDate = $this->centerDate($center);

        $assignments = TeachingAssignment::query()
            ->forCenter($center->id)
            ->forTeacher((int) $membership->user_id)
            ->with([
                'course:id,center_id,title,slug,status,study_format,enrollment_mode,starts_on,ends_on',
                'cohort:id,center_id,course_id,name,code,status,starts_at,ends_at,capacity',
                'assignedBy:id,name,email',
                'endedBy:id,name,email',
            ])
            ->orderByDesc('id')
            ->get();

        $currentCourseAssignments = [];
        $currentCohortAssignments = [];
        $scheduledAssignments = [];
        $historicalAssignments = [];

        foreach ($assignments as $assignment) {
            $bucket = $this->classifyAssignment($assignment, $centerDate);
            $dto = $this->assignmentPayload($assignment, $centerDate);

            if ($bucket === 'current_course') {
                $currentCourseAssignments[] = $dto;
            } elseif ($bucket === 'current_cohort') {
                $currentCohortAssignments[] = $dto;
            } elseif ($bucket === 'scheduled') {
                $scheduledAssignments[] = $dto;
            } else {
                $historicalAssignments[] = $dto;
            }
        }

        return response()->json([
            'center' => $this->centerPayload($center, $centerDate),
            'teacher' => [
                'user' => $membership->user ? [
                    'id' => $membership->user->id,
                    'name' => $membership->user->name,
                    'email' => $membership->user->email,
                    'status' => $membership->user->status,
                    'created_at' => $membership->user->created_at?->toIso8601String(),
                ] : null,
                'membership' => [
                    'id' => $membership->id,
                    'status' => $membership->status,
                    'roles' => $membership->roles->pluck('key')->values()->all(),
                    'joined_at' => $membership->created_at?->toIso8601String(),
                ],
                'summary' => $this->summarizeAssignments($assignments, $centerDate),
                'current_course_assignments' => $currentCourseAssignments,
                'current_cohort_assignments' => $currentCohortAssignments,
                'scheduled_assignments' => $scheduledAssignments,
                'historical_assignments' => $historicalAssignments,
            ],
        ]);
    }

    private function currentCenter(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        return $center;
    }

    private function centerDate(Center $center): string
    {
        return now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
    }

    /** @return array<string, mixed> */
    private function centerPayload(Center $center, string $centerDate): array
    {
        return [
            'id' => $center->id,
            'name' => $center->name,
            'slug' => $center->slug,
            'timezone' => $center->timezone ?: 'Africa/Casablanca',
            'effective_date' => $centerDate,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, TeachingAssignment>  $assignments
     * @return array<string, int>
     */
    private function summarizeAssignments($assignments, string $centerDate): array
    {
        $currentCourse = 0;
        $currentCohort = 0;
        $scheduled = 0;
        $historical = 0;
        $activeCourseIds = [];

        foreach ($assignments as $assignment) {
            $bucket = $this->classifyAssignment($assignment, $centerDate);
            if ($bucket === 'current_course') {
                $currentCourse++;
                $activeCourseIds[(int) $assignment->course_id] = true;
            } elseif ($bucket === 'current_cohort') {
                $currentCohort++;
                $activeCourseIds[(int) $assignment->course_id] = true;
            } elseif ($bucket === 'scheduled') {
                $scheduled++;
            } else {
                $historical++;
            }
        }

        return [
            'current_course_assignments' => $currentCourse,
            'current_cohort_assignments' => $currentCohort,
            'assigned_courses' => count($activeCourseIds),
            'scheduled_assignments' => $scheduled,
            'historical_assignments' => $historical,
            'total_assignments' => $assignments->count(),
        ];
    }

    private function classifyAssignment(TeachingAssignment $assignment, string $centerDate): string
    {
        if (in_array($assignment->status, [TeachingAssignment::STATUS_ENDED, TeachingAssignment::STATUS_CANCELLED], true)) {
            return 'historical';
        }

        $from = $assignment->effective_from?->toDateString();
        $until = $assignment->effective_until?->toDateString();

        if ($until !== null && $until <= $centerDate) {
            return 'historical';
        }

        if ($from !== null && $from > $centerDate) {
            return 'scheduled';
        }

        return $assignment->assignment_scope === TeachingAssignment::SCOPE_COURSE
            ? 'current_course'
            : 'current_cohort';
    }

    /** @return array<string, mixed> */
    private function assignmentPayload(TeachingAssignment $assignment, string $centerDate): array
    {
        $bucket = $this->classifyAssignment($assignment, $centerDate);
        $effectiveState = match ($bucket) {
            'current_course', 'current_cohort' => 'current',
            'scheduled' => 'scheduled',
            default => $assignment->status === TeachingAssignment::STATUS_CANCELLED
                ? 'cancelled'
                : ($assignment->status === TeachingAssignment::STATUS_ENDED ? 'ended' : 'expired'),
        };

        return [
            'id' => $assignment->id,
            'assignment_scope' => $assignment->assignment_scope,
            'role' => $assignment->role,
            'status' => $assignment->status,
            'effective_state' => $effectiveState,
            'effective_from' => $assignment->effective_from?->toDateString(),
            'effective_until' => $assignment->effective_until?->toDateString(),
            'ended_at' => $assignment->ended_at?->toIso8601String(),
            'end_reason' => $assignment->end_reason,
            'notes' => $assignment->notes,
            'created_at' => $assignment->created_at?->toIso8601String(),
            'course' => $assignment->course ? [
                'id' => $assignment->course->id,
                'title' => $assignment->course->title,
                'slug' => $assignment->course->slug,
                'status' => $assignment->course->status,
                'study_format' => $assignment->course->study_format,
                'enrollment_mode' => $assignment->course->enrollment_mode,
                'starts_on' => $assignment->course->starts_on?->toDateString(),
                'ends_on' => $assignment->course->ends_on?->toDateString(),
            ] : null,
            'cohort' => $assignment->cohort ? [
                'id' => $assignment->cohort->id,
                'name' => $assignment->cohort->name,
                'code' => $assignment->cohort->code,
                'status' => $assignment->cohort->status,
                'starts_at' => $assignment->cohort->starts_at?->toIso8601String(),
                'ends_at' => $assignment->cohort->ends_at?->toIso8601String(),
                'capacity' => $assignment->cohort->capacity,
            ] : null,
            'assigned_by' => $assignment->assignedBy ? [
                'id' => $assignment->assignedBy->id,
                'name' => $assignment->assignedBy->name,
                'email' => $assignment->assignedBy->email,
            ] : null,
            'ended_by' => $assignment->endedBy ? [
                'id' => $assignment->endedBy->id,
                'name' => $assignment->endedBy->name,
                'email' => $assignment->endedBy->email,
            ] : null,
        ];
    }
}
