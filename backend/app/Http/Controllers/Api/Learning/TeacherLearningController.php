<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\User;
use App\Services\Learning\LearningAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeacherLearningController extends Controller
{
    public function __construct(private LearningAccessService $learningAccess) {}

    public function courses(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRoleInCenter($center, 'teacher'), 403);

        $courses = Course::query()
            ->where('center_id', $center->id)
            ->published()
            ->where(function ($query) use ($user, $center): void {
                $query->whereHas('teachers', fn ($teachers) => $teachers
                    ->where('users.id', $user->id)
                    ->where('course_teachers.center_id', $center->id))
                    ->orWhereHas('cohorts', fn ($cohorts) => $cohorts
                        ->where('teacher_user_id', $user->id)
                        ->where('center_id', $center->id)
                        ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED]));
            })
            ->withCount(['cohorts as assigned_cohort_count' => fn ($cohorts) => $cohorts
                ->where('teacher_user_id', $user->id)
                ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED])])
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
        $user = $request->user();

        $cohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->where('teacher_user_id', $user->id)
            ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED])
            ->whereHas('course', fn ($courses) => $courses->published())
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

    public function showCourse(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $course = $this->resolveCourse($center, $request->route('course'));
        abort_unless($this->learningAccess->canTeachCourse($request->user(), $course, $center), 403);

        $cohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->where('course_id', $course->id)
            ->where('teacher_user_id', $request->user()->id)
            ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED])
            ->withCount(['activeEnrollments as active_student_count'])
            ->orderBy('starts_at')->orderBy('id')->get();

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
