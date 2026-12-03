<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Learning\LearningOverviewResource;
use App\Models\Center;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Exercise;
use App\Models\LessonProgress;
use App\Models\ModuleAssessment;
use App\Models\StudentProfile;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\LearningProgressionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class LearningOverviewController extends Controller
{
    public function __construct(
        protected LearningAccessService $learningAccess,
        protected LearningProgressionService $progression
    ) {}

    public function __invoke(Request $request): LearningOverviewResource
    {
        $center = $this->currentCenter($request);

        $course = $this->resolveCourse(
            $center,
            $request->route('course')
        );
        $course->loadMissing(['language:id,name', 'level:id,name']);

        $isTeacher = $request->routeIs('api.centers.teacher.learning.*');

        if ($isTeacher) {
            abort_unless(
                $this->learningAccess->canTeachCourse($request->user(), $course, $center),
                403,
                'Teacher assignment required.'
            );
        } else {
            Gate::authorize('viewLearning', [$course, $center]);
        }

        $isAdminPreview = ! $isTeacher && $this->learningAccess
            ->isAdministrativeViewer(
                $request->user(),
                $center
            );

        $studentProfile = $isAdminPreview || $isTeacher
            ? null
            : $this->resolveStudentProfile($request, $center);

        // Students receive published content only.
        // Administrators receive all module and lesson statuses.
        $modulesQuery = CourseModule::query()
            ->forCenter($center->id)
            ->where('course_id', $course->id);

        if (! $isAdminPreview) {
            $modulesQuery->published();
        }

        $modules = $modulesQuery
            ->with([
                'lessons' => function ($query) use (
                    $center,
                    $isAdminPreview
                ): void {
                    $query->forCenter($center->id);

                    if (! $isAdminPreview) {
                        $query
                            ->published()
                            ->whereHas(
                                'publishedRevision',
                                function (Builder $revisionQuery): void {
                                    $revisionQuery->published();
                                }
                            );
                    }
                },
            ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $lessonIds = $modules
            ->flatMap(
                fn ($module) => $module->lessons->pluck('id')
            )
            ->values();

        // Administrator previews never load or expose student progress.
        $progressByLesson = collect();

        if (! $isAdminPreview && $studentProfile !== null && $lessonIds->isNotEmpty()) {
            $progressByLesson = LessonProgress::query()
                ->where('center_id', $center->id)
                ->where('student_profile_id', $studentProfile->id)
                ->whereIn('lesson_id', $lessonIds)
                ->get()
                ->keyBy('lesson_id');
        }

        $totalLessons = (int) $modules->sum(
            fn ($module) => $module->lessons->count()
        );

        $completedLessons = $progressByLesson
            ->where('status', LessonProgress::STATUS_COMPLETED)
            ->count();

        $inProgressLessons = $progressByLesson
            ->where('status', LessonProgress::STATUS_IN_PROGRESS)
            ->count();

        $completionPercentage = $totalLessons > 0
            ? round(($completedLessons / $totalLessons) * 100, 1)
            : 0;

        $stepStates = ! $isAdminPreview && $studentProfile instanceof StudentProfile
            ? $this->progression->lessonStates($course, $studentProfile)
            : [];
        if ($studentProfile instanceof StudentProfile) {
            $completedLessons = collect($stepStates)->where('status', 'completed')->count();
            $inProgressLessons = collect($stepStates)->where('status', 'in_progress')->count();
            $completionPercentage = $totalLessons > 0 ? round(($completedLessons / $totalLessons) * 100, 1) : 0;
        }

        $assessmentsByModule = [];
        foreach ($modules as $module) {
            $assessment = ModuleAssessment::query()->where('center_id', $center->id)->where('course_id', $course->id)
                ->where('course_module_id', $module->id)->where('status', 'published')->with('publishedRevision')->first();
            if (! $assessment?->publishedRevision) {
                continue;
            }
            if ($isAdminPreview || ! $studentProfile) {
                $assessmentsByModule[$module->id] = [
                    'status' => 'available', 'title' => $assessment->publishedRevision->title,
                    'revision_id' => $assessment->publishedRevision->id, 'attempts_remaining' => null,
                ];
            } else {
                $assessmentsByModule[$module->id] = $this->progression->moduleAssessmentState($course, $module, $studentProfile);
            }
        }

        $finalExam = Exercise::query()
            ->where('center_id', $center->id)
            ->where('course_final_exam_course_id', $course->id)
            ->where('assessment_type', Exercise::TYPE_COURSE_FINAL)
            ->with('publishedFinalExamRevision')
            ->first();

        $finalExamSummary = null;
        if ($isTeacher) {
            $finalExamSummary = [
                'status' => 'available',
                'title' => $finalExam?->publishedFinalExamRevision?->title ?? $finalExam?->title ?? 'Course Final Exam',
                'revision_id' => $finalExam?->published_final_exam_revision_id,
                'attempts_remaining' => null,
                'reasons' => [],
            ];
        } elseif ($isAdminPreview && $finalExam?->publishedFinalExamRevision) {
            $finalExamSummary = [
                'status' => 'available',
                'title' => $finalExam->publishedFinalExamRevision->title,
                'revision_id' => $finalExam->published_final_exam_revision_id,
                'attempts_remaining' => null,
                'reasons' => [],
            ];
        } elseif ($studentProfile instanceof StudentProfile) {
            $finalExamState = $this->progression->courseFinalExamState($course, $studentProfile, $finalExam);
            $finalExamSummary = [
                'status' => $finalExamState['status'],
                'reason_code' => $finalExamState['reason_code'] ?? null,
                'title' => $finalExam?->publishedFinalExamRevision?->title ?? $finalExam?->title ?? 'Final Exam',
                'revision_id' => $finalExam?->published_final_exam_revision_id,
                'attempts_remaining' => $finalExamState['attempts_remaining'],
                'reasons' => $finalExamState['reasons'],
            ];
        }

        $continueTarget = $studentProfile instanceof StudentProfile
            ? $this->continueTarget($modules, $progressByLesson, $stepStates, $assessmentsByModule, $this->progression->isSequential($course), $finalExamSummary)
            : null;

        return new LearningOverviewResource([
            'course' => $course,
            'modules' => $modules,
            'progress_by_lesson' => $progressByLesson,
            'progression_mode' => $course->progression_mode ?? 'free',
            'step_states_by_lesson' => $stepStates,
            'assessments_by_module' => $assessmentsByModule,
            'final_exam' => $finalExamSummary,
            'access_mode' => $isAdminPreview ? 'admin_preview' : ($isTeacher ? 'teacher' : 'student'),
            'progress_available' => ! $isAdminPreview && ! $isTeacher && $studentProfile instanceof StudentProfile,
            'continue_target' => $continueTarget,
            'progress_summary' => [
                'total_lessons' => $totalLessons,
                'completed_lessons' => $completedLessons,
                'in_progress_lessons' => $inProgressLessons,
                'not_started_lessons' => max(
                    0,
                    $totalLessons - $completedLessons - $inProgressLessons
                ),
                'completion_percentage' => $completionPercentage,
            ],
        ]);
    }

    /**
     * @param  EloquentCollection<int, CourseModule>  $modules
     * @param  Collection<int, LessonProgress>  $progressByLesson
     * @param  array<int, array{status: string}>  $stepStates
     * @param  array<int, array{status: string}>  $assessmentsByModule
     * @param  array{status: string, reason_code?: ?string, reasons?: list<string>}|null  $finalExamSummary
     * @return array{type: 'lesson', lesson_id: int}|array{type: 'assessment', module_id: int}|array{type: 'final_exam'}|array{type: 'final_exam_locked', reasons: list<string>}|array{type: 'completed'}|null
     */
    private function continueTarget(EloquentCollection $modules, Collection $progressByLesson, array $stepStates, array $assessmentsByModule, bool $isSequential, ?array $finalExamSummary = null): ?array
    {
        if (! $isSequential) {
            $recentUnfinished = $modules->flatMap(fn (CourseModule $module) => $module->lessons)
                ->filter(fn ($lesson): bool => ($stepStates[$lesson->id]['status'] ?? $progressByLesson->get($lesson->id)?->status ?? 'not_started') !== 'completed'
                    && $progressByLesson->get($lesson->id)?->last_accessed_at !== null)
                ->sortByDesc(fn ($lesson) => $progressByLesson->get($lesson->id)->last_accessed_at)
                ->first();
            if ($recentUnfinished) {
                return ['type' => 'lesson', 'lesson_id' => $recentUnfinished->id];
            }
        }

        foreach ($modules as $module) {
            $allLessonsComplete = true;
            foreach ($module->lessons as $lesson) {
                $status = $stepStates[$lesson->id]['status'] ?? $progressByLesson->get($lesson->id)?->status ?? 'not_started';
                if ($status !== 'completed') {
                    $allLessonsComplete = false;
                    if ($status !== 'locked') {
                        return ['type' => 'lesson', 'lesson_id' => $lesson->id];
                    }
                }
            }

            $assessment = $assessmentsByModule[$module->id] ?? null;
            if ($allLessonsComplete && is_array($assessment) && in_array($assessment['status'], ['available', 'in_progress'], true)) {
                return ['type' => 'assessment', 'module_id' => $module->id];
            }
        }

        $hasIncompleteLesson = $modules->contains(fn ($module) => $module->lessons->contains(function ($lesson) use ($stepStates, $progressByLesson): bool {
            $status = $stepStates[$lesson->id]['status'] ?? $progressByLesson->get($lesson->id)?->status ?? 'not_started';

            return $status !== 'completed';
        }));
        $hasUnpassedAssessment = collect($assessmentsByModule)->contains(fn (array $assessment): bool => $assessment['status'] !== 'passed');

        if ($hasIncompleteLesson || $hasUnpassedAssessment) {
            return null;
        }

        if ($finalExamSummary !== null) {
            if (in_array($finalExamSummary['status'], ['available', 'in_progress'], true)) {
                return ['type' => 'final_exam'];
            }
            if ($finalExamSummary['status'] === 'passed') {
                return ['type' => 'completed'];
            }
            if ($finalExamSummary['status'] === 'locked') {
                return ['type' => 'final_exam_locked', 'reasons' => $finalExamSummary['reasons'] ?? []];
            }
            if ($finalExamSummary['status'] === 'unavailable' && ($finalExamSummary['reason_code'] ?? null) === 'not_configured') {
                return ['type' => 'completed'];
            }

            return null;
        }

        return ['type' => 'completed'];
    }

    private function currentCenter(Request $request): Center
    {
        $center = $request->attributes->get('current_center');

        abort_unless(
            $center instanceof Center,
            404,
            'Center not found.'
        );

        return $center;
    }

    private function resolveCourse(
        Center $center,
        mixed $courseParam
    ): Course {
        $courseParam = (string) $courseParam;

        $query = Course::query()
            ->where('center_id', $center->id);

        if (ctype_digit($courseParam)) {
            $query->whereKey((int) $courseParam);
        } else {
            $query->where('slug', $courseParam);
        }

        return $query->firstOrFail();
    }

    private function resolveStudentProfile(
        Request $request,
        Center $center
    ): StudentProfile {
        $profile = $this->learningAccess->findActiveStudentProfile(
            $request->user(),
            $center
        );

        abort_unless(
            $profile instanceof StudentProfile,
            403,
            'Active student profile required.'
        );

        return $profile;
    }
}
