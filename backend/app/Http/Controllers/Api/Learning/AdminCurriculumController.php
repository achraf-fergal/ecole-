<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseOutcome;
use App\Models\Lesson;
use App\Models\LessonAsset;
use App\Models\LessonBlock;
use App\Models\User;
use App\Services\Billing\CourseMonthlyBillingSettingsService;
use App\Services\CourseCoverImageService;
use App\Services\CourseDescriptionDocumentValidator;
use App\Services\Learning\AdminCurriculumService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminCurriculumController extends Controller
{
    public function __construct(
        protected AdminCurriculumService $curriculumService
    ) {}

    public function curriculum(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $course->load([
            'language:id,center_id,code,name,native_name',
            'level:id,center_id,code,name',
            'outcomes' => fn ($q) => $q->where('center_id', $center->id)->orderBy('sort_order')->orderBy('id'),
        ]);

        $modules = $course->modules()
            ->where('center_id', $center->id)
            ->with([
                'lessons' => function ($query) use ($center): void {
                    $query
                        ->forCenter($center->id)
                        ->with([
                            'draftRevision.blocks.asset',
                            'publishedRevision.blocks.asset',
                            'exercises' => fn ($exercises) => $exercises
                                ->select(['id', 'center_id', 'lesson_id', 'status', 'passing_score', 'total_points'])
                                ->withCount('questions')
                                ->withCount([
                                    'questions as incomplete_questions_count' => function ($questions): void {
                                        $questions->where(function ($question): void {
                                            $question
                                                ->whereNull('prompt')
                                                ->orWhereRaw("TRIM(prompt) = ''")
                                                ->orWhere('points', '<=', 0)
                                                ->orWhere(function ($choice): void {
                                                    $choice
                                                        ->whereIn('question_type', ['single_choice', 'multiple_select'])
                                                        ->where(function ($configuration): void {
                                                            $configuration
                                                                ->has('options', '<', 2)
                                                                ->orWhereDoesntHave('options', fn ($options) => $options->where('is_correct', true));
                                                        });
                                                })
                                                ->orWhere(function ($trueFalse): void {
                                                    $trueFalse
                                                        ->where('question_type', 'true_false')
                                                        ->where(function ($configuration): void {
                                                            $configuration
                                                                ->has('options', '!=', 2)
                                                                ->orWhereHas(
                                                                    'options',
                                                                    fn ($options) => $options->where('is_correct', true),
                                                                    '!=',
                                                                    1
                                                                );
                                                        });
                                                })
                                                ->orWhere(function ($shortAnswer): void {
                                                    $shortAnswer
                                                        ->where('question_type', 'short_answer')
                                                        ->where(function ($configuration): void {
                                                            $configuration
                                                                ->whereNull('answer_config')
                                                                ->orWhereJsonLength('answer_config->accepted_answers', '<', 1);
                                                        });
                                                })
                                                ->orWhere(function ($fillBlanks): void {
                                                    $fillBlanks
                                                        ->where('question_type', 'fill_in_the_blanks')
                                                        ->where(function ($configuration): void {
                                                            $configuration
                                                                ->whereNull('answer_config')
                                                                ->orWhereJsonLength('answer_config->blanks', '<', 1);
                                                        });
                                                });
                                        });
                                    },
                                ])
                                ->withSum('questions', 'points'),
                        ])
                        ->withCount([
                            'assets as assets_count' => fn ($assets) => $assets->where('center_id', $center->id),
                            'exercises as exercises_count' => fn ($exercises) => $exercises->forCenter($center->id),
                        ]);
                },
            ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $allLessons = $modules->flatMap(static fn (CourseModule $m) => $m->lessons);

        $modulePayloads = $modules->map(function (CourseModule $module): array {
            return [
                'id' => $module->id,
                'title' => $module->title,
                'description' => $module->description,
                'sort_order' => $module->sort_order,
                'status' => $module->status,
                'published_at' => $module->published_at?->toIso8601String(),
                'lesson_count' => $module->lessons->count(),
                'published_lesson_count' => $module->lessons->where('status', Lesson::STATUS_PUBLISHED)->count(),
                'lessons' => $module->lessons->map(fn (Lesson $lesson): array => $this->lessonPayload($lesson))->values(),
            ];
        })->values();

        return response()->json([
            'data' => [
                'center' => [
                    'id' => $center->id,
                    'name' => $center->name,
                    'slug' => $center->slug,
                ],
                'course' => [
                    'id' => $course->id,
                    'title' => $course->title,
                    'slug' => $course->slug,
                    'short_description' => $course->short_description,
                    'description' => $course->description,
                    'description_content_json' => $course->description_content_json,
                    'prerequisites' => $course->prerequisites,
                    'target_audience' => $course->target_audience,
                    'cover_image_url' => $course->cover_image_url,
                    'cover_image_alt' => $course->cover_image_alt,
                    'source_locale' => $course->source_locale,
                    'study_format' => $course->study_format,
                    'enrollment_mode' => $course->enrollment_mode,
                    'duration_hours' => $course->duration_hours,
                    'price' => $course->price !== null ? (string) $course->price : null,
                    'currency' => $course->currency,
                    'pricing_mode' => $course->pricing_mode,
                    'is_curriculum_public' => (bool) $course->is_curriculum_public,
                    'progression_mode' => $course->progression_mode ?? Course::PROGRESSION_FREE,
                    'final_exam_policy' => $course->final_exam_policy ?? Course::FINAL_EXAM_NONE,
                    'meta_title' => $course->meta_title,
                    'meta_description' => $course->meta_description,
                    'status' => $course->status,
                    'published_at' => $course->published_at?->toIso8601String(),
                    'first_published_at' => $course->first_published_at?->toIso8601String(),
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
                    'outcomes' => $course->outcomes->map(static fn ($o): array => [
                        'id' => $o->id,
                        'locale' => $o->locale,
                        'content' => $o->content,
                        'is_highlight' => (bool) $o->is_highlight,
                        'sort_order' => (int) $o->sort_order,
                        'status' => $o->status,
                    ])->values(),
                ],
                'language_options' => $center->languages()
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'code', 'name', 'native_name'])
                    ->map(static fn ($l): array => [
                        'id' => $l->id,
                        'code' => $l->code,
                        'name' => $l->name,
                        'native_name' => $l->native_name,
                    ])->values(),
                'level_options' => $center->levels()
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['id', 'code', 'name'])
                    ->map(static fn ($lv): array => [
                        'id' => $lv->id,
                        'code' => $lv->code,
                        'name' => $lv->name,
                    ])->values(),
                'statistics' => [
                    'modules' => $modules->count(),
                    'lessons' => $allLessons->count(),
                    'published_lessons' => $allLessons->where('status', Lesson::STATUS_PUBLISHED)->count(),
                    'draft_lessons' => $allLessons->where('status', Lesson::STATUS_DRAFT)->count(),
                    'archived_lessons' => $allLessons->where('status', Lesson::STATUS_ARCHIVED)->count(),
                    'exercises' => (int) $allLessons->sum('exercises_count'),
                    'assets' => (int) $allLessons->sum('assets_count'),
                ],
                'modules' => $modulePayloads,
            ],
        ]);
    }

    public function storeModule(Request $request): JsonResponse
    {
        [, $course] = $this->resolveCourseContext($request);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', 'string', Rule::in([CourseModule::STATUS_DRAFT, CourseModule::STATUS_PUBLISHED])],
        ]);

        $module = $this->curriculumService->createModule($course, $validated);

        return response()->json([
            'data' => [
                'id' => $module->id,
                'title' => $module->title,
                'description' => $module->description,
                'sort_order' => $module->sort_order,
                'status' => $module->status,
                'published_at' => $module->published_at?->toIso8601String(),
                'lesson_count' => 0,
                'published_lesson_count' => 0,
                'lessons' => [],
            ],
        ], 201);
    }

    public function updateModule(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $module = $this->resolveModule($center, $course, (string) $request->route('module'));

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $this->curriculumService->updateModule($module, $validated);

        return response()->json([
            'data' => [
                'id' => $updated->id,
                'title' => $updated->title,
                'description' => $updated->description,
                'sort_order' => $updated->sort_order,
                'status' => $updated->status,
                'published_at' => $updated->published_at?->toIso8601String(),
            ],
        ]);
    }

    public function publishModule(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $module = $this->resolveModule($center, $course, (string) $request->route('module'));

        $published = $this->curriculumService->publishModule($module);

        return response()->json([
            'data' => [
                'id' => $published->id,
                'status' => $published->status,
                'published_at' => $published->published_at?->toIso8601String(),
            ],
        ]);
    }

    public function restoreModule(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $module = $this->resolveModule($center, $course, (string) $request->route('module'));

        $restored = $this->curriculumService->restoreModule($module);

        return response()->json([
            'data' => [
                'id' => $restored->id,
                'status' => $restored->status,
                'published_at' => $restored->published_at?->toIso8601String(),
            ],
        ]);
    }

    public function reorderModules(Request $request): JsonResponse
    {
        [, $course] = $this->resolveCourseContext($request);

        $validated = $request->validate([
            'module_ids' => ['required', 'array', 'min:1'],
            'module_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $this->curriculumService->reorderModules($course, $validated['module_ids']);

        return response()->json([
            'message' => 'Modules reordered successfully.',
        ]);
    }

    public function archiveModule(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $module = $this->resolveModule($center, $course, (string) $request->route('module'));

        $archived = $this->curriculumService->archiveModule($module);

        return response()->json([
            'data' => [
                'id' => $archived->id,
                'status' => $archived->status,
            ],
        ]);
    }

    public function storeLesson(Request $request): JsonResponse
    {
        [$center, $course, $actor] = $this->resolveCourseContext($request);
        $module = $this->resolveModule($center, $course, (string) $request->route('module'));

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'content_type' => ['required', 'string', Rule::in(Lesson::CANONICAL_KINDS)],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'content_locale' => ['nullable', 'string', 'max:35'],
        ]);

        $lesson = $this->curriculumService->createLesson($module, $validated, $actor);

        return response()->json([
            'data' => $this->lessonPayload($lesson),
        ], 201);
    }

    public function updateLesson(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $lesson = $this->resolveLesson($center, $course, (string) $request->route('lesson'));

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'content_type' => ['sometimes', 'required', 'string', Rule::in(array_merge(Lesson::CANONICAL_KINDS, [Lesson::KIND_LEGACY_MIXED]))],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ]);

        $updated = $this->curriculumService->updateLesson($lesson, $validated);

        return response()->json([
            'data' => $this->lessonPayload($updated),
        ]);
    }

    public function moveLesson(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $lesson = $this->resolveLesson($center, $course, (string) $request->route('lesson'));

        $validated = $request->validate([
            'target_module_id' => ['required', 'integer', 'min:1'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'placement' => ['nullable', 'string', Rule::in(['first', 'last', 'before', 'after'])],
            'anchor_lesson_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $targetModule = $this->resolveModule($center, $course, (string) $validated['target_module_id']);
        $moved = $this->curriculumService->moveLesson(
            $lesson,
            $targetModule,
            $validated['sort_order'] ?? null,
            (string) ($validated['placement'] ?? 'last'),
            isset($validated['anchor_lesson_id']) ? (int) $validated['anchor_lesson_id'] : null
        );

        return response()->json([
            'data' => $this->lessonPayload($moved),
        ]);
    }

    public function reorderLessons(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $module = $this->resolveModule($center, $course, (string) $request->route('module'));

        $validated = $request->validate([
            'lesson_ids' => ['required', 'array', 'min:1'],
            'lesson_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $this->curriculumService->reorderLessons($module, $validated['lesson_ids']);

        return response()->json([
            'message' => 'Lessons reordered successfully.',
        ]);
    }

    public function duplicateLesson(Request $request): JsonResponse
    {
        [$center, $course, $actor] = $this->resolveCourseContext($request);
        $lesson = $this->resolveLesson($center, $course, (string) $request->route('lesson'));

        $copy = $this->curriculumService->duplicateLesson($lesson, $actor);

        return response()->json([
            'data' => $this->lessonPayload($copy),
        ], 201);
    }

    public function archiveLesson(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $lesson = $this->resolveLesson($center, $course, (string) $request->route('lesson'));

        $archived = $this->curriculumService->archiveLesson($lesson);

        return response()->json([
            'data' => [
                'id' => $archived->id,
                'status' => $archived->status,
            ],
        ]);
    }

    public function restoreLesson(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $lesson = $this->resolveLesson($center, $course, (string) $request->route('lesson'));

        $restored = $this->curriculumService->restoreLesson($lesson);

        return response()->json([
            'data' => $this->lessonPayload($restored),
        ]);
    }

    public function updateCourseSettings(
        Request $request,
        CourseCoverImageService $coverImages,
        CourseDescriptionDocumentValidator $descriptionValidator
    ): JsonResponse {
        [$center, $course] = $this->resolveCourseContext($request);

        $supportedLocales = ['en', 'fr'];

        $descriptionValidator->decodeRequestFields(
            $request,
            ['description_content_json', 'outcomes']
        );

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
            'prerequisites' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'target_audience' => ['sometimes', 'nullable', 'string', 'max:10000'],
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
            'enrollment_mode' => ['sometimes', 'required', Rule::in(['individual', 'cohort_based'])],
            'duration_hours' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
            'cover_image_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url:http,https'],
            'cover_image_alt' => ['sometimes', 'nullable', 'string', 'max:255'],
            'cover_image_file' => [
                'sometimes', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192',
                'dimensions:min_width=640,min_height=360,max_width=8000,max_height=8000',
            ],
            'pricing_mode' => ['sometimes', 'required', Rule::in([
                Course::PRICING_FIXED,
                Course::PRICING_FROM,
                Course::PRICING_UPON_REQUEST,
                Course::PRICING_FREE,
            ])],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999.99'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            ...app(CourseMonthlyBillingSettingsService::class)->rules(),
            'is_curriculum_public' => ['sometimes', 'boolean'],
            'progression_mode' => ['sometimes', 'required', Rule::in([Course::PROGRESSION_FREE, Course::PROGRESSION_SEQUENTIAL])],
            'final_exam_policy' => ['sometimes', 'required', Rule::in(Course::FINAL_EXAM_POLICIES)],
            'meta_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'meta_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'outcomes_locale' => ['required_with:outcomes', 'string', Rule::in($supportedLocales)],
            'outcomes' => ['sometimes', 'array', 'max:30'],
            'outcomes.*.id' => ['nullable', 'integer', 'min:1'],
            'outcomes.*.locale' => ['sometimes', 'string', Rule::in($supportedLocales)],
            'outcomes.*.content' => ['required_with:outcomes', 'string', 'max:500'],
            'outcomes.*.is_highlight' => ['sometimes', 'boolean'],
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

        $validated = $this->applyPricingRules($course, $validated);
        app(CourseMonthlyBillingSettingsService::class)->assertValidCourseChanges($course, $validated);

        // Validate outcomes locale & duplicates
        if (array_key_exists('outcomes', $validated)) {
            $targetLocale = (string) $validated['outcomes_locale'];
            $seenNormalized = [];
            foreach ($validated['outcomes'] as $index => $item) {
                if (isset($item['locale']) && $item['locale'] !== $targetLocale) {
                    throw ValidationException::withMessages([
                        "outcomes.{$index}.locale" => ["Outcome locale must match the selected editing locale '{$targetLocale}'."],
                    ]);
                }
                $normalizedText = mb_strtolower(trim((string) ($item['content'] ?? '')));
                if ($normalizedText !== '') {
                    if (in_array($normalizedText, $seenNormalized, true)) {
                        throw ValidationException::withMessages([
                            "outcomes.{$index}.content" => ['Duplicate learning outcomes are not allowed in the same language.'],
                        ]);
                    }
                    $seenNormalized[] = $normalizedText;
                }
            }
        }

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

                $courseData = $validated;
                unset($courseData['outcomes'], $courseData['outcomes_locale']);

                $lockedCourse->fill($courseData)->save();

                if (array_key_exists('outcomes', $validated)) {
                    $targetLocale = (string) $validated['outcomes_locale'];
                    $existingForLocale = CourseOutcome::query()
                        ->where('center_id', $center->id)
                        ->where('course_id', $course->id)
                        ->where('locale', $targetLocale)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    $keptIds = [];
                    $sortOrder = 0;

                    foreach ($validated['outcomes'] as $item) {
                        $text = trim((string) ($item['content'] ?? ''));
                        if ($text === '') {
                            continue;
                        }
                        $isHighlight = (bool) ($item['is_highlight'] ?? false);
                        $outcomeId = isset($item['id']) ? (int) $item['id'] : null;

                        if ($outcomeId !== null && $existingForLocale->has($outcomeId)) {
                            $existing = $existingForLocale->get($outcomeId);
                            $existing->update([
                                'content' => $text,
                                'is_highlight' => $isHighlight,
                                'sort_order' => $sortOrder,
                            ]);
                            $keptIds[] = $outcomeId;
                        } else {
                            $created = CourseOutcome::query()->create([
                                'center_id' => $center->id,
                                'course_id' => $course->id,
                                'locale' => $targetLocale,
                                'content' => $text,
                                'is_highlight' => $isHighlight,
                                'sort_order' => $sortOrder,
                                'status' => 'published',
                                'published_at' => now(),
                            ]);
                            $keptIds[] = $created->id;
                        }
                        $sortOrder++;
                    }

                    // Delete only outcomes removed by the user in this exact locale
                    CourseOutcome::query()
                        ->where('center_id', $center->id)
                        ->where('course_id', $course->id)
                        ->where('locale', $targetLocale)
                        ->whereNotIn('id', $keptIds)
                        ->delete();
                }
            });
        } catch (Throwable $exception) {
            if ($storedCover !== null) {
                $coverImages->delete($storedCover['path']);
            }

            throw $exception;
        }

        return response()->json([
            'data' => $this->courseSettingsPayload($center, $course),
        ]);
    }

    public function publishCourse(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $course = DB::transaction(function () use ($center, $course): Course {
            $locked = Course::query()
                ->forCenter((int) $center->id)
                ->whereKey($course->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => ['Only draft courses can be published.'],
                ]);
            }

            if (trim((string) $locked->title) === '' || trim((string) $locked->slug) === '' || ! $locked->language_id || ! $locked->level_id) {
                throw ValidationException::withMessages([
                    'course' => ['Course title, slug, language, and level are required before publishing.'],
                ]);
            }

            $locked->fill($this->applyPricingRules($locked, []));
            $locked->status = 'published';
            $locked->published_at = now();
            $locked->save();

            return $locked;
        });

        return response()->json([
            'data' => $this->courseSettingsPayload($center, $course),
        ]);
    }

    public function unpublishCourse(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $course = DB::transaction(function () use ($center, $course): Course {
            $locked = Course::query()
                ->forCenter((int) $center->id)
                ->whereKey($course->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'published') {
                throw ValidationException::withMessages([
                    'status' => ['Only published courses can be unpublished.'],
                ]);
            }

            $locked->update([
                'status' => 'draft',
                'published_at' => null,
            ]);

            return $locked;
        });

        return response()->json([
            'data' => $this->courseSettingsPayload($center, $course),
        ]);
    }

    public function archiveCourse(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $course = DB::transaction(function () use ($center, $course): Course {
            $locked = Course::query()
                ->forCenter((int) $center->id)
                ->whereKey($course->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'archived') {
                throw ValidationException::withMessages([
                    'status' => ['Only active courses can be archived.'],
                ]);
            }

            $locked->update(['status' => 'archived']);

            return $locked;
        });

        return response()->json([
            'data' => $this->courseSettingsPayload($center, $course),
        ]);
    }

    public function restoreCourse(Request $request): JsonResponse
    {
        [$center, $course] = $this->resolveCourseContext($request);
        $course = DB::transaction(function () use ($center, $course): Course {
            $locked = Course::query()
                ->forCenter((int) $center->id)
                ->whereKey($course->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'archived') {
                throw ValidationException::withMessages([
                    'status' => ['Only archived courses can be restored.'],
                ]);
            }

            $locked->update([
                'status' => 'draft',
                'published_at' => null,
            ]);

            return $locked;
        });

        return response()->json([
            'data' => $this->courseSettingsPayload($center, $course),
        ]);
    }

    private function courseSettingsPayload(Center $center, Course $course): array
    {
        $fresh = $course->fresh([
            'language:id,center_id,code,name,native_name',
            'level:id,center_id,code,name',
            'outcomes' => fn ($q) => $q->where('center_id', $center->id)->orderBy('sort_order')->orderBy('id'),
        ]);

        return [
            'id' => $fresh->id,
            'title' => $fresh->title,
            'slug' => $fresh->slug,
            'short_description' => $fresh->short_description,
            'description' => $fresh->description,
            'description_content_json' => $fresh->description_content_json,
            'prerequisites' => $fresh->prerequisites,
            'target_audience' => $fresh->target_audience,
            'cover_image_url' => $fresh->cover_image_url,
            'cover_image_alt' => $fresh->cover_image_alt,
            'source_locale' => $fresh->source_locale,
            'study_format' => $fresh->study_format,
            'enrollment_mode' => $fresh->enrollment_mode,
            'duration_hours' => $fresh->duration_hours,
            'price' => $fresh->price !== null ? (string) $fresh->price : null,
            'currency' => $fresh->currency,
            'pricing_mode' => $fresh->pricing_mode,
            'monthly_billing_enabled' => (bool) $fresh->monthly_billing_enabled,
            'monthly_fee_amount' => $fresh->monthly_fee_amount !== null ? (string) $fresh->monthly_fee_amount : null,
            'is_curriculum_public' => (bool) $fresh->is_curriculum_public,
            'progression_mode' => $fresh->progression_mode ?? Course::PROGRESSION_FREE,
            'final_exam_policy' => $fresh->final_exam_policy ?? Course::FINAL_EXAM_NONE,
            'meta_title' => $fresh->meta_title,
            'meta_description' => $fresh->meta_description,
            'status' => $fresh->status,
            'published_at' => $fresh->published_at?->toIso8601String(),
            'first_published_at' => $fresh->first_published_at?->toIso8601String(),
            'updated_at' => $fresh->updated_at?->toIso8601String(),
            'language' => $fresh->language?->only(['id', 'code', 'name', 'native_name']),
            'level' => $fresh->level?->only(['id', 'code', 'name']),
            'outcomes' => $fresh->outcomes->map->only(['id', 'locale', 'content', 'is_highlight', 'sort_order', 'status'])->values(),
        ];
    }

    /**
     * Apply the effective pricing contract for settings updates and publication.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function applyPricingRules(Course $course, array $attributes): array
    {
        $pricingMode = $attributes['pricing_mode'] ?? $course->pricing_mode ?? Course::PRICING_UPON_REQUEST;
        $price = array_key_exists('price', $attributes) ? $attributes['price'] : $course->price;
        $currency = array_key_exists('currency', $attributes) ? $attributes['currency'] : $course->currency;

        if ($currency === null) {
            unset($attributes['currency']);
        }

        if (in_array($pricingMode, [Course::PRICING_FIXED, Course::PRICING_FROM], true)) {
            if ($price === null || ! is_numeric($price) || (float) $price <= 0) {
                throw ValidationException::withMessages([
                    'price' => ['A positive price is required when pricing mode is fixed or starting from.'],
                ]);
            }

            $normalizedCurrency = is_string($currency) ? strtoupper(trim($currency)) : '';
            if (! preg_match('/^[A-Z]{3}$/', $normalizedCurrency)) {
                throw ValidationException::withMessages([
                    'currency' => ['A valid three-letter currency code is required when pricing mode is fixed or starting from.'],
                ]);
            }

            $attributes['price'] = $price;
            $attributes['currency'] = $normalizedCurrency;
        } elseif ($pricingMode === Course::PRICING_FREE) {
            if (array_key_exists('price', $attributes) && $price !== null && is_numeric($price) && (float) $price > 0) {
                throw ValidationException::withMessages([
                    'price' => ['A free course cannot have a non-zero price.'],
                ]);
            }

            $attributes['price'] = null;
        } else {
            $attributes['price'] = null;
        }

        return $attributes;
    }

    private function lessonPayload(Lesson $lesson): array
    {
        $activeRevision = $lesson->draftRevision ?? $lesson->publishedRevision;
        $blocks = $activeRevision?->blocks ?? collect();
        $effectiveKind = $this->curriculumService->classifyRevisionKind($activeRevision, $lesson);

        $videoBlock = $blocks->first(
            static fn (LessonBlock $b): bool => $b->block_type === LessonBlock::TYPE_MEDIA
                && $b->asset !== null
                && $b->asset->status !== LessonAsset::STATUS_ARCHIVED
                && $b->asset->asset_type === LessonAsset::TYPE_VIDEO
        );
        $resourceCount = $blocks->filter(
            static fn (LessonBlock $b): bool => $b->block_type === LessonBlock::TYPE_MEDIA
                && $b->asset !== null
                && $b->asset->status !== LessonAsset::STATUS_ARCHIVED
                && $b->asset->asset_type !== LessonAsset::TYPE_VIDEO
        )->count();
        $brokenMediaCount = $blocks->filter(
            static fn (LessonBlock $b): bool => $b->block_type === LessonBlock::TYPE_MEDIA
                && ($b->asset === null || $b->asset->status === LessonAsset::STATUS_ARCHIVED)
        )->count();
        $hasReadingContent = $blocks->contains(
            static fn (LessonBlock $b): bool => $b->block_type === LessonBlock::TYPE_TEXT
        );

        $exerciseBlock = $blocks->first(static fn (LessonBlock $b): bool => $b->block_type === LessonBlock::TYPE_EXERCISE);
        $primaryExercise = $exerciseBlock && $lesson->relationLoaded('exercises')
            ? $lesson->exercises->firstWhere('id', $exerciseBlock->exercise_id)
            : ($lesson->relationLoaded('exercises') ? $lesson->exercises->first() : null);

        $loadedQuestions = $primaryExercise?->relationLoaded('questions')
            ? $primaryExercise->questions
            : null;
        $questionCount = (int) ($primaryExercise?->questions_count ?? $loadedQuestions?->count() ?? 0);
        $totalPoints = (float) (
            $primaryExercise?->questions_sum_points
            ?? $loadedQuestions?->sum(static fn ($question): float => (float) $question->points)
            ?? 0
        );
        $incompleteQuestionCount = (int) ($primaryExercise?->incomplete_questions_count ?? 0);
        $storedTotalPoints = (float) ($primaryExercise?->total_points ?? 0);
        $toMinorUnits = static fn (float $points): int => (int) round($points * 100);
        $exerciseNeedsAttention = $primaryExercise !== null && (
            $questionCount === 0
            || $incompleteQuestionCount > 0
            || $totalPoints <= 0
            || $toMinorUnits($totalPoints) !== $toMinorUnits($storedTotalPoints)
        );

        $thumbnailBlocks = $blocks;
        if ($lesson->draftRevision !== null && $lesson->publishedRevision !== null) {
            $thumbnailBlocks = $thumbnailBlocks->concat($lesson->publishedRevision->blocks);
        }

        $thumbnailVideoBlock = $thumbnailBlocks->first(
            static fn (LessonBlock $b): bool => $b->block_type === LessonBlock::TYPE_MEDIA
                && $b->asset !== null
                && $b->asset->status !== LessonAsset::STATUS_ARCHIVED
                && $b->asset->asset_type === LessonAsset::TYPE_VIDEO
        );
        $imageBlock = $thumbnailBlocks->first(
            static fn (LessonBlock $b): bool => $b->block_type === LessonBlock::TYPE_MEDIA
                && $b->asset !== null
                && $b->asset->status !== LessonAsset::STATUS_ARCHIVED
                && $b->asset->asset_type === LessonAsset::TYPE_IMAGE
        );

        $embeddedImage = null;
        foreach ($thumbnailBlocks as $block) {
            if ($block->block_type !== LessonBlock::TYPE_TEXT || ! is_array($block->content_json)) {
                continue;
            }

            $nodes = [$block->content_json];
            while ($nodes !== []) {
                $node = array_pop($nodes);
                if (! is_array($node)) {
                    continue;
                }

                if (($node['type'] ?? null) === 'image' && is_array($node['attrs'] ?? null)) {
                    $rawAssetId = $node['attrs']['assetId'] ?? null;
                    $assetId = is_int($rawAssetId)
                        ? $rawAssetId
                        : (is_string($rawAssetId) && ctype_digit($rawAssetId) ? (int) $rawAssetId : null);

                    if ($assetId !== null && $assetId > 0) {
                        $asset = LessonAsset::query()
                            ->forCenter((int) $lesson->center_id)
                            ->where('lesson_id', $lesson->id)
                            ->whereKey($assetId)
                            ->where('asset_type', LessonAsset::TYPE_IMAGE)
                            ->where('status', LessonAsset::STATUS_ACTIVE)
                            ->first();

                        if ($asset) {
                            $embeddedImage = [
                                'asset_id' => $asset->id,
                                'alt' => is_string($node['attrs']['alt'] ?? null) ? $node['attrs']['alt'] : null,
                            ];
                            break 2;
                        }
                    }
                }

                if (is_array($node['content'] ?? null)) {
                    array_push($nodes, ...$node['content']);
                }
            }
        }

        $hasContentBlocks = collect([
            $lesson->draftRevision,
            $lesson->publishedRevision,
        ])->contains(static fn ($revision): bool => $revision !== null && $revision->blocks->isNotEmpty());

        $thumbnailUrl = null;
        $thumbnailAssetId = null;
        $thumbnailAlt = null;

        if ($thumbnailVideoBlock && $thumbnailVideoBlock->asset?->video_provider === LessonAsset::VIDEO_PROVIDER_YOUTUBE && $thumbnailVideoBlock->asset->provider_asset_id) {
            $thumbnailUrl = 'https://i.ytimg.com/vi/'.rawurlencode($thumbnailVideoBlock->asset->provider_asset_id).'/hqdefault.jpg';
            $thumbnailAlt = $thumbnailVideoBlock->asset->title ?: $lesson->title;
        } elseif ($embeddedImage !== null) {
            $thumbnailAssetId = $embeddedImage['asset_id'];
            $thumbnailAlt = $embeddedImage['alt'] ?: $lesson->title;
        } elseif ($imageBlock && $imageBlock->asset) {
            $thumbnailAssetId = $imageBlock->asset->id;
            $thumbnailAlt = $imageBlock->asset->alt_text ?: $imageBlock->asset->title ?: $lesson->title;
        }

        return [
            'id' => $lesson->id,
            'course_module_id' => $lesson->course_module_id,
            'title' => $lesson->title,
            'description' => $lesson->description,
            'content_type' => $lesson->content_type,
            'effective_kind' => $effectiveKind,
            'can_change_content_type' => ! $hasContentBlocks,
            'duration_minutes' => $lesson->duration_minutes,
            'sort_order' => $lesson->sort_order,
            'status' => $lesson->status,
            'published_at' => $lesson->published_at?->toIso8601String(),
            'updated_at' => $lesson->updated_at?->toIso8601String(),
            'draft_revision_id' => $lesson->draft_revision_id,
            'published_revision_id' => $lesson->published_revision_id,
            'has_draft_changes' => $lesson->draft_revision_id !== null,
            'thumbnail_url' => $thumbnailUrl,
            'thumbnail_asset_id' => $thumbnailAssetId,
            'thumbnail_alt' => $thumbnailAlt,
            'assets_count' => (int) ($lesson->assets_count ?? 0),
            'exercises_count' => (int) ($lesson->exercises_count ?? 0),
            'summary' => [
                'has_video' => $videoBlock !== null,
                'video_duration_seconds' => $videoBlock?->asset?->duration_seconds,
                'has_reading_content' => $hasReadingContent,
                'resources_count' => $resourceCount,
                'broken_media_count' => $brokenMediaCount,
                'question_count' => $questionCount,
                'incomplete_question_count' => $incompleteQuestionCount,
                'total_points' => $totalPoints,
                'passing_score' => $primaryExercise !== null ? (float) $primaryExercise->passing_score : null,
                'exercise_status' => $primaryExercise?->status,
                'exercise_readiness' => $primaryExercise === null
                    ? null
                    : ($exerciseNeedsAttention
                        ? 'needs_attention'
                        : ($primaryExercise->status === 'published' ? 'ready' : 'draft')),
            ],
        ];
    }

    /**
     * @return array{0: Center, 1: Course, 2: User}
     */
    private function resolveCourseContext(Request $request): array
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center not found.');

        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        $hasAdminAccess = $user->isPlatformAdmin() || $user->hasAnyRoleInCenter($center, ['center_admin']);
        abort_unless($hasAdminAccess, 403, 'Administrative learning access is required.');

        $courseParam = (string) $request->route('course');
        $course = Course::query()
            ->forCenter($center->id)
            ->when(
                ctype_digit($courseParam),
                fn ($q) => $q->where('id', (int) $courseParam),
                fn ($q) => $q->where('slug', $courseParam)
            )
            ->firstOrFail();

        return [$center, $course, $user];
    }

    private function resolveModule(Center $center, Course $course, string $moduleParam): CourseModule
    {
        abort_unless(ctype_digit($moduleParam), 404, 'Module not found.');

        return CourseModule::query()
            ->forCenter($center->id)
            ->where('course_id', $course->id)
            ->whereKey((int) $moduleParam)
            ->firstOrFail();
    }

    private function resolveLesson(Center $center, Course $course, string $lessonParam): Lesson
    {
        abort_unless(ctype_digit($lessonParam), 404, 'Lesson not found.');

        return Lesson::query()
            ->forCenter($center->id)
            ->whereHas('courseModule', fn ($q) => $q->where('center_id', $center->id)->where('course_id', $course->id))
            ->whereKey((int) $lessonParam)
            ->firstOrFail();
    }
}
