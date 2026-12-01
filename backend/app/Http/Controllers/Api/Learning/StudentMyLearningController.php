<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LessonProgress;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\LearningProgressionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentMyLearningController extends Controller
{
    public function __construct(private LearningProgressionService $progression) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive(), 403);

        $memberships = $user->centerMemberships()
            ->where('status', 'active')
            ->whereHas('roles', fn ($roles) => $roles->where('key', 'student'))
            ->with('center')
            ->get();

        $courses = collect();
        foreach ($memberships as $membership) {
            $center = $membership->center;
            if (! $center instanceof Center || ! $center->isActive()) {
                continue;
            }

            $profile = StudentProfile::query()
                ->where('center_id', $center->id)
                ->where('user_id', $user->id)
                ->where('status', StudentProfile::STATUS_ACTIVE)
                ->first();
            if (! $profile) {
                continue;
            }

            $enrollments = Enrollment::query()
                ->forCenter($center->id)
                ->forStudentProfile($profile->id)
                ->activeAt()
                ->whereHas('course', fn ($query) => $query->published())
                ->with('course.language:id,name', 'course.level:id,name')
                ->get();

            foreach ($enrollments as $enrollment) {
                $course = $enrollment->course;
                if (! $course instanceof Course || ! $course->isPublished()) {
                    continue;
                }
                if (($course->enrollment_mode === 'cohort_based' && ! $enrollment->cohort_id)
                    || ($course->enrollment_mode !== 'cohort_based' && $enrollment->cohort_id)) {
                    continue;
                }
                if ($enrollment->cohort_id && ! $enrollment->cohort()->where('center_id', $center->id)->where('course_id', $course->id)->whereIn('status', ['open', 'in_progress', 'completed'])->exists()) {
                    continue;
                }

                $lessons = $course->modules()->published()->with(['lessons' => fn ($query) => $query
                    ->published()->whereHas('publishedRevision', fn ($revision) => $revision->published())])
                    ->get()->flatMap(fn ($module) => $module->lessons)->values();
                $progress = LessonProgress::query()
                    ->where('center_id', $center->id)
                    ->where('student_profile_id', $profile->id)
                    ->whereIn('lesson_id', $lessons->pluck('id'))
                    ->get();
                $completed = $course->progression_mode === Course::PROGRESSION_SEQUENTIAL
                    ? collect($this->progression->lessonStates($course, $profile))->where('status', 'completed')->count()
                    : $progress->where('status', LessonProgress::STATUS_COMPLETED)->count();
                $lastAccessed = $progress->max('last_accessed_at');
                $key = $center->id.':'.$course->id;
                $courses->put($key, [
                    'center' => ['id' => $center->id, 'name' => $center->name, 'slug' => $center->slug],
                    'course' => [
                        'id' => $course->id,
                        'title' => $course->title,
                        'slug' => $course->slug,
                        'short_description' => $course->short_description,
                        'cover_image_url' => $course->cover_image_url,
                        'language' => $course->language?->name,
                        'level' => $course->level?->name,
                        'study_format' => $course->study_format,
                        'progression_mode' => $course->progression_mode ?? 'free',
                    ],
                    'progress' => [
                        'percentage' => $lessons->isEmpty() ? 0 : round(($completed / $lessons->count()) * 100, 1),
                        'completed_lessons' => $completed,
                        'total_lessons' => $lessons->count(),
                        'last_accessed_at' => $lastAccessed?->toIso8601String(),
                    ],
                ]);
            }
        }

        return response()->json(['data' => $courses->values()->sortBy(fn (array $item) => $item['course']['title'])->values()]);
    }
}
