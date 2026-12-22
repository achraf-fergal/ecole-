<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Course;
use App\Services\Billing\CourseMonthlyBillingSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CenterAdminCourseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in(['draft', 'published', 'archived'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $courses = $center->courses()
            ->select([
                'id', 'center_id', 'language_id', 'level_id', 'title', 'slug',
                'short_description', 'cover_image_url', 'source_locale',
                'study_format', 'enrollment_mode', 'duration_hours', 'starts_on', 'ends_on', 'status',
                'price', 'currency', 'pricing_mode', 'monthly_billing_enabled', 'monthly_fee_amount',
                'published_at', 'sort_order', 'updated_at',
            ])
            ->with([
                'language:id,center_id,code,name,native_name',
                'level:id,center_id,code,name',
            ])
            ->withCount(['modules', 'enrollments'])
            ->when(! empty($validated['search']), function ($query) use ($validated): void {
                $search = trim($validated['search']);
                $query->where(function ($builder) use ($search): void {
                    $builder->where('title', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%");
                });
            })
            ->when(! empty($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->orderBy('sort_order')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $courses->through(fn (Course $course): array => $this->coursePayload($course));

        return response()->json([
            'center' => [
                'id' => $center->id,
                'name' => $center->name,
                'slug' => $center->slug,
                'status' => $center->status,
                'default_locale' => $center->default_locale,
            ],
            'language_options' => $center->languages()
                ->where('is_active', true)
                ->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'code', 'name', 'native_name']),
            'level_options' => $center->levels()
                ->where('is_active', true)
                ->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'code', 'name']),
            'courses' => $courses,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $normalized = [];
        foreach (['title', 'slug', 'source_locale'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $normalized[$field] = trim($value);
            }
        }
        $request->merge($normalized);

        $validated = Validator::make($request->all(), [
            'title' => ['required', 'string', 'max:255'],
            'slug' => [
                'required', 'string', 'alpha_dash', 'max:150',
                Rule::unique('courses', 'slug')->where('center_id', $center->id),
            ],
            'language_id' => [
                'required', 'integer',
                Rule::exists('languages', 'id')->where(fn ($query) => $query
                    ->where('center_id', $center->id)
                    ->where('is_active', true)),
            ],
            'level_id' => [
                'required', 'integer',
                Rule::exists('levels', 'id')->where(fn ($query) => $query
                    ->where('center_id', $center->id)
                    ->where('is_active', true)),
            ],
            'study_format' => ['required', Rule::in(['online', 'in_person', 'hybrid'])],
            'source_locale' => ['required', 'string', 'max:35'],
            'starts_on' => ['sometimes', 'nullable', 'date'],
            'ends_on' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_on'],
            ...app(CourseMonthlyBillingSettingsService::class)->rules(),
        ])->validate();

        app(CourseMonthlyBillingSettingsService::class)->assertValid(
            $validated['study_format'], (bool) ($validated['monthly_billing_enabled'] ?? false), $validated['monthly_fee_amount'] ?? null
        );

        $course = DB::transaction(function () use ($center, $validated): Course {
            return $center->courses()->create([
                'language_id' => $validated['language_id'],
                'level_id' => $validated['level_id'],
                'title' => $validated['title'],
                'slug' => $validated['slug'],
                'source_locale' => $validated['source_locale'],
                'study_format' => $validated['study_format'],
                'monthly_billing_enabled' => (bool) ($validated['monthly_billing_enabled'] ?? false),
                'monthly_fee_amount' => $validated['monthly_fee_amount'] ?? null,
                'enrollment_mode' => $validated['study_format'] === 'online' ? 'individual' : 'cohort_based',
                'starts_on' => $validated['starts_on'] ?? null,
                'ends_on' => $validated['ends_on'] ?? null,
                'currency' => 'MAD',
                'pricing_mode' => Course::PRICING_UPON_REQUEST,
                'is_curriculum_public' => false,
                'progression_mode' => Course::PROGRESSION_FREE,
                'status' => 'draft',
                'published_at' => null,
                'sort_order' => 0,
            ]);
        });

        return response()->json([
            'data' => $this->coursePayload($course->load([
                'language:id,center_id,code,name,native_name',
                'level:id,center_id,code,name',
            ])),
        ], 201);
    }

    private function currentCenter(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center not found.');

        return $center;
    }

    /** @return array<string, mixed> */
    private function coursePayload(Course $course): array
    {
        return [
            'id' => $course->id,
            'title' => $course->title,
            'slug' => $course->slug,
            'short_description' => $course->short_description,
            'cover_image_url' => $course->cover_image_url,
            'source_locale' => $course->source_locale,
            'study_format' => $course->study_format,
            'price' => $course->price !== null ? (string) $course->price : null,
            'currency' => $course->currency,
            'pricing_mode' => $course->pricing_mode,
            'monthly_billing_enabled' => (bool) $course->monthly_billing_enabled,
            'monthly_fee_amount' => $course->monthly_fee_amount !== null ? (string) $course->monthly_fee_amount : null,
            'enrollment_mode' => $course->enrollment_mode,
            'duration_hours' => $course->duration_hours,
            'starts_on' => $course->starts_on?->toDateString(),
            'ends_on' => $course->ends_on?->toDateString(),
            'status' => $course->status,
            'published_at' => $course->published_at?->toIso8601String(),
            'updated_at' => $course->updated_at?->toIso8601String(),
            'modules_count' => (int) ($course->modules_count ?? 0),
            'enrollments_count' => (int) ($course->enrollments_count ?? 0),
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
