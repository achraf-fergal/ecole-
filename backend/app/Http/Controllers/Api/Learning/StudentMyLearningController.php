<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LessonProgress;
use App\Models\ModuleAssessment;
use App\Models\ModuleAssessmentAttempt;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\LearningProgressionService;
use App\Services\Learning\WeeklyTimetableService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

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
            $completed = collect($this->progression->lessonStates($course, $profile))->where('status', 'completed')->count();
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

    public function timetable(Request $request, WeeklyTimetableService $timetable): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive(), 403);

        $memberships = $user->centerMemberships()
            ->where('status', 'active')
            ->whereHas('roles', fn ($roles) => $roles->where('key', 'student'))
            ->with('center')
            ->get();
        $centers = $memberships->map(fn ($membership) => $membership->center)
            ->filter(fn ($center) => $center instanceof Center && $center->isActive())
            ->keyBy('id');
        $profiles = StudentProfile::query()
            ->where('user_id', $user->id)
            ->where('status', StudentProfile::STATUS_ACTIVE)
            ->whereIn('center_id', $centers->keys())
            ->get()
            ->keyBy('center_id');
        abort_if($centers->isEmpty() || $profiles->isEmpty(), 403, 'An active Student membership and profile are required.');

        $validated = $request->validate(['week_date' => ['nullable', 'date_format:Y-m-d']]);
        $weekDate = $validated['week_date'] ?? now($centers->first()->timezone ?: config('app.timezone', 'UTC'))->toDateString();
        $utcRangeStart = Carbon::createFromFormat('!Y-m-d', $weekDate, 'UTC')->startOfWeek(Carbon::MONDAY)->subDays(2);
        $utcRangeEnd = $utcRangeStart->copy()->addDays(11);

        $enrollments = Enrollment::query()
            ->whereIn('center_id', $centers->keys())
            ->whereIn('student_profile_id', $profiles->pluck('id'))
            ->whereNotNull('cohort_id')
            ->where('status', Enrollment::STATUS_ACTIVE)
            ->where('start_at', '<', $utcRangeEnd)
            ->where(function ($query) use ($utcRangeStart): void {
                $query->whereNull('end_at')->orWhere('end_at', '>=', $utcRangeStart);
            })
            ->whereHas('course', fn ($courses) => $courses->whereColumn('courses.center_id', 'enrollments.center_id')->published())
            ->with([
                'course:id,center_id,title,status',
                'cohort:id,center_id,course_id,name,status,starts_at,ends_at,location_label',
            ])
            ->get();

        $centerTimetables = [];
        foreach ($centers as $center) {
            $profile = $profiles->get($center->id);
            if (! $profile instanceof StudentProfile) {
                continue;
            }

            $centerEnrollments = $enrollments->filter(fn (Enrollment $enrollment): bool => (int) $enrollment->center_id === (int) $center->id
                && (int) $enrollment->student_profile_id === (int) $profile->id
                && $enrollment->cohort instanceof Cohort
                && (int) $enrollment->cohort->center_id === (int) $center->id
                && (int) $enrollment->cohort->course_id === (int) $enrollment->course_id
                && in_array($enrollment->cohort->status, [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS], true)
            );
            $cohortIds = $centerEnrollments->pluck('cohort_id')->unique()->values();
            $cohorts = $cohortIds->isEmpty()
                ? collect()
                : Cohort::query()
                    ->where('center_id', $center->id)
                    ->whereIn('id', $cohortIds)
                    ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS])
                    ->whereHas('course', fn ($courses) => $courses->published())
                    ->with('course:id,title,study_format')
                    ->get();
            $events = $timetable->occurrences($center, $cohorts, $weekDate)
                ->filter(function (array $event) use ($centerEnrollments): bool {
                    $occursAt = Carbon::parse($event['starts_at']);

                    return $centerEnrollments->contains(fn (Enrollment $enrollment): bool => (int) $enrollment->cohort_id === (int) $event['cohort_id']
                        && $enrollment->isActiveAt($occursAt)
                    );
                })
                ->map(function (array $event): array {
                    unset($event['teacher_user_ids']);

                    return $event;
                })
                ->values();
            $localWeekStart = Carbon::createFromFormat('!Y-m-d', $weekDate, $center->timezone ?: config('app.timezone', 'UTC'))->startOfWeek(Carbon::MONDAY);

            $centerTimetables[] = [
                'center' => ['id' => (int) $center->id, 'name' => $center->name, 'slug' => $center->slug, 'timezone' => $center->timezone ?: config('app.timezone', 'UTC')],
                'week_start' => $localWeekStart->toDateString(),
                'week_end' => $localWeekStart->copy()->addDays(6)->toDateString(),
                'events' => $events,
            ];
        }

        return response()->json(['data' => $centerTimetables])->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
