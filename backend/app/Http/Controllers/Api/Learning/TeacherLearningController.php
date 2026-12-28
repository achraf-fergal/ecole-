<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\WeeklyTimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class TeacherLearningController extends Controller
{
    public function __construct(private LearningAccessService $learningAccess) {}

    public function courses(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $centerDate = now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRoleInCenter($center, 'teacher'), 403);

        $courses = Course::query()
            ->where('center_id', $center->id)
            ->published()
            ->whereHas('teachingAssignments', function ($assignments) use ($user, $center, $centerDate): void {
                $assignments
                    ->forCenter($center->id)
                    ->forTeacher($user->id)
                    ->effectiveOn($centerDate)
                    ->where(function ($scopeQuery): void {
                        $scopeQuery->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
                            ->orWhere(function ($cohortScope): void {
                                $cohortScope->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                                    ->whereHas('cohort', fn ($cohorts) => $cohorts->whereIn('status', [
                                        Cohort::STATUS_OPEN,
                                        Cohort::STATUS_IN_PROGRESS,
                                        Cohort::STATUS_COMPLETED,
                                    ]));
                            });
                    });
            })
            ->withCount(['cohorts as assigned_cohort_count' => fn ($cohorts) => $cohorts
                ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED])
                ->where(function ($query) use ($user, $center, $centerDate): void {
                    $query->whereHas('teachingAssignments', fn ($assignments) => $assignments
                        ->forCenter($center->id)
                        ->forTeacher($user->id)
                        ->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                        ->effectiveOn($centerDate))
                        ->orWhereHas('course.teachingAssignments', fn ($assignments) => $assignments
                            ->forCenter($center->id)
                            ->forTeacher($user->id)
                            ->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
                            ->effectiveOn($centerDate));
                })])
            ->with(['language:id,name', 'level:id,name'])
            ->orderBy('title')
            ->get();

        return response()->json(['data' => $courses->map(fn (Course $course): array => [
            'id' => $course->id,
            'title' => $course->title,
            'slug' => $course->slug,
            'short_description' => $course->short_description,
            'cover_image_url' => $course->cover_image_url,
            'study_format' => $course->study_format,
            'enrollment_mode' => $course->enrollment_mode,
            'status' => $course->status,
            'language' => $course->language?->name,
            'level' => $course->level?->name,
            'assigned_cohort_count' => (int) $course->assigned_cohort_count,
        ])->values()]);
    }

    public function cohorts(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $centerDate = now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRoleInCenter($center, 'teacher'), 403);

        $cohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED])
            ->whereHas('course', fn ($courses) => $courses->published())
            ->where(function ($query) use ($user, $center, $centerDate): void {
                $query->whereHas('teachingAssignments', fn ($assignments) => $assignments
                    ->forCenter($center->id)
                    ->forTeacher($user->id)
                    ->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                    ->effectiveOn($centerDate))
                    ->orWhereHas('course.teachingAssignments', fn ($assignments) => $assignments
                        ->forCenter($center->id)
                        ->forTeacher($user->id)
                        ->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
                        ->effectiveOn($centerDate));
            })
            ->with('course:id,title,slug,cover_image_url,study_format,enrollment_mode')
            ->withCount(['activeEnrollments as active_student_count'])
            ->orderBy('starts_at')->orderBy('id')->get();

        return response()->json(['data' => $cohorts->map(fn (Cohort $cohort): array => [
            'id' => $cohort->id,
            'name' => $cohort->name,
            'code' => $cohort->code,
            'status' => $cohort->status,
            'starts_at' => $cohort->starts_at?->toIso8601String(),
            'ends_at' => $cohort->ends_at?->toIso8601String(),
            'active_student_count' => (int) $cohort->active_student_count,
            'course' => $cohort->course,
        ])->values()]);
    }

    public function timetable(Request $request, WeeklyTimetableService $timetable): JsonResponse
    {
        $center = $this->currentCenter($request);
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRoleInCenter($center, 'teacher'), 403);

        $timezone = $center->timezone ?: config('app.timezone', 'UTC');
        $validated = $request->validate(['week_date' => ['nullable', 'date_format:Y-m-d']]);
        $weekStart = Carbon::createFromFormat('!Y-m-d', $validated['week_date'] ?? now($timezone)->toDateString(), $timezone)->startOfWeek(Carbon::MONDAY);
        $weekStartDate = $weekStart->toDateString();
        $lastDate = $weekStart->copy()->addDays(6)->toDateString();

        $assignmentForWeek = function ($assignments) use ($center, $user, $weekStartDate, $lastDate): void {
            $assignments->forCenter((int) $center->id)
                ->forTeacher((int) $user->id)
                ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
                ->where(function ($dates) use ($lastDate): void {
                    $dates->whereNull('effective_from')->orWhereDate('effective_from', '<=', $lastDate);
                })
                ->where(function ($dates) use ($weekStartDate): void {
                    $dates->whereNull('effective_until')->orWhereDate('effective_until', '>', $weekStartDate);
                });
        };

        $cohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS])
            ->whereHas('course', fn ($courses) => $courses->published()->whereIn('study_format', ['in_person', 'hybrid']))
            ->where(function ($query) use ($assignmentForWeek): void {
                $query->whereHas('teachingAssignments', function ($assignments) use ($assignmentForWeek): void {
                    $assignmentForWeek($assignments);
                    $assignments->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE]);
                });
            })
            ->with('course:id,title,study_format')
            ->orderBy('id')
            ->get();

        $events = $timetable->occurrences($center, $cohorts, $weekStartDate)
            ->filter(fn (array $event): bool => in_array((int) $user->id, $event['teacher_user_ids'], true))
            ->map(function (array $event): array {
                unset($event['teacher_user_ids']);

                return $event;
            })->values();

        return response()->json(['data' => [
            'center' => ['id' => (int) $center->id, 'name' => $center->name, 'slug' => $center->slug, 'timezone' => $timezone],
            'week_start' => $weekStartDate,
            'week_end' => $lastDate,
            'events' => $events,
        ]])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function showCourse(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $course = $this->resolveCourse($center, $request->route('course'));
        $user = $request->user();
        abort_unless($user instanceof User && $this->learningAccess->canTeachCourse($user, $course, $center), 403);

        $cohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->where('course_id', $course->id)
            ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED])
            ->withCount(['activeEnrollments as active_student_count'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Cohort $cohort): bool => $this->learningAccess->canAccessCohort($user, $cohort, $center))
            ->values();

        return response()->json(['data' => [
            'course' => [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'short_description' => $course->short_description,
                'description' => $course->description,
                'cover_image_url' => $course->cover_image_url,
                'study_format' => $course->study_format,
                'enrollment_mode' => $course->enrollment_mode,
                'status' => $course->status,
                'language' => $course->language()->value('name'),
                'level' => $course->level()->value('name'),
                'progression_mode' => $course->progression_mode ?? 'free',
                'assigned_cohort_count' => $cohorts->count(),
            ],
            'cohorts' => $cohorts->map(fn (Cohort $cohort): array => [
                'id' => $cohort->id,
                'name' => $cohort->name,
                'code' => $cohort->code,
                'status' => $cohort->status,
                'starts_at' => $cohort->starts_at?->toIso8601String(),
                'ends_at' => $cohort->ends_at?->toIso8601String(),
                'active_student_count' => (int) $cohort->active_student_count,
                'course' => ['id' => $course->id, 'title' => $course->title, 'slug' => $course->slug],
            ])->values(),
            'overview' => route('api.centers.teacher.learning.overview', ['center' => $center->slug, 'course' => $course->slug]),
        ]]);
    }

    public function cohortRoster(Request $request, string $center, int $cohort): JsonResponse
    {
        $centerModel = $this->currentCenter($request);
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Authentication required.');

        $cohortModel = Cohort::query()
            ->forCenter($centerModel->id)
            ->whereKey($cohort)
            ->firstOrFail();

        abort_unless($this->learningAccess->canAccessCohort($user, $cohortModel, $centerModel), 403, 'You are not assigned to this class group.');

        $enrollments = Enrollment::query()
            ->forCenter($centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->activeAt()
            ->with('studentProfile.user:id,name,email')
            ->orderBy('id')
            ->get()
            ->map(fn (Enrollment $enrollment): array => [
                'id' => $enrollment->id,
                'status' => $enrollment->status,
                'student_profile_id' => $enrollment->student_profile_id,
                'student_code' => $enrollment->studentProfile?->student_code,
                'student' => $enrollment->studentProfile?->user ? [
                    'id' => $enrollment->studentProfile->user->id,
                    'name' => $enrollment->studentProfile->user->name,
                    'email' => $enrollment->studentProfile->user->email,
                ] : null,
            ])
            ->values();

        return response()->json([
            'cohort' => [
                'id' => $cohortModel->id,
                'name' => $cohortModel->name,
                'status' => $cohortModel->status,
            ],
            'students' => $enrollments,
        ]);
    }

    private function currentCenter(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center not found.');

        return $center;
    }

    private function resolveCourse(Center $center, mixed $param): Course
    {
        $query = Course::query()->where('center_id', $center->id);
        $param = (string) $param;

        return (ctype_digit($param) ? $query->whereKey((int) $param) : $query->where('slug', $param))->firstOrFail();
    }
}
