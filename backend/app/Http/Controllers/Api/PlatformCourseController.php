<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Lesson;
use App\Services\Billing\CourseMonthlyBillingSettingsService;
use App\Services\CourseCoverImageService;
use App\Services\CourseDescriptionDocumentValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class PlatformCourseController extends Controller
{
    /**
     * Return lightweight course and curriculum metadata for the admin details page.
     * Lesson content and protected asset URLs are loaded separately on demand.
     */
    public function show(
        Center $center,
        string $courseSlug
    ): JsonResponse {
        $course = $this->courseForCenter($center, $courseSlug)
            ->load([
                'language:id,center_id,code,name,native_name',
                'level:id,center_id,code,name',
            ]);

        $modules = $course->modules()
            ->where('center_id', $center->id)
            ->with([
                'lessons' => function ($query) use ($center): void {
                    $query
                        ->forCenter($center->id)
                        ->withCount([
                            'assets as assets_count' => fn ($assets) => $assets
                                ->where('center_id', $center->id),
                            'exercises as exercises_count' => fn ($exercises) => $exercises
                                ->forCenter($center->id),
                        ]);
                },
            ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $lessons = $modules->flatMap(
            static fn (CourseModule $module) => $module->lessons
        );

        $modulePayload = $modules->map(
            static function (CourseModule $module): array {
                return [
                    'id' => $module->id,
                    'title' => $module->title,
                    'description' => $module->description,
                    'sort_order' => $module->sort_order,
                    'status' => $module->status,
                    'published_at' => $module->published_at?->toIso8601String(),
                    'lesson_count' => $module->lessons->count(),
                    'published_lesson_count' => $module->lessons
                        ->where('status', Lesson::STATUS_PUBLISHED)
                        ->count(),
                    'lessons' => $module->lessons->map(
                        static fn (Lesson $lesson): array => [
                            'id' => $lesson->id,
                            'title' => $lesson->title,
                            'description' => $lesson->description,
                            'content_type' => $lesson->content_type,
                            'duration_minutes' => $lesson->duration_minutes,
                            'sort_order' => $lesson->sort_order,
                            'status' => $lesson->status,
                            'published_at' => $lesson->published_at?->toIso8601String(),
                            'updated_at' => $lesson->updated_at?->toIso8601String(),
                            'assets_count' => (int) $lesson->assets_count,
                            'exercises_count' => (int) $lesson->exercises_count,
                        ]
                    )->values(),
                ];
            }
        )->values();

        return response()->json([
            'data' => [
                'center' => [
                    'id' => $center->id,
                    'name' => $center->name,
                    'slug' => $center->slug,
                ],
                'course' => $this->coursePayload($course),
                'statistics' => [
                    'modules' => $modules->count(),
                    'lessons' => $lessons->count(),
                    'published_lessons' => $lessons
                        ->where('status', Lesson::STATUS_PUBLISHED)
                        ->count(),
                    'draft_lessons' => $lessons
                        ->where('status', Lesson::STATUS_DRAFT)
                        ->count(),
                    'archived_lessons' => $lessons
                        ->where('status', Lesson::STATUS_ARCHIVED)
                        ->count(),
                    'exercises' => (int) $lessons->sum('exercises_count'),
                    'assets' => (int) $lessons->sum('assets_count'),
                ],
                'modules' => $modulePayload,
                'language_options' => $center->languages()
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'code', 'name', 'native_name'])
                    ->map(static fn ($language): array => [
                        'id' => $language->id,
                        'code' => $language->code,
                        'name' => $language->name,
                        'native_name' => $language->native_name,
                    ])
                    ->values(),
                'level_options' => $center->levels()
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'code', 'name'])
                    ->map(static fn ($level): array => [
                        'id' => $level->id,
                        'code' => $level->code,
                        'name' => $level->name,
                    ])
                    ->values(),
            ],
        ]);
    }

    /** Update course metadata and its publication state for a platform admin. */
    public function update(
        Request $request,
        Center $center,
        string $courseSlug,
        CourseCoverImageService $coverImages,
        CourseDescriptionDocumentValidator $descriptionValidator
    ): JsonResponse {
        $course = $this->courseForCenter($center, $courseSlug);

        $descriptionValidator->decodeRequestFields($request, ['description_content_json']);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:150',
                Rule::unique('courses', 'slug')
                    ->where('center_id', $center->id)
                    ->ignore($course->id),
            ],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'description' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'description_content_json' => ['sometimes', 'nullable', 'array'],
            'language_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('languages', 'id')->where('center_id', $center->id),
            ],
            'level_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('levels', 'id')->where('center_id', $center->id),
            ],
            'source_locale' => ['sometimes', 'required', 'string', 'max:35'],
            'study_format' => ['sometimes', 'required', Rule::in(['online', 'in_person', 'hybrid'])],
            ...app(CourseMonthlyBillingSettingsService::class)->rules(),
            'enrollment_mode' => ['sometimes', 'required', Rule::in(['individual', 'cohort_based'])],
            'duration_hours' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
            'starts_on' => ['sometimes', 'nullable', 'date'],
            'ends_on' => ['sometimes', 'nullable', 'date'],
            'cover_image_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url:http,https'],
            'cover_image_alt' => ['sometimes', 'nullable', 'string', 'max:255'],
            'cover_image_file' => [
                'sometimes', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192',
                'dimensions:min_width=640,min_height=360,max_width=8000,max_height=8000',
            ],
            'status' => ['sometimes', 'required', Rule::in(['draft', 'published', 'archived'])],
        ]);

        if (array_key_exists('description_content_json', $validated)) {
            $validated['description_content_json'] = $descriptionValidator->validate(
                $validated['description_content_json']
            );
        }

        $targetFormat = $validated['study_format'] ?? $course->study_format;
        $targetEnrollmentMode = $validated['enrollment_mode'] ?? $course->enrollment_mode;
        if ($targetFormat !== 'online' && $targetEnrollmentMode !== 'cohort_based') {
            throw ValidationException::withMessages(['enrollment_mode' => ['In-person and hybrid courses require scheduled class groups.']]);
        }
        if ($targetEnrollmentMode !== $course->enrollment_mode && $course->enrollments()->exists()) {
            throw ValidationException::withMessages(['enrollment_mode' => ['Enrollment mode cannot be changed while student enrollment history exists.']]);
        }
        app(CourseMonthlyBillingSettingsService::class)->assertValidCourseChanges($course, $validated);

        $storedCover = null;
        if (($validated['cover_image_file'] ?? null) instanceof UploadedFile) {
            $storedCover = $coverImages->store(
                $validated['cover_image_file'],
                (int) $center->id,
                (int) $course->id
            );
            $validated['cover_image_url'] = $storedCover['url'];
        }
        unset($validated['cover_image_file']);

        try {
            DB::transaction(function () use ($center, $course, $validated): void {
                $lockedCourse = Course::query()->forCenter((int) $center->id)
                    ->whereKey($course->id)->lockForUpdate()->firstOrFail();
                $lockedTargetFormat = $validated['study_format'] ?? $lockedCourse->study_format;
                $lockedTargetEnrollmentMode = $validated['enrollment_mode'] ?? $lockedCourse->enrollment_mode;
                if ($lockedTargetFormat !== 'online' && $lockedTargetEnrollmentMode !== 'cohort_based') {
                    throw ValidationException::withMessages(['enrollment_mode' => ['In-person and hybrid courses require scheduled class groups.']]);
                }
                if ($lockedTargetEnrollmentMode !== $lockedCourse->enrollment_mode && $lockedCourse->enrollments()->exists()) {
                    throw ValidationException::withMessages(['enrollment_mode' => ['Enrollment mode cannot be changed while student enrollment history exists.']]);
                }
                app(CourseMonthlyBillingSettingsService::class)->assertValidCourseChanges($lockedCourse, $validated);

                $effectiveStartsOn = array_key_exists('starts_on', $validated)
                    ? $validated['starts_on']
                    : $lockedCourse->starts_on?->toDateString();
                $effectiveEndsOn = array_key_exists('ends_on', $validated)
                    ? $validated['ends_on']
                    : $lockedCourse->ends_on?->toDateString();
                if ($effectiveStartsOn !== null && $effectiveEndsOn !== null && $effectiveEndsOn < $effectiveStartsOn) {
                    throw ValidationException::withMessages(['ends_on' => ['The course end date must be a date after or equal to the start date.']]);
                }

                $courseData = $validated;
                if (array_key_exists('status', $courseData)) {
                    $courseData['published_at'] = $courseData['status'] === 'published'
                        ? ($lockedCourse->status === 'published' ? ($lockedCourse->published_at ?? now()) : now())
                        : null;
                }
                $lockedCourse->fill($courseData)->save();
            });
        } catch (Throwable $exception) {
            if ($storedCover !== null) {
                $coverImages->delete($storedCover['path']);
            }

            throw $exception;
        }

        return response()->json([
            'data' => $this->coursePayload(
                $course->fresh([
                    'language:id,center_id,code,name,native_name',
                    'level:id,center_id,code,name',
                ])
            ),
        ]);
    }

    private function courseForCenter(Center $center, string $courseSlug): Course
    {
        return $center->courses()
            ->where('slug', $courseSlug)
            ->firstOrFail();
    }

    private function coursePayload(Course $course): array
    {
        return [
            'id' => $course->id,
            'title' => $course->title,
            'slug' => $course->slug,
            'short_description' => $course->short_description,
            'description' => $course->description,
            'description_content_json' => $course->description_content_json,
            'source_locale' => $course->source_locale,
            'study_format' => $course->study_format,
            'monthly_billing_enabled' => (bool) $course->monthly_billing_enabled,
            'monthly_fee_amount' => $course->monthly_fee_amount !== null ? (string) $course->monthly_fee_amount : null,
            'enrollment_mode' => $course->enrollment_mode,
            'duration_hours' => $course->duration_hours,
            'starts_on' => $course->starts_on?->toDateString(),
            'ends_on' => $course->ends_on?->toDateString(),
            'cover_image_url' => $course->cover_image_url,
            'cover_image_alt' => $course->cover_image_alt,
            'status' => $course->status,
            'published_at' => $course->published_at?->toIso8601String(),
            'updated_at' => $course->updated_at?->toIso8601String(),
            'language' => $course->language ? [
                'id' => $course->language->id,
                'code' => $course->language->code,
                'name' => $course->language->name,
                'native_name' => $course->language->native_name,
            ] : null,
            'level' => $course->level ? [
                'id' => $course->level->id,
                'code' => $course->level->code,
                'name' => $course->level->name,
            ] : null,
        ];
    }
}
