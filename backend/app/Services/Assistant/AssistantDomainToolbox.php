<?php

namespace App\Services\Assistant;

use App\Models\Center;
use App\Models\Course;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Public, read-only domain tools available to the assistant agent.
 * The center is supplied by trusted Laravel request/conversation context and is
 * never accepted from model-generated arguments.
 */
class AssistantDomainToolbox
{
    public function __construct(
        private PublicCoursePricingResolver $pricing,
        private PublicCourseAvailabilityService $availability,
        private AssistantKnowledgeResolver $knowledge,
        private QdrantHybridKnowledgeRetriever $hybridKnowledge,
    ) {}

    /** @return array<string, array{description:string,parameters:array<string,mixed>}> */
    public function definitions(): array
    {
        $string = static fn (string $description, int $max = 200): array => [
            'type' => 'STRING', 'description' => $description, 'maxLength' => $max,
        ];

        return [
            'find_published_courses' => [
                'description' => 'Find public published courses for the current center.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'query' => $string('Optional course name, language, or level query.', 160),
                    'locale' => $string('Requested content locale, such as en, fr, or ar.', 35),
                ]],
            ],
            'get_course_details' => [
                'description' => 'Get public details for one published course by slug.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'slug' => $string('Published course slug.', 160),
                    'locale' => $string('Requested content locale.', 35),
                ], 'required' => ['slug']],
            ],
            'get_course_price' => [
                'description' => 'Get authoritative current public pricing for a published course.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['slug' => $string('Published course slug.', 160)], 'required' => ['slug']],
            ],
            'get_open_schedules' => [
                'description' => 'Get currently open cohorts and published schedules for a published course.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['slug' => $string('Published course slug.', 160)], 'required' => ['slug']],
            ],
            'get_center_contact' => [
                'description' => 'Get the current center public contact details.',
                'parameters' => ['type' => 'OBJECT', 'properties' => []],
            ],
            'search_center_knowledge' => [
                'description' => 'Search published public FAQs and course information for the current center.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'query' => $string('Visitor question to search.', 1500),
                    'locale' => $string('Requested response locale.', 35),
                ], 'required' => ['query', 'locale']],
            ],
            'request_human_handoff' => [
                'description' => 'Signal that the visitor should be transferred to the center team.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'reason' => $string('Short, non-sensitive reason for the handoff.', 240),
                ]],
            ],
        ];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    public function execute(Center $center, string $name, array $arguments): array
    {
        if (! $center->isActive()) {
            return ['ok' => false, 'error' => 'Center is not active.'];
        }

        if (! isset($this->definitions()[$name])) {
            return ['ok' => false, 'error' => 'Unknown assistant tool.'];
        }

        try {
            $validated = $this->validateArguments($name, $arguments);
        } catch (ValidationException) {
            return ['ok' => false, 'error' => 'Tool arguments were invalid.'];
        }

        return match ($name) {
            'find_published_courses' => $this->findCourses($center, $validated),
            'get_course_details' => $this->courseDetails($center, $validated),
            'get_course_price' => $this->coursePrice($center, $validated),
            'get_open_schedules' => $this->courseSchedules($center, $validated),
            'get_center_contact' => ['ok' => true, 'contact' => array_filter([
                'name' => $center->name,
                'phone' => $center->phone,
                'email' => $center->email,
            ], static fn ($value): bool => filled($value))],
            'search_center_knowledge' => $this->searchKnowledge($center, $validated),
            'request_human_handoff' => ['ok' => true, 'handoff_required' => true, 'reason' => $validated['reason'] ?? null],
        };
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function validateArguments(string $name, array $arguments): array
    {
        $rules = match ($name) {
            'find_published_courses' => ['query' => ['sometimes', 'string', 'max:160'], 'locale' => ['sometimes', 'string', 'max:35']],
            'get_course_details' => ['slug' => ['required', 'string', 'max:160'], 'locale' => ['sometimes', 'string', 'max:35']],
            'get_course_price', 'get_open_schedules' => ['slug' => ['required', 'string', 'max:160']],
            'get_center_contact' => [],
            'search_center_knowledge' => ['query' => ['required', 'string', 'min:2', 'max:1500'], 'locale' => ['required', 'string', 'max:35']],
            'request_human_handoff' => ['reason' => ['sometimes', 'string', 'max:240']],
        };

        // Reject extra keys so a model cannot smuggle tenant IDs or private filters.
        if (array_diff(array_keys($arguments), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['arguments' => 'Unexpected tool argument.']);
        }

        return Validator::make($arguments, $rules)->validate();
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function findCourses(Center $center, array $arguments): array
    {
        $locale = $arguments['locale'] ?? $center->default_locale;
        $queryText = trim((string) ($arguments['query'] ?? ''));
        $query = Course::query()
            ->forCenter((int) $center->id)
            ->published()
            ->whereHas('language', static fn ($builder) => $builder->where('is_active', true))
            ->whereHas('level', static fn ($builder) => $builder->where('is_active', true))
            ->with(['language:id,center_id,code,name,native_name', 'level:id,center_id,code,name',
                'translations' => static fn ($builder) => $builder->published()->whereIn('locale', array_unique([$locale, explode('-', $locale)[0]]))])
            ->orderBy('sort_order')->limit(100);

        if ($queryText !== '') {
            $query->where(function ($builder) use ($queryText): void {
                $builder->where('slug', 'like', '%'.$queryText.'%')
                    ->orWhere('title', 'like', '%'.$queryText.'%')
                    ->orWhereHas('translations', static fn ($translation) => $translation->published()
                        ->where(function ($content) use ($queryText): void {
                            $content->where('title', 'like', '%'.$queryText.'%')
                                ->orWhere('short_description', 'like', '%'.$queryText.'%');
                        }));
            });
        }

        return ['ok' => true, 'courses' => $query->get()->take(20)->map(fn (Course $course): array => [
            'slug' => $course->slug,
            'title' => $this->localizedCourseField($course, $locale, 'title'),
            'language' => $course->language?->name,
            'level' => $course->level?->name,
            'study_format' => $course->study_format,
        ])->values()->all()];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function courseDetails(Center $center, array $arguments): array
    {
        $course = $this->publishedCourse($center, $arguments['slug']);
        if (! $course) {
            return ['ok' => false, 'error' => 'Published course not found.'];
        }

        $locale = $arguments['locale'] ?? $center->default_locale;

        return ['ok' => true, 'course' => [
            'slug' => $course->slug,
            'title' => $this->localizedCourseField($course, $locale, 'title'),
            'description' => $this->localizedCourseField($course, $locale, 'short_description'),
            'language' => $course->language?->name,
            'level' => $course->level?->name,
            'study_format' => $course->study_format,
            'duration_hours' => $course->duration_hours,
            'price' => $this->pricing->resolve($course),
            'open_groups' => $this->availability->groups($center, $course),
        ]];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function coursePrice(Center $center, array $arguments): array
    {
        $course = $this->publishedCourse($center, $arguments['slug']);

        return $course
            ? ['ok' => true, 'slug' => $course->slug, 'price' => $this->pricing->resolve($course)]
            : ['ok' => false, 'error' => 'Published course not found.'];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function courseSchedules(Center $center, array $arguments): array
    {
        $course = $this->publishedCourse($center, $arguments['slug']);

        return $course
            ? ['ok' => true, 'slug' => $course->slug, 'groups' => $this->availability->groups($center, $course)]
            : ['ok' => false, 'error' => 'Published course not found.'];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function searchKnowledge(Center $center, array $arguments): array
    {
        $context = $this->knowledge->resolve($center, $arguments['query'], $arguments['locale']);
        $faqRows = $this->hybridKnowledge->search($center, $arguments['query'], $arguments['locale'], 6);

        return ['ok' => true, 'faqs' => $faqRows, 'courses' => $context['courses'], 'sources' => collect($faqRows)
            ->map(static fn (array $faq): array => ['type' => 'faq', 'id' => $faq['id'], 'label' => $faq['question']])
            ->merge(collect($context['courses'])->map(static fn (array $course): array => [
                'type' => 'course', 'id' => $course['id'], 'label' => $course['title'], 'slug' => $course['slug'],
            ]))->values()->all()];
    }

    private function publishedCourse(Center $center, string $slug): ?Course
    {
        return Course::query()->forCenter((int) $center->id)->published()->where('slug', $slug)
            ->whereHas('language', static fn ($builder) => $builder->where('is_active', true))
            ->whereHas('level', static fn ($builder) => $builder->where('is_active', true))
            ->with(['language:id,center_id,code,name,native_name', 'level:id,center_id,code,name',
                'translations' => static fn ($builder) => $builder->published()])->first();
    }

    private function localizedCourseField(Course $course, string $locale, string $field): ?string
    {
        $translation = $course->translations->first(static fn ($item): bool => strcasecmp($item->locale, $locale) === 0)
            ?? $course->translations->first(static fn ($item): bool => strcasecmp($item->locale, explode('-', $locale)[0]) === 0);

        return $translation?->{$field} ?: $course->{$field};
    }
}
