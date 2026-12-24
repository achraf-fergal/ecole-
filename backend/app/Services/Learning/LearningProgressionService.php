<?php

namespace App\Services\Learning;

use App\Models\Certificate;
use App\Models\Center;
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
use App\Models\VideoPlaybackSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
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
            abort_unless($asset instanceof LessonAsset && $asset->status === LessonAsset::STATUS_ACTIVE, 409, 'This video is no longer available.');
            DB::transaction(function () use ($trackingToken, $asset, $lesson, $step, $student): void {
                $newlyConsumed = $this->consumeVideoTrackingSession($trackingToken, $asset, $lesson, $step, $student);
                if ($newlyConsumed) {
                    $this->recordCompletion($step, $student, 'video_watched');
                }
                $this->syncLessonCompletion($lesson, $student);
            }, 3);

            return;
        }

        $this->recordCompletion($step, $student, $completionSource);
        $this->syncLessonCompletion($lesson, $student);
    }

    /**
     * Create a playback session for one exact published lesson step and asset.
     *
     * The returned UUID is an opaque session handle, not proof of human attention.
     */
    public function issueVideoTrackingSession(
        LessonAsset $asset,
        StudentProfile $student,
        Lesson $lesson,
        LessonRevisionStep $step
    ): string {
        $block = $step->block()->with('asset')->firstOrFail();
        abort_unless(
            $asset->asset_type === LessonAsset::TYPE_VIDEO
                && in_array($asset->video_provider, [LessonAsset::VIDEO_PROVIDER_CLOUDFLARE_STREAM, LessonAsset::VIDEO_PROVIDER_YOUTUBE], true)
                && $asset->status === LessonAsset::STATUS_ACTIVE
                && (int) $asset->center_id === (int) $lesson->center_id
                && (int) $asset->lesson_id === (int) $lesson->id
                && (int) $block->asset?->id === (int) $asset->id
                && $step->step_type === 'media'
                && (int) $step->center_id === (int) $lesson->center_id
                && (int) $step->lesson_id === (int) $lesson->id
                && (int) $step->lesson_revision_id === (int) $lesson->published_revision_id,
            404,
            'The video does not belong to this published learning step.'
        );

        $sessionId = (string) Str::uuid();
        $requiredSeconds = $asset->duration_seconds !== null
            ? max(1, (int) ceil((int) $asset->duration_seconds * 0.5))
            : 10;
        $now = now();

        VideoPlaybackSession::query()->create([
            'id' => $sessionId,
            'center_id' => $lesson->center_id,
            'student_profile_id' => $student->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $step->lesson_revision_id,
            'lesson_revision_step_id' => $step->id,
            'lesson_asset_id' => $asset->id,
            'provider' => $asset->video_provider,
            'duration_seconds' => $asset->duration_seconds,
            'required_watch_seconds' => $requiredSeconds,
            'accumulated_watched_seconds' => 0,
            'last_position_seconds' => 0,
            'last_playback_state' => false,
            'last_heartbeat_at' => $now,
            'expires_at' => $now->copy()->addHours(2),
        ]);

        return $sessionId;
    }

    /**
     * Record bounded playback telemetry for a server-owned session.
     *
     * Browser/player telemetry remains client-reported. This reduces trivial
     * elapsed-time bypasses; it is not cryptographic proof that a person watched.
     *
     * @return array{accumulated_watched_seconds: float, required_watch_seconds: int, eligible: bool}
     */
    public function recordVideoPlaybackHeartbeat(
        Center $center,
        Course $course,
        Lesson $lesson,
        LessonRevisionStep $step,
        StudentProfile $student,
        string $trackingToken,
        float $currentPositionSeconds,
        bool $isPlaying
    ): array {
        $this->assertStepUnlocked($course, $lesson, $step, $student);
        $block = $step->block()->with('asset')->firstOrFail();
        $asset = $block->asset;

        abort_unless(
            $asset instanceof LessonAsset
                && $asset->asset_type === LessonAsset::TYPE_VIDEO
                && $asset->status === LessonAsset::STATUS_ACTIVE
                && in_array($asset->video_provider, [LessonAsset::VIDEO_PROVIDER_CLOUDFLARE_STREAM, LessonAsset::VIDEO_PROVIDER_YOUTUBE], true),
            409,
            'This video is no longer available for playback tracking.'
        );

        abort_unless(
            is_finite($currentPositionSeconds)
                && $currentPositionSeconds >= 0
                && ($asset->duration_seconds === null || $currentPositionSeconds <= ((int) $asset->duration_seconds + 5)),
            422,
            'The reported playback position is invalid.'
        );

        return DB::transaction(function () use (
            $center,
            $lesson,
            $step,
            $student,
            $asset,
            $trackingToken,
            $currentPositionSeconds,
            $isPlaying
        ): array {
            $session = VideoPlaybackSession::query()
                ->whereKey($trackingToken)
                ->where('center_id', $center->id)
                ->where('student_profile_id', $student->id)
                ->where('lesson_id', $lesson->id)
                ->where('lesson_revision_id', $lesson->published_revision_id)
                ->where('lesson_revision_step_id', $step->id)
                ->where('lesson_asset_id', $asset->id)
                ->where('provider', $asset->video_provider)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($session->completed_at === null, 409, 'This playback session has already been consumed.');
            abort_unless($session->expires_at !== null && $session->expires_at->isFuture(), 410, 'This playback session has expired.');

            $now = now();
            $elapsedSeconds = $session->last_heartbeat_at !== null
                ? $now->getTimestamp() - $session->last_heartbeat_at->getTimestamp()
                : 0;
            $positionDelta = $currentPositionSeconds - (float) $session->last_position_seconds;
            $creditedSeconds = 0.0;

            // Credit only plausible forward playback while the previous heartbeat
            // said the player was active. Long background gaps and seeks are not credited.
            if (
                (bool) $session->last_playback_state
                && $elapsedSeconds > 0
                && $elapsedSeconds <= 20
                && $positionDelta > 0
                && $positionDelta <= ($elapsedSeconds * 2.25) + 1
            ) {
                $creditedSeconds = min($positionDelta, $elapsedSeconds * 2.25);
            }

            $watchedRanges = is_array($session->watched_ranges) ? $session->watched_ranges : [];
            if ($creditedSeconds > 0) {
                $watchedRanges = $this->mergeWatchedRanges(
                    $watchedRanges,
                    (float) $session->last_position_seconds,
                    $currentPositionSeconds
                );
            }
            $accumulated = $this->watchedRangeDuration($watchedRanges);
            $session->forceFill([
                'watched_ranges' => $watchedRanges,
                'accumulated_watched_seconds' => round($accumulated, 3),
                'last_position_seconds' => round($currentPositionSeconds, 3),
                'last_playback_state' => $isPlaying,
                'last_heartbeat_at' => $now,
            ])->save();

            $required = (int) $session->required_watch_seconds;

            return [
                'accumulated_watched_seconds' => round($accumulated, 3),
                'required_watch_seconds' => $required,
                'eligible' => $accumulated >= $required,
            ];
        }, 3);
    }

    private function consumeVideoTrackingSession(
        ?string $trackingToken,
        LessonAsset $asset,
        Lesson $lesson,
        LessonRevisionStep $step,
        StudentProfile $student
    ): bool {
        abort_unless(filled($trackingToken), 422, 'A valid video playback session is required to complete this step.');

        $session = VideoPlaybackSession::query()
            ->whereKey((string) $trackingToken)
            ->where('center_id', $lesson->center_id)
            ->where('student_profile_id', $student->id)
            ->where('lesson_id', $lesson->id)
            ->where('lesson_revision_id', $lesson->published_revision_id)
            ->where('lesson_revision_step_id', $step->id)
            ->where('lesson_asset_id', $asset->id)
            ->where('provider', $asset->video_provider)
            ->lockForUpdate()
            ->firstOrFail();

        if ($session->completed_at !== null) {
            $progress = LessonStepProgress::query()
                ->where('center_id', $lesson->center_id)
                ->where('student_profile_id', $student->id)
                ->where('lesson_revision_step_id', $step->id)
                ->first();

            abort_unless(
                $progress?->status === LessonStepProgress::STATUS_COMPLETED
                    && $progress?->completion_source === 'video_watched',
                409,
                'This playback session has already been consumed.'
            );

            return false;
        }

        abort_unless($session->expires_at !== null && $session->expires_at->isFuture(), 410, 'This playback session has expired.');
        abort_unless(
            (float) $session->accumulated_watched_seconds >= (int) $session->required_watch_seconds,
            422,
            'Video playback has not met the minimum tracked duration.'
        );

        $session->forceFill([
            'completed_at' => now(),
            'last_playback_state' => false,
        ])->save();

        return true;
    }

 the minimum tracked duration.'
        );
    }

    /**
     * Merge newly observed forward playback into unique content-position ranges.
     *
     * @param list<array{0: float, 1: float}> $ranges
     * @return list<array{0: float, 1: float}>
     */
    private function mergeWatchedRanges(array $ranges, float $start, float $end): array
    {
        if ($end <= $start) {
            return $ranges;
        }

        $ranges[] = [round($start, 3), round($end, 3)];
        usort($ranges, fn (array $left, array $right): int => (float) $left[0] <=> (float) $right[0]);

        $merged = [];
        foreach ($ranges as $range) {
            if (! is_array($range) || count($range) !== 2) {
                continue;
            }

            $rangeStart = max(0.0, (float) $range[0]);
            $rangeEnd = max($rangeStart, (float) $range[1]);
            $lastIndex = count($merged) - 1;

            if ($lastIndex < 0 || $rangeStart > $merged[$lastIndex][1] + 0.05) {
                $merged[] = [$rangeStart, $rangeEnd];
                continue;
            }

            $merged[$lastIndex][1] = max($merged[$lastIndex][1], $rangeEnd);
        }

        return $merged;
    }

    /**
     * @param list<array{0: float, 1: float}> $ranges
     */
    private function watchedRangeDuration(array $ranges): float
    {
        return array_reduce(
            $ranges,
            fn (float $total, array $range): float => $total + max(0.0, (float) $range[1] - (float) $range[0]),
            0.0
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
