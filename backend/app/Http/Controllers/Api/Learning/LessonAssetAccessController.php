<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonAsset;
use App\Models\LessonBlock;
use App\Models\LessonRevisionStep;
use App\Models\StudentProfile;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\LearningProgressionService;
use App\Services\Learning\LessonAssetAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class LessonAssetAccessController extends Controller
{
    public function __construct(
        protected LessonAssetAccessService $assetAccess,
        protected LearningAccessService $learningAccess,
        protected LearningProgressionService $progression
    ) {}

    /**
     * Issue authorized preview access for a lesson asset.
     */
    public function show(Request $request): JsonResponse
    {
        $asset = $this->resolveAsset($request);
        $access = $this->assetAccess->createPreviewAccess($asset);

        if (
            $asset->asset_type === LessonAsset::TYPE_VIDEO
            && in_array($asset->video_provider, [LessonAsset::VIDEO_PROVIDER_CLOUDFLARE_STREAM, LessonAsset::VIDEO_PROVIDER_YOUTUBE], true)
            && $request->routeIs('api.centers.courses.learn.*')
        ) {
            $center = $request->attributes->get('current_center');
            abort_unless($center instanceof Center, 404, 'Center not found.');

            // Administrative previews do not represent a student playback session.
            // A student session must be tied to the exact media step being rendered.
            if (! $this->learningAccess->isAdministrativeViewer($request->user(), $center)) {
                $student = $this->learningAccess->findActiveStudentProfile($request->user(), $center);
                abort_unless($student instanceof StudentProfile, 403, 'Active student profile required.');

                if ($request->filled('step_id')) {
                    $stepId = filter_var($request->query('step_id'), FILTER_VALIDATE_INT);
                    abort_unless($stepId !== false && $stepId > 0, 422, 'A valid learning step is required.');

                    $lesson = Lesson::query()
                        ->forCenter($center->id)
                        ->whereKey($asset->lesson_id)
                        ->firstOrFail();
                    $step = LessonRevisionStep::query()
                        ->where('center_id', $center->id)
                        ->where('lesson_id', $lesson->id)
                        ->where('lesson_revision_id', $lesson->published_revision_id)
                        ->whereKey($stepId)
                        ->with('block')
                        ->firstOrFail();

                    abort_unless(
                        $step->step_type === 'media'
                            && (int) $step->block?->lesson_asset_id === (int) $asset->id,
                        404,
                        'The video does not belong to this published learning step.'
                    );

                    $courseParam = (string) $request->route('course');
                    $courseQuery = Course::query()->forCenter($center->id);
                    if (ctype_digit($courseParam)) {
                        $courseQuery->whereKey((int) $courseParam);
                    } else {
                        $courseQuery->where('slug', $courseParam);
                    }
                    $course = $courseQuery->firstOrFail();

                    $this->progression->assertStepUnlocked($course, $lesson, $step, $student);
                    $access['tracking_token'] = $this->progression->issueVideoTrackingSession($asset, $student, $lesson, $step);
                }
            }
        }

        return response()->json([
            'data' => $access,
        ]);
    }

    /**
     * Download an asset when its download permission is enabled.
     */
    public function download(Request $request): Response
    {
        $asset = $this->resolveAsset($request);

        return $this->assetAccess->download($asset);
    }

    /**
     * Resolve the asset inside an authorized course and lesson.
     */
    private function resolveAsset(Request $request): LessonAsset
    {
        $center = $request->attributes->get('current_center');

        abort_unless(
            $center instanceof Center,
            404,
            'Center not found.'
        );

        $courseParam = (string) $request->route('course');

        $courseQuery = Course::query()
            ->forCenter($center->id);

        if (ctype_digit($courseParam)) {
            $courseQuery->whereKey((int) $courseParam);
        } else {
            $courseQuery->where('slug', $courseParam);
        }

        $course = $courseQuery->firstOrFail();

        $isTeacherRoute = $request->routeIs('api.centers.teacher.learning.*');
        if ($isTeacherRoute) {
            abort_unless($this->learningAccess->canTeachCourse($request->user(), $course, $center), 403, 'Teacher assignment required.');
        }

        if (! $isTeacherRoute) {
            Gate::authorize('viewLearning', [$course, $center]);
        }

        $isAdminPreview = ! $isTeacherRoute && $this->learningAccess
            ->isAdministrativeViewer(
                $request->user(),
                $center
            );

        $lessonParam = (string) $request->route('lesson');

        abort_unless(
            ctype_digit($lessonParam),
            404,
            'Lesson not found.'
        );

        $lessonQuery = Lesson::query()
            ->forCenter($center->id)
            ->whereKey((int) $lessonParam);

        if (! $isAdminPreview) {
            $lessonQuery
                ->published()
                ->whereHas(
                    'courseModule',
                    function (Builder $query) use ($center, $course): void {
                        $query
                            ->forCenter($center->id)
                            ->where('course_id', $course->id)
                            ->published();
                    }
                )
                ->whereHas(
                    'publishedRevision',
                    function (Builder $query): void {
                        $query->published();
                    }
                );
        } else {
            // Administrators may preview assets in unpublished lessons.
            $lessonQuery->whereHas(
                'courseModule',
                function (Builder $query) use ($center, $course): void {
                    $query
                        ->forCenter($center->id)
                        ->where('course_id', $course->id);
                }
            );
        }

        $lesson = $lessonQuery->firstOrFail();

        if (! $isTeacherRoute) {
            Gate::authorize('viewLearning', [$lesson, $course, $center]);
        }

        $assetParam = (string) $request->route('asset');

        abort_unless(
            ctype_digit($assetParam),
            404,
            'Asset not found.'
        );

        // Archived assets remain unavailable until explicitly restored.
        $assetQuery = LessonAsset::query()
            ->forCenter($center->id)
            ->where('lesson_id', $lesson->id)
            ->active()
            ->whereKey((int) $assetParam);

        if (! $isAdminPreview) {
            $assetQuery->whereHas(
                'blocks',
                function (Builder $query) use ($lesson): void {
                    $query
                        ->forCenter($lesson->center_id)
                        ->where('lesson_id', $lesson->id)
                        ->where(
                            'lesson_revision_id',
                            $lesson->published_revision_id
                        )
                        ->where(
                            'block_type',
                            LessonBlock::TYPE_MEDIA
                        );
                }
            );
        }

        $asset = $assetQuery->firstOrFail();
        if (! $isTeacherRoute && ! $isAdminPreview && $this->progression->isSequential($course)) {
            $student = $this->learningAccess->findActiveStudentProfile($request->user(), $center);
            abort_unless($student instanceof StudentProfile, 403, 'Active student profile required.');

            if ($request->filled('step_id')) {
                $stepId = filter_var($request->query('step_id'), FILTER_VALIDATE_INT);
                abort_unless($stepId !== false && $stepId > 0, 422, 'A valid learning step is required.');
                $step = LessonRevisionStep::query()
                    ->where('center_id', $center->id)
                    ->where('lesson_id', $lesson->id)
                    ->where('lesson_revision_id', $lesson->published_revision_id)
                    ->whereKey($stepId)
                    ->with('block')
                    ->firstOrFail();
                abort_unless(
                    $step->step_type === 'media' && (int) $step->block?->lesson_asset_id === (int) $asset->id,
                    404,
                    'The video does not belong to this published learning step.'
                );
                $this->progression->assertStepUnlocked($course, $lesson, $step, $student);
            } else {
                $block = LessonBlock::query()
                    ->where('center_id', $center->id)
                    ->where('lesson_id', $lesson->id)
                    ->where('lesson_revision_id', $lesson->published_revision_id)
                    ->where('block_type', LessonBlock::TYPE_MEDIA)
                    ->where('lesson_asset_id', $asset->id)
                    ->firstOrFail();
                $this->progression->assertBlockUnlocked($course, $lesson, $block, $student);
            }
        }

        return $asset;
    }
}
