<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LessonProgress;
use App\Models\ModuleAssessment;
use App\Models\ModuleAssessmentAttempt;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\LearningProgressionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentMyLearningController extends Controller
{
    public function __construct(
        private LearningProgressionService $progression,
        private LearningAccessService $learningAccess
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive(), 403);

        $memberships = $user->centerMemberships()
            ->where('status', 'active')
            ->whereHas('roles', fn ($roles) => $roles->where('key', 'student'))
            ->with('center')
            ->get();

        $activeCenters = $memberships->map(fn ($membership) => $membership->center)
            ->filter(fn ($center) => $center instanceof Center && $center->isActive())
            ->keyBy('id');
        $profiles = StudentProfile::query()
            ->where('user_id', $user->id)
            ->where('status', StudentProfile::STATUS_ACTIVE)
            ->whereIn('center_id', $activeCenters->keys())
            ->get()
            ->keyBy('center_id');

        abort_if($activeCenters->isEmpty() || $profiles->isEmpty(), 403, 'An active Student membership and profile are required.');

        $courses = collect();
        $enrollments = Enrollment::query()
            ->whereIn('center_id', $activeCenters->keys())
            ->whereIn('student_profile_id', $profiles->pluck('id'))
            ->activeAt()
            ->whereHas('course', fn ($query) => $query->whereColumn('courses.center_id', 'enrollments.center_id')->published())
            ->with('cohort:id,center_id,course_id,status', 'course.language:id,name', 'course.level:id,name')
            ->get();

        foreach ($enrollments as $enrollment) {
            $center = $activeCenters->get($enrollment->center_id);
            $profile = $profiles->get($enrollment->center_id);
            if (! $center instanceof Center || ! $profile instanceof StudentProfile || (int) $profile->id !== (int) $enrollment->student_profile_id) {
                continue;
            }

            $course = $enrollment->course;
            if (! $course instanceof Course || (int) $course->center_id !== (int) $center->id || ! $course->isPublished()) {
                continue;
            }
            if (! $this->learningAccess->canAccessCourse($user, $course, $center)) {
                continue;
            }
            if (($course->enrollment_mode === 'cohort_based' && ! $enrollment->cohort_id)
                || ($course->enrollment_mode !== 'cohort_based' && $enrollment->cohort_id)) {
                continue;
            }
            if ($enrollment->cohort_id && (
                ! $enrollment->cohort
                || (int) $enrollment->cohort->center_id !== (int) $center->id
                || (int) $enrollment->cohort->course_id !== (int) $course->id
                || ! in_array($enrollment->cohort->status, ['open', 'in_progress', 'completed'], true)
            )) {
                continue;
            }

            $key = $center->id.':'.$course->id;
            if ($courses->has($key)) {
                continue;
            }

            $modules = $course->modules()->published()->with(['lessons' => fn ($query) => $query
                ->published()->whereHas('publishedRevision', fn ($revision) => $revision->published())])
                ->get();
            $lessons = $modules->flatMap(fn ($module) => $module->lessons)->values();
            $progress = LessonProgress::query()
                ->where('center_id', $center->id)
                ->where('student_profile_id', $profile->id)
                ->whereIn('lesson_id', $lessons->pluck('id'))
                ->get();
            $completed = $course->progression_mode === Course::PROGRESSION_SEQUENTIAL
                ? collect($this->progression->lessonStates($course, $profile))->where('status', 'completed')->count()
                : $progress->where('status', LessonProgress::STATUS_COMPLETED)->count();
            $lastAccessed = $progress->max('last_accessed_at');
            $assessments = ModuleAssessment::query()
                ->where('center_id', $center->id)
                ->where('course_id', $course->id)
                ->whereIn('course_module_id', $modules->pluck('id'))
                ->where('status', 'published')
                ->whereHas('publishedRevision', fn (Builder $query) => $query
                    ->where('status', 'published')
                    ->where('published_at', '<=', now()))
                ->with('publishedRevision')
                ->get()
                ->filter(fn (ModuleAssessment $assessment): bool => $assessment->publishedRevision !== null)
                ->keyBy('published_revision_id');
            $passedAssessmentIds = $assessments->isEmpty()
                ? collect()
                : ModuleAssessmentAttempt::query()
                    ->where('center_id', $center->id)
                    ->where('student_profile_id', $profile->id)
                    ->whereIn('module_assessment_revision_id', $assessments->keys())
                    ->where('status', 'graded')
                    ->where('passed', true)
                    ->pluck('module_assessment_id')
                    ->unique();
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
                    'completed_assessments' => $assessments->whereIn('id', $passedAssessmentIds)->count(),
                    'total_assessments' => $assessments->count(),
                ],
            ]);
        }

        return response()->json(['data' => $courses->values()->sortBy(fn (array $item) => $item['course']['title'])->values()])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
