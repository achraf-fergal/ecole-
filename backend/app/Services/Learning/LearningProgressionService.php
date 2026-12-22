<?php

namespace App\Services\Learning;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseFinalExamRevision;
use App\Models\CourseModule;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Lesson;
use App\Models\LessonAsset;
use App\Models\LessonBlock;
use App\Models\LessonProgress;
use App\Models\LessonRevision;
use App\Models\LessonRevisionStep;
use App\Models\LessonStepProgress;
use App\Models\ModuleAssessment;
use App\Models\ModuleAssessmentAttempt;
use App\Models\StudentProfile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class LearningProgressionService
{
    public function isSequential(Course $course): bool
    {
        return $course->progression_mode === Course::PROGRESSION_SEQUENTIAL;
    }

    /** Return authoritative required-content completion details for course-level eligibility. */
    public function courseCompletionRequirements(Course $course, StudentProfile $student): array
    {
        $modules = $this->publishedModules($course);
        $reasons = [];
        if ($modules->isEmpty()) {
            $reasons[] = 'No published course modules are available.';
        }

        foreach ($modules as $module) {
            if ($module->lessons->isEmpty()) {
                $reasons[] = "Published module {$module->title} has no valid published lessons; an administrator must add and publish at least one lesson with learning steps.";
            }

            foreach ($module->lessons as $lesson) {
                if (! $this->lessonCompleted($lesson, $student)) {
                    if ($this->stepsForLesson($lesson)->isEmpty()) {
                        $reasons[] = "Required lesson {$lesson->title} has no published learning steps; an administrator must republish or repair it.";
                    } elseif ($this->hasLegacyCompletedProgress($lesson, $student)) {
                        $reasons[] = "Lesson {$lesson->title} was updated after your previous completion; complete the required learning steps.";
                    } else {
                        $reasons[] = "Complete the required learning steps in {$lesson->title}.";
                    }
                }
            }

            $assessment = ModuleAssessment::query()
                ->where('center_id', $module->center_id)
                ->where('course_id', $module->course_id)
                ->where('course_module_id', $module->id)
                ->where('status', 'published')
                ->first();
            if ($assessment?->published_revision_id && ! ModuleAssessmentAttempt::query()
                ->where('center_id', $module->center_id)
                ->where('student_profile_id', $student->id)
                ->where('module_assessment_id', $assessment->id)
                ->where('module_assessment_revision_id', $assessment->published_revision_id)
                ->where('status', 'graded')
                ->where('passed', true)
                ->exists()) {
                $reasons[] = "Pass the final assessment for {$module->title}.";
            }
        }

        return ['eligible' => $reasons === [], 'reasons' => array_values(array_unique($reasons))];
    }

    /**
     * Authoritative course completion and certificate eligibility status,
     * incorporating the course-level final exam policy (none, optional, required).
     *
     * @return array{
     *   eligible: bool,
     *   reasons: array<int, string>,
     *   curriculum_eligible: bool,
     *   final_exam_policy: string,
     *   final_exam_required: bool,
     *   final_exam_passed: bool|null
     * }
     */
    public function courseCompletionStatus(Course $course, StudentProfile $student): array
    {
        $curriculum = $this->courseCompletionRequirements($course, $student);
        $reasons = $curriculum['reasons'];
        $policy = in_array($course->final_exam_policy, Course::FINAL_EXAM_POLICIES, true)
            ? $course->final_exam_policy
            : Course::FINAL_EXAM_NONE;

        $finalExamPassed = null;
        if ($policy !== Course::FINAL_EXAM_NONE) {
            $exam = Exercise::query()
                ->where('center_id', $course->center_id)
                ->where('course_final_exam_course_id', $course->id)
                ->where('assessment_type', Exercise::TYPE_COURSE_FINAL)
                ->with('publishedFinalExamRevision')
                ->first();

            $revision = $exam?->publishedFinalExamRevision;
            $examAvailable = $exam instanceof Exercise
                && $exam->enabled
                && $exam->isPublished()
                && $revision !== null
                && $revision->status === CourseFinalExamRevision::STATUS_PUBLISHED;

            if ($revision !== null) {
                $finalExamPassed = ExerciseAttempt::query()
                    ->where('center_id', $course->center_id)
                    ->where('exercise_id', $exam->id)
                    ->where('student_profile_id', $student->id)
                    ->where('course_final_exam_revision_id', $revision->id)
                    ->where('status', ExerciseAttempt::STATUS_GRADED)
                    ->where('passed', true)
                    ->whereColumn('percentage', '>=', 'passing_score_snapshot')
                    ->exists();
            } else {
                $finalExamPassed = false;
            }

            if ($policy === Course::FINAL_EXAM_REQUIRED) {
                if (! $examAvailable) {
                    $reasons[] = 'The required course final exam is not available yet.';
                } elseif (! $finalExamPassed) {
                    $reasons[] = 'Complete and pass the required course final exam.';
                }
            }
        }

        return [
            'eligible' => $reasons === [],
            'reasons' => array_values(array_unique($reasons)),
            'curriculum_eligible' => $curriculum['eligible'],
            'final_exam_policy' => $policy,
            'final_exam_required' => $policy === Course::FINAL_EXAM_REQUIRED,
            'final_exam_passed' => $finalExamPassed,
        ];
    }

    public function courseFinalExamState(Course $course, StudentProfile $student, ?Exercise $exam): array
    {
        if (! $exam) {
            return ['status' => 'unavailable', 'reason_code' => 'not_configured', 'eligible' => false,
                'reasons' => ['No final exam is configured for this course.'], 'attempts_remaining' => null,
                'active_attempt' => null, 'latest_attempt' => null, 'certificate' => null];
        }
        $active = ExerciseAttempt::query()->where('center_id', $course->center_id)
            ->where('exercise_id', $exam->id)->where('student_profile_id', $student->id)
            ->where('status', ExerciseAttempt::STATUS_IN_PROGRESS)->orderByDesc('attempt_number')->first();
        $attempts = ExerciseAttempt::query()->where('center_id', $course->center_id)
            ->where('exercise_id', $exam->id)->where('student_profile_id', $student->id)
            ->whereIn('status', [ExerciseAttempt::STATUS_SUBMITTED, ExerciseAttempt::STATUS_GRADED]);
        $latest = (clone $attempts)->with('answers')->orderByDesc('attempt_number')->first();
        $revision = $exam->publishedFinalExamRevision;
        $revisionAttempts = (clone $attempts)->where('course_final_exam_revision_id', $revision?->id);
        $revisionAttemptCount = (clone $revisionAttempts)->count();
        $attemptLimit = $revisionAttemptCount > 0
            ? (clone $revisionAttempts)->orderBy('attempt_number')->value('max_attempts_snapshot')
            : $revision?->max_attempts;
        $remaining = $attemptLimit === null ? null : max(0, (int) $attemptLimit - $revisionAttemptCount);
        $passed = $revision !== null && (clone $revisionAttempts)->where('status', ExerciseAttempt::STATUS_GRADED)->where('passed', true)->exists();
        $certificate = Certificate::query()->where('center_id', $course->center_id)
            ->where('course_id', $course->id)->where('student_profile_id', $student->id)->orderByDesc('issued_at')->first();
        if ((! $exam->enabled || ! $exam->isPublished() || ! $revision) && ! $active) {
            $reasonCode = ! $exam->isPublished() || ! $revision ? 'unpublished' : 'disabled';
            $unavailableReason = $reasonCode === 'unpublished'
                ? 'The course final exam is not published yet.'
                : 'The course final exam is currently disabled by an administrator.';

            return ['status' => $passed ? 'passed' : 'unavailable', 'reason_code' => $passed ? null : $reasonCode,
                'eligible' => false, 'reasons' => $passed ? [] : [$unavailableReason],
                'attempts_remaining' => $remaining, 'active_attempt' => null, 'latest_attempt' => $latest,
                'certificate' => $certificate];
        }

        $requirements = $this->courseCompletionRequirements($course, $student);
        $status = $active
            ? 'in_progress'
            : ($passed
                ? 'passed'
                : (! $revision
                    ? 'unavailable'
                    : (! $requirements['eligible']
                        ? 'locked'
                        : ($remaining === 0 ? 'attempts_exhausted' : 'available'))));
        $reasons = $status === 'attempts_exhausted'
            ? ['No final exam attempts remain.']
            : ($status === 'locked' ? $requirements['reasons'] : []);

        return [
            'status' => $status,
            'reason_code' => $status === 'unavailable' ? 'unpublished' : null,
            'eligible' => $requirements['eligible'],
            'reasons' => $reasons,
            'attempts_remaining' => $remaining,
            'active_attempt' => $active,
            'latest_attempt' => $latest,
            'certificate' => $certificate,
        ];
    }

    public function assertLessonUnlocked(Course $course, Lesson $lesson, StudentProfile $student): void
    {
        if (! $this->isSequential($course)) {
            return;
        }

        $modules = $this->publishedModules($course);
        $moduleIndex = $modules->search(fn (CourseModule $item): bool => (int) $item->id === (int) $lesson->course_module_id);
        abort_if($moduleIndex === false, 404, 'Published lesson not found.');
        foreach ($modules->take($moduleIndex) as $priorModule) {
            abort_unless($this->moduleCompleted($priorModule, $student), 409, 'This lesson is locked until earlier modules and assessments are complete.');
        }
        $module = $modules->get($moduleIndex);
        $index = $module->lessons->search(fn (Lesson $item): bool => (int) $item->id === (int) $lesson->id);
        abort_if($index === false, 404, 'Published lesson not found.');
        foreach ($module->lessons->take($index) as $priorLesson) {
            abort_unless($this->lessonCompleted($priorLesson, $student), 409, 'This lesson is locked until earlier course content is complete.');
        }
    }

    public function assertModuleAssessmentUnlocked(Course $course, CourseModule $module, StudentProfile $student): void
    {
        if (! $this->isSequential($course)) {
            return;
        }
        $modules = $this->publishedModules($course);
        $moduleIndex = $modules->search(fn (CourseModule $item): bool => (int) $item->id === (int) $module->id);
        abort_if($moduleIndex === false, 404, 'Published module not found.');
        foreach ($modules->take($moduleIndex) as $priorModule) {
            abort_unless($this->moduleCompleted($priorModule, $student), 409, 'This assessment is locked until earlier modules are complete.');
        }
        abort_unless($this->moduleLessonsCompleted($modules->get($moduleIndex), $student), 409, 'Complete all module lessons before taking its final assessment.');
    }

    public function moduleAssessmentState(Course $course, CourseModule $module, StudentProfile $student): ?array
    {
        $assessment = ModuleAssessment::query()->where('center_id', $module->center_id)->where('course_id', $module->course_id)
            ->where('course_module_id', $module->id)->where('status', 'published')->with('publishedRevision')->first();
        if (! $assessment?->publishedRevision) {
            return null;
        }
        $revision = $assessment->publishedRevision;
        $passed = ModuleAssessmentAttempt::query()->where('center_id', $module->center_id)->where('student_profile_id', $student->id)
            ->where('module_assessment_id', $assessment->id)->where('module_assessment_revision_id', $revision->id)
            ->where('status', 'graded')->where('passed', true)->exists();
        $active = ModuleAssessmentAttempt::query()->where('center_id', $module->center_id)->where('student_profile_id', $student->id)
            ->where('module_assessment_id', $assessment->id)->where('module_assessment_revision_id', $revision->id)
            ->where('status', 'in_progress')->exists();
        $unlocked = true;
        if ($this->isSequential($course)) {
            $modules = $this->publishedModules($course);
            $index = $modules->search(fn (CourseModule $item): bool => (int) $item->id === (int) $module->id);
            $unlocked = $index !== false && $this->moduleLessonsCompleted($modules->get($index), $student);
            if ($unlocked) {
                foreach ($modules->take($index) as $prior) {
                    if (! $this->moduleCompleted($prior, $student)) {
                        $unlocked = false;
                        break;
                    }
                }
            }
        }
        $attemptsRemaining = $revision->max_attempts === null ? null : max(0, (int) $revision->max_attempts - ModuleAssessmentAttempt::query()
            ->where('center_id', $module->center_id)->where('student_profile_id', $student->id)->where('module_assessment_revision_id', $revision->id)->where('status', 'graded')->count());

        return [
            'status' => ! $unlocked ? 'locked' : ($passed ? 'passed' : ($active ? 'in_progress' : ($attemptsRemaining === 0 ? 'failed' : 'available'))),
            'title' => $revision->title,
            'revision_id' => $revision->id,
            'attempts_remaining' => $attemptsRemaining,
        ];
    }

    public function assertBlockUnlocked(Course $course, Lesson $lesson, LessonBlock $block, StudentProfile $student): LessonRevisionStep
    {
        $this->assertLessonUnlocked($course, $lesson, $student);
        $step = LessonRevisionStep::query()
            ->where('center_id', $lesson->center_id)
            ->where('lesson_id', $lesson->id)
            ->where('lesson_revision_id', $lesson->published_revision_id)
            ->where('lesson_block_id', $block->id)
            ->firstOrFail();

        $this->assertStepUnlocked($course, $lesson, $step, $student);

        return $step;
    }

    public function assertStepUnlocked(Course $course, Lesson $lesson, LessonRevisionStep $step, StudentProfile $student): void
    {
        $this->assertLessonUnlocked($course, $lesson, $student);
        if (! $this->isSequential($course)) {
            return;
        }
        $steps = $this->stepsForLesson($lesson);
        $stepIndex = $steps->search(fn (LessonRevisionStep $item): bool => (int) $item->id === (int) $step->id);
        abort_if($stepIndex === false, 404, 'Published learning step not found.');
        if ($this->stepCompleted($step, $student)) {
            return;
        }

        $firstIncompleteRequiredIndex = $steps->search(
            fn (LessonRevisionStep $item): bool => $item->is_required
                && ! $this->stepCompleted($item, $student)
        );
        abort_unless(
            $firstIncompleteRequiredIndex === false || $stepIndex <= $firstIncompleteRequiredIndex,
            409,
            'This learning step is locked.'
        );
    }

    public function visibleSteps(Course $course, Lesson $lesson, StudentProfile $student): Collection
    {
        $steps = $this->stepsForLesson($lesson);
        if (! $this->isSequential($course)) {
            return $steps;
        }

        $firstIncompleteRequiredIndex = $steps->search(
            fn (LessonRevisionStep $step): bool => $step->is_required
                && ! $this->stepCompleted($step, $student)
        );

        return $steps->filter(
            fn (LessonRevisionStep $step, int $index): bool => $this->stepCompleted($step, $student)
                || $firstIncompleteRequiredIndex === false
                || $index <= $firstIncompleteRequiredIndex
        )->values();
    }

    public function stepStates(Course $course, Lesson $lesson, StudentProfile $student): Collection
    {
        $this->reconcileLegacyLessonProgress($lesson, $student);
        $visible = $this->visibleSteps($course, $lesson, $student)->keyBy('id');

        return $this->stepsForLesson($lesson)->map(function (LessonRevisionStep $step) use ($visible, $student): array {
            $progress = $this->progressFor($step, $student);
            $completed = $progress?->status === LessonStepProgress::STATUS_COMPLETED;
            $isVisible = $visible->has($step->id);

            return [
                'id' => $step->id,
                'lesson_block_id' => $step->lesson_block_id,
                'step_type' => $step->step_type,
                'node_index' => $step->node_index,
                'sort_order' => $step->sort_order,
                'status' => $completed ? 'completed' : ($isVisible ? ($progress ? 'in_progress' : 'not_started') : 'locked'),
                'completed_at' => $progress?->completed_at?->toIso8601String(),
            ];
        });
    }

    public function touchAvailableSteps(Course $course, Lesson $lesson, StudentProfile $student): void
    {
        $step = $this->visibleSteps($course, $lesson, $student)
            ->first(fn (LessonRevisionStep $item): bool => ! $this->stepCompleted($item, $student));
        if (! $step) {
            return;
        }
        $now = now();
        LessonStepProgress::query()->upsert([[
            'center_id' => $lesson->center_id,
            'student_profile_id' => $student->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $step->lesson_revision_id,
            'lesson_revision_step_id' => $step->id,
            'status' => LessonStepProgress::STATUS_IN_PROGRESS,
            'started_at' => $now,
            'last_accessed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['center_id', 'student_profile_id', 'lesson_revision_step_id'], ['last_accessed_at', 'updated_at']);
        LessonProgress::query()->upsert([[
            'center_id' => $lesson->center_id,
            'student_profile_id' => $student->id,
            'lesson_id' => $lesson->id,
            'status' => LessonProgress::STATUS_IN_PROGRESS,
            'last_position_seconds' => 0,
            'started_at' => $now,
            'last_accessed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['center_id', 'student_profile_id', 'lesson_id'], ['last_accessed_at', 'updated_at']);
    }

    public function completeViewedStep(Course $course, Lesson $lesson, LessonRevisionStep $step, StudentProfile $student, string $event, ?string $trackingToken = null): void
    {
        $this->assertStepUnlocked($course, $lesson, $step, $student);
        $block = $step->block()->with('asset')->firstOrFail();
        $asset = $block->asset;
        $completionSource = match ($event) {
            'text_viewed' => $step->step_type === 'text' ? 'text_viewed' : null,
            'image_viewed' => $step->step_type === 'media' && $asset?->asset_type === LessonAsset::TYPE_IMAGE ? 'image_viewed' : null,
            'pdf_opened' => $step->step_type === 'media' && $asset?->asset_type === LessonAsset::TYPE_FILE && $asset?->mime_type === 'application/pdf' ? 'pdf_opened' : null,
            'resource_opened' => $step->step_type === 'media' && $asset?->asset_type === LessonAsset::TYPE_EXTERNAL_LINK ? 'resource_opened' : null,
            'video_watched' => $step->step_type === 'media'
                && $asset?->asset_type === LessonAsset::TYPE_VIDEO
                && in_array($asset?->video_provider, [LessonAsset::VIDEO_PROVIDER_CLOUDFLARE_STREAM, LessonAsset::VIDEO_PROVIDER_YOUTUBE], true)
                ? 'video_watched'
                : null,
            'video_self_attested' => $step->step_type === 'media'
                && $asset?->asset_type === LessonAsset::TYPE_VIDEO
                && $asset?->video_provider === LessonAsset::VIDEO_PROVIDER_GOOGLE_DRIVE
                ? 'video_self_attested'
                : null,
            default => null,
        };
        abort_unless($completionSource !== null, 422, 'This view event is not valid for the learning step.');

        if ($event === 'video_watched') {
            $this->assertValidVideoTrackingSession($trackingToken, $asset, $lesson, $student);
        }

        $this->recordCompletion($step, $student, $completionSource);
        $this->syncLessonCompletion($lesson, $student);
    }

    public function issueVideoTrackingSession(LessonAsset $asset, StudentProfile $student): string
    {
        return Crypt::encryptString(json_encode([
            'center_id' => (int) $asset->center_id,
            'lesson_id' => (int) $asset->lesson_id,
            'asset_id' => (int) $asset->id,
            'student_profile_id' => (int) $student->id,
            'issued_at' => now()->timestamp,
            'expires_at' => now()->addHours(2)->timestamp,
        ], JSON_THROW_ON_ERROR));
    }

    private function assertValidVideoTrackingSession(?string $trackingToken, LessonAsset $asset, Lesson $lesson, StudentProfile $student): void
    {
        abort_unless(filled($trackingToken), 422, 'A valid video tracking session is required to complete this step.');

        try {
            $session = json_decode(Crypt::decryptString((string) $trackingToken), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(422, 'A valid video tracking session is required to complete this step.');
        }

        $issuedAt = is_array($session) ? ($session['issued_at'] ?? null) : null;
        $expiresAt = is_array($session) ? ($session['expires_at'] ?? null) : null;
        $requiredSeconds = $asset->duration_seconds !== null
            ? max(1, (int) ceil((int) $asset->duration_seconds * 0.5))
            : 10;

        abort_unless(
            is_int($issuedAt)
                && is_int($expiresAt)
                && ($session['center_id'] ?? null) === (int) $asset->center_id
                && ($session['lesson_id'] ?? null) === (int) $lesson->id
                && ($session['asset_id'] ?? null) === (int) $asset->id
                && ($session['student_profile_id'] ?? null) === (int) $student->id
                && $issuedAt <= now()->timestamp
                && $expiresAt >= now()->timestamp
                && now()->timestamp - $issuedAt >= $requiredSeconds,
            422,
            'Video playback has not met the minimum tracked duration.'
        );
    }

    public function completeExerciseStep(Course $course, Lesson $lesson, int $exerciseId, StudentProfile $student, ExerciseAttempt $attempt): void
    {
        if ($attempt->status !== 'graded' || ($this->isSequential($course) && ! $attempt->passed)) {
            return;
        }
        $block = LessonBlock::query()
            ->where('center_id', $lesson->center_id)
            ->where('lesson_id', $lesson->id)
            ->where('lesson_revision_id', $lesson->published_revision_id)
            ->where('block_type', LessonBlock::TYPE_EXERCISE)
            ->where('exercise_id', $exerciseId)
            ->firstOrFail();
        $step = $this->assertBlockUnlocked($course, $lesson, $block, $student);
        $this->recordCompletion($step, $student, $this->isSequential($course) ? 'exercise_pass' : 'exercise_submitted', $attempt->id);
        $this->syncLessonCompletion($lesson, $student);
    }

    public function assertExerciseUnlocked(Course $course, Lesson $lesson, int $exerciseId, StudentProfile $student): void
    {
        if (! $this->isSequential($course)) {
            return;
        }
        $block = LessonBlock::query()
            ->where('center_id', $lesson->center_id)
            ->where('lesson_id', $lesson->id)
            ->where('lesson_revision_id', $lesson->published_revision_id)
            ->where('block_type', LessonBlock::TYPE_EXERCISE)
            ->where('exercise_id', $exerciseId)
            ->firstOrFail();
        $this->assertBlockUnlocked($course, $lesson, $block, $student);
    }

    public function lessonCompleted(Lesson $lesson, StudentProfile $student): bool
    {
        $this->reconcileLegacyLessonProgress($lesson, $student);
        $steps = $this->stepsForLesson($lesson);

        return $steps->isNotEmpty() && $steps->every(fn (LessonRevisionStep $step): bool => ! $step->is_required || $this->stepCompleted($step, $student));
    }

    public function lessonStates(Course $course, StudentProfile $student): array
    {
        $states = [];
        $isSequential = $this->isSequential($course);
        $modules = $this->publishedModules($course);
        $lessonIds = $modules->flatMap(fn (CourseModule $module) => $module->lessons->pluck('id'))->values();
        $lessonProgressById = $lessonIds->isEmpty()
            ? collect()
            : LessonProgress::query()
                ->where('center_id', $course->center_id)
                ->where('student_profile_id', $student->id)
                ->whereIn('lesson_id', $lessonIds)
                ->get()
                ->keyBy('lesson_id');

        $previousModulesComplete = true;
        foreach ($modules as $module) {
            $previousLessonsComplete = $previousModulesComplete;
            foreach ($module->lessons as $lesson) {
                $completed = $this->lessonCompleted($lesson, $student);
                $steps = $this->stepsForLesson($lesson);
                $doneCount = $steps->filter(fn (LessonRevisionStep $step): bool => $this->stepCompleted($step, $student))->count();
                if ($isSequential) {
                    $status = $completed ? 'completed' : ($previousLessonsComplete && $steps->isNotEmpty() ? 'in_progress' : 'locked');
                } else {
                    $hasStarted = $doneCount > 0 || $lessonProgressById->has($lesson->id);
                    $status = $completed ? 'completed' : ($hasStarted ? 'in_progress' : 'not_started');
                }
                $states[$lesson->id] = [
                    'status' => $status,
                    'completed_steps' => $doneCount,
                    'total_steps' => $steps->count(),
                ];
                $previousLessonsComplete = $previousLessonsComplete && $completed;
            }
            $previousModulesComplete = $previousModulesComplete && $this->moduleCompleted($module, $student);
        }

        return $states;
    }

    public function stepsForLesson(Lesson $lesson): Collection
    {
        return LessonRevisionStep::query()
            ->where('center_id', $lesson->center_id)
            ->where('lesson_id', $lesson->id)
            ->where('lesson_revision_id', $lesson->published_revision_id)
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    private function publishedLessons(Course $course): Collection
    {
        return CourseModule::query()
            ->forCenter((int) $course->center_id)
            ->where('course_id', $course->id)
            ->published()
            ->with(['lessons' => fn ($query) => $query->forCenter((int) $course->center_id)->published()->whereHas('publishedRevision', fn ($revision) => $revision->published())])
            ->orderBy('sort_order')->orderBy('id')->get()
            ->flatMap(fn (CourseModule $module) => $module->lessons->sortBy([['sort_order', 'asc'], ['id', 'asc']]))
            ->values();
    }

    private function publishedModules(Course $course): Collection
    {
        return CourseModule::query()->forCenter((int) $course->center_id)->where('course_id', $course->id)->published()
            ->with(['lessons' => fn ($query) => $query->forCenter((int) $course->center_id)->published()->whereHas('publishedRevision', fn ($revision) => $revision->published())])
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    private function moduleLessonsCompleted(CourseModule $module, StudentProfile $student): bool
    {
        return $module->lessons->isNotEmpty() && $module->lessons->every(fn (Lesson $lesson): bool => $this->lessonCompleted($lesson, $student));
    }

    private function moduleCompleted(CourseModule $module, StudentProfile $student): bool
    {
        if (! $this->moduleLessonsCompleted($module, $student)) {
            return false;
        }
        $assessment = ModuleAssessment::query()->where('center_id', $module->center_id)->where('course_id', $module->course_id)
            ->where('course_module_id', $module->id)->where('status', 'published')->first();
        if (! $assessment || ! $assessment->published_revision_id) {
            return true;
        }

        return ModuleAssessmentAttempt::query()->where('center_id', $module->center_id)->where('student_profile_id', $student->id)
            ->where('module_assessment_id', $assessment->id)->where('module_assessment_revision_id', $assessment->published_revision_id)
            ->where('status', 'graded')->where('passed', true)->exists();
    }

    private function progressFor(LessonRevisionStep $step, StudentProfile $student): ?LessonStepProgress
    {
        return LessonStepProgress::query()
            ->where('center_id', $step->center_id)
            ->where('student_profile_id', $student->id)
            ->where('lesson_revision_step_id', $step->id)
            ->first();
    }

    private function stepCompleted(LessonRevisionStep $step, StudentProfile $student): bool
    {
        return LessonStepProgress::query()
            ->where('center_id', $step->center_id)
            ->where('student_profile_id', $student->id)
            ->where('lesson_revision_step_id', $step->id)
            ->where('status', LessonStepProgress::STATUS_COMPLETED)
            ->exists();
    }

    private function hasLegacyCompletedProgress(Lesson $lesson, StudentProfile $student): bool
    {
        return LessonProgress::query()
            ->where('center_id', $lesson->center_id)
            ->where('student_profile_id', $student->id)
            ->where('lesson_id', $lesson->id)
            ->where('status', LessonProgress::STATUS_COMPLETED)
            ->exists();
    }

    /**
     * Reconcile legacy completed LessonProgress only when evidence proves it completed the current published revision.
     */
    private function reconcileLegacyLessonProgress(Lesson $lesson, StudentProfile $student): void
    {
        if (! $lesson->published_revision_id) {
            return;
        }
        $hasCurrentRevisionSteps = LessonStepProgress::query()
            ->where('center_id', $lesson->center_id)
            ->where('student_profile_id', $student->id)
            ->where('lesson_id', $lesson->id)
            ->where('lesson_revision_id', $lesson->published_revision_id)
            ->exists();
        if ($hasCurrentRevisionSteps) {
            return;
        }
        $progress = LessonProgress::query()
            ->where('center_id', $lesson->center_id)
            ->where('student_profile_id', $student->id)
            ->where('lesson_id', $lesson->id)
            ->first();
        if (! $progress || $progress->status !== LessonProgress::STATUS_COMPLETED || $progress->completed_at === null) {
            return;
        }
        $revision = LessonRevision::query()
            ->where('center_id', $lesson->center_id)
            ->where('lesson_id', $lesson->id)
            ->whereKey($lesson->published_revision_id)
            ->first();
        if (! $revision || ! $revision->isPublished() || $revision->published_at === null || $progress->completed_at->lt($revision->published_at)) {
            return;
        }
        $steps = $this->stepsForLesson($lesson);
        if ($steps->isEmpty() || $steps->contains(fn (LessonRevisionStep $step): bool => $step->created_at !== null && $step->created_at->gt($progress->completed_at))) {
            return;
        }

        $completedAt = $progress->completed_at;
        $startedAt = $progress->started_at ?? $completedAt;
        $accessedAt = $progress->last_accessed_at ?? $completedAt;
        $rows = $steps->map(fn (LessonRevisionStep $step): array => [
            'center_id' => $step->center_id,
            'student_profile_id' => $student->id,
            'lesson_id' => $step->lesson_id,
            'lesson_revision_id' => $step->lesson_revision_id,
            'lesson_revision_step_id' => $step->id,
            'status' => LessonStepProgress::STATUS_COMPLETED,
            'completion_source' => 'legacy_lesson_progress',
            'exercise_attempt_id' => null,
            'started_at' => $startedAt,
            'last_accessed_at' => $accessedAt,
            'completed_at' => $completedAt,
            'created_at' => $completedAt,
            'updated_at' => $completedAt,
        ])->all();
        LessonStepProgress::query()->upsert($rows, ['center_id', 'student_profile_id', 'lesson_revision_step_id'], ['status', 'completion_source', 'completed_at', 'last_accessed_at', 'updated_at']);
    }

    private function recordCompletion(LessonRevisionStep $step, StudentProfile $student, string $source, ?int $attemptId = null): void
    {
        DB::transaction(function () use ($step, $student, $source, $attemptId): void {
            DB::table('courses')->where('id', $step->course_id)->lockForUpdate()->first();
            $existing = LessonStepProgress::query()
                ->where('center_id', $step->center_id)
                ->where('student_profile_id', $student->id)
                ->where('lesson_revision_step_id', $step->id)
                ->lockForUpdate()
                ->first();
            if ($existing?->status === LessonStepProgress::STATUS_COMPLETED) {
                return;
            }
            $now = now();
            LessonStepProgress::query()->upsert([[
                'center_id' => $step->center_id,
                'student_profile_id' => $student->id,
                'lesson_id' => $step->lesson_id,
                'lesson_revision_id' => $step->lesson_revision_id,
                'lesson_revision_step_id' => $step->id,
                'status' => LessonStepProgress::STATUS_COMPLETED,
                'completion_source' => $source,
                'exercise_attempt_id' => $attemptId,
                'started_at' => $now,
                'last_accessed_at' => $now,
                'completed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['center_id', 'student_profile_id', 'lesson_revision_step_id'], ['status', 'completion_source', 'exercise_attempt_id', 'completed_at', 'last_accessed_at', 'updated_at']);
        }, 3);
    }

    private function syncLessonCompletion(Lesson $lesson, StudentProfile $student): void
    {
        if (! $this->lessonCompleted($lesson, $student)) {
            return;
        }
        $now = now();
        DB::transaction(function () use ($lesson, $student, $now): void {
            $courseId = $lesson->courseModule()->value('course_id');
            DB::table('courses')->where('id', $courseId)->lockForUpdate()->first();
            $progress = LessonProgress::query()
                ->where('center_id', $lesson->center_id)
                ->where('student_profile_id', $student->id)
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->first();
            if ($progress?->status === LessonProgress::STATUS_COMPLETED) {
                return;
            }
            if ($progress) {
                $progress->forceFill([
                    'status' => LessonProgress::STATUS_COMPLETED,
                    'completed_at' => $now,
                    'last_accessed_at' => $now,
                ])->save();

                return;
            }
            LessonProgress::query()->create([
                'center_id' => $lesson->center_id,
                'student_profile_id' => $student->id,
                'lesson_id' => $lesson->id,
                'status' => LessonProgress::STATUS_COMPLETED,
                'last_position_seconds' => 0,
                'started_at' => $now,
                'last_accessed_at' => $now,
                'completed_at' => $now,
            ]);
        });
    }
}
