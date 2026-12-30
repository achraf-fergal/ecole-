<?php

namespace App\Services\Assistant;

use App\Models\Center;
use App\Models\Course;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Narrow, typed tools over this center's published data — the only
 * database access the (future) bounded agent gets. Design rules,
 * following the measured best pattern for database-backed assistants:
 *
 * - The center is injected server-side on every call and can never come
 *   from model arguments, so one center's assistant cannot read another
 *   center's data (tenant isolation lives in code, not in the prompt).
 * - Only published courses with active language/level are visible, the
 *   same visibility rules as the public course pages.
 * - Live facts (price, open groups) come straight from the existing
 *   pricing/availability services; the model never computes them.
 * - Every result is capped (limit arguments are clamped, text is
 *   truncated) so a tool response stays small and bounded.
 * - There is deliberately NO handoff tool: explicit handoff requests
 *   are intercepted deterministically by the controller before the
 *   engine runs, and model-initiated handoffs would need a visitor
 *   confirmation step that does not exist yet.
 *
 * Not wired into AssistantEngine yet: the bounded agent (next phase,
 * behind ASSISTANT_AGENT_ENABLED=false) is the consumer. The existing
 * deterministic paths are untouched, so this class changes no live
 * behavior until then.
 */
class AssistantCourseTools
{
    public const TOOL_FIND_COURSES = 'find_published_courses';

    public const TOOL_COURSE_DETAILS = 'get_course_details';

    public const TOOL_COURSE_PRICE = 'get_course_price';

    public const TOOL_OPEN_SCHEDULES = 'get_open_schedules';

    public const TOOL_CENTER_CONTACT = 'get_center_contact';

    public const TOOL_CENTER_KNOWLEDGE = 'search_center_knowledge';

    /**
     * @var array<int, string>
     */
    private const TOOL_NAMES = [
        self::TOOL_FIND_COURSES,
        self::TOOL_COURSE_DETAILS,
        self::TOOL_COURSE_PRICE,
        self::TOOL_OPEN_SCHEDULES,
        self::TOOL_CENTER_CONTACT,
        self::TOOL_CENTER_KNOWLEDGE,
    ];

    public function __construct(
        private AssistantKnowledgeResolver $knowledge,
        private PublicCoursePricingResolver $pricing,
        private PublicCourseAvailabilityService $availability,
    ) {
    }

    /**
     * Search this center's published courses by topic words.
     *
     * @return array<int, array{course_id: int, slug: string, title: string, short_description: string, language: string|null, level: string|null, study_format: string|null}>
     */
    public function findPublishedCourses(Center $center, string $query, string $locale, int $limit = 5): array
    {
        $limit = max(1, min(10, $limit));
        $topicTokens = $this->knowledge->topicTokensFor($query);

        if ($topicTokens === []) {
            return [];
        }

        $locales = AssistantKnowledgeResolver::localePreference($locale, $center->default_locale);
        $courses = $this->publishedCourseQuery($center, $locales)->limit(50)->get();

        return $this->rankCourses($courses, $topicTokens, $locales)
            ->take($limit)
            ->map(function (array $row): array {
                $course = $row['course'];
                $content = $row['content'];

                return [
                    'course_id' => (int) $course->id,
                    'slug' => (string) $course->slug,
                    'title' => (string) $content->title,
                    'short_description' => Str::limit(trim((string) ($content->short_description ?? '')), 280),
                    'language' => $course->language?->name,
                    'level' => $course->level?->name,
                    'study_format' => $course->study_format,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Resolve a model-supplied course reference (slug, id, or title
     * words) to a published course of this center. Title-word
     * resolution must produce a unique best match; ambiguous titles
     * return null so the agent asks or searches instead of guessing.
     */
    public function resolveCourseReference(Center $center, string $reference, string $locale): ?Course
    {
        $reference = trim($reference);

        if ($reference === '') {
            return null;
        }

        $locales = AssistantKnowledgeResolver::localePreference($locale, $center->default_locale);

        $bySlug = $this->publishedCourseQuery($center, $locales)
            ->where('slug', $reference)
            ->first();

        if ($bySlug !== null) {
            return $bySlug;
        }

        if (ctype_digit($reference)) {
            return $this->publishedCourseQuery($center, $locales)
                ->where('id', (int) $reference)
                ->first();
        }

        $topicTokens = $this->knowledge->topicTokensFor($reference);

        if ($topicTokens === []) {
            return null;
        }

        $scored = $this->publishedCourseQuery($center, $locales)
            ->limit(50)
            ->get()
            ->map(function (Course $course) use ($topicTokens, $locales): array {
                $content = $this->knowledge->preferredContentFor($course, $locales);

                if ($content === null) {
                    return ['course' => $course, 'score' => 0, 'haystack' => ''];
                }

                $haystack = $content->title.' '.$course->slug.' '.($course->language?->name ?? '');

                return [
                    'course' => $course,
                    'score' => $this->knowledge->scoreAgainst($topicTokens, $haystack),
                    'haystack' => $haystack,
                ];
            })
            ->sortByDesc('score')
            ->values();

        $best = $scored->first();
        $second = $scored->get(1);

        if (
            $best === null
            || (int) $best['score'] <= 0
            || ($second !== null && (int) $second['score'] >= (int) $best['score'])
        ) {
            return null;
        }

        // A partial token overlap is not enough: every topic token of
        // the reference must be present in the winning course, so a
        // slug-like reference for another center's course cannot
        // resolve to a merely similar course here.
        $candidateTokens = array_fill_keys($this->knowledge->tokensFor($best['haystack']), true);

        foreach ($topicTokens as $token) {
            if (! isset($candidateTokens[$token])) {
                return null;
            }
        }

        return $best['course'];
    }

    /**
     * Full published details for one course: localized text, curriculum
     * modules, learning outcomes and the live pricing summary.
     *
     * @return array<string, mixed>|null
     */
    public function getCourseDetails(Center $center, string $courseReference, string $locale): ?array
    {
        $course = $this->resolveCourseReference($center, $courseReference, $locale);

        if ($course === null) {
            return null;
        }

        $locales = AssistantKnowledgeResolver::localePreference($locale, $center->default_locale);
        $content = $this->knowledge->preferredContentFor($course, $locales);

        $description = trim((string) ($content->description ?? ''));

        if ($description === '') {
            $description = trim((string) ($content->short_description ?? ''));
        }

        $modules = $course->modules()
            ->published()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(12)
            ->get(['title', 'description'])
            ->map(fn ($module): array => array_filter([
                'title' => Str::limit(trim((string) $module->title), 200),
                'description' => Str::limit(trim((string) ($module->description ?? '')), 300),
            ], static fn ($value): bool => $value !== ''))
            ->values()
            ->all();

        return array_filter([
            'course_id' => (int) $course->id,
            'slug' => (string) $course->slug,
            'title' => (string) ($content->title ?? $course->slug),
            'description' => Str::limit($description, 800),
            'prerequisites' => Str::limit(trim((string) ($content->prerequisites ?? '')), 300),
            'target_audience' => Str::limit(trim((string) ($content->target_audience ?? '')), 300),
            'language' => $course->language?->name,
            'level' => $course->level?->name,
            'study_format' => $course->study_format,
            'duration_hours' => $course->duration_hours,
            'pricing' => $this->pricing->resolve($course),
            'modules' => $modules,
            'outcomes' => $this->localizedOutcomes($course, $locales),
        ], static fn ($value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * Live pricing for one course, formatted by the same resolver the
     * public course page uses.
     *
     * @return array<string, mixed>|null
     */
    public function getCoursePrice(Center $center, string $courseReference, string $locale): ?array
    {
        $course = $this->resolveCourseReference($center, $courseReference, $locale);

        if ($course === null) {
            return null;
        }

        $locales = AssistantKnowledgeResolver::localePreference($locale, $center->default_locale);
        $content = $this->knowledge->preferredContentFor($course, $locales);

        return [
            'course_id' => (int) $course->id,
            'slug' => (string) $course->slug,
            'title' => (string) ($content->title ?? $course->slug),
            'pricing' => $this->pricing->resolve($course),
        ];
    }

    /**
     * Currently open groups and their published slots for one course.
     * Returns null when the course does not exist for this center, and
     * an empty open_groups list when it exists but has no open group —
     * the agent must be able to tell those two cases apart.
     *
     * @return array<string, mixed>|null
     */
    public function getOpenSchedules(Center $center, string $courseReference, string $locale, int $limit = 3): ?array
    {
        $course = $this->resolveCourseReference($center, $courseReference, $locale);

        if ($course === null) {
            return null;
        }

        $locales = AssistantKnowledgeResolver::localePreference($locale, $center->default_locale);
        $content = $this->knowledge->preferredContentFor($course, $locales);

        return [
            'course_id' => (int) $course->id,
            'slug' => (string) $course->slug,
            'title' => (string) ($content->title ?? $course->slug),
            'open_groups' => array_slice($this->availability->groups($center, $course), 0, max(1, min(5, $limit))),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function getCenterContact(Center $center): array
    {
        return array_filter([
            'name' => $center->name,
            'phone' => $center->phone,
            'email' => $center->email,
            'default_locale' => $center->default_locale,
        ], static fn ($value): bool => is_string($value) && trim($value) !== '');
    }

    /**
     * Search this center's published FAQ knowledge (the deterministic
     * resolver's ranking). Vector retrieval over the same content will
     * slot in behind this method later without changing its contract.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchCenterKnowledge(Center $center, string $query, string $locale): array
    {
        $context = $this->knowledge->resolve($center, $query, $locale);

        return array_slice(array_map(
            static fn (array $faq): array => [
                'id' => (int) $faq['id'],
                'locale' => (string) $faq['locale'],
                'question' => (string) $faq['question'],
                'answer' => Str::limit((string) $faq['answer'], 800),
            ],
            $context['faqs']
        ), 0, 3);
    }

    /**
     * Dispatch a model-requested tool call. Arguments are untrusted:
     * types are validated, limits clamped, and every failure returns a
     * structured error instead of throwing into the agent loop.
     *
     * @param array<string, mixed> $arguments
     * @return array{ok: bool, result: mixed, error: string|null}
     */
    public function call(string $name, Center $center, array $arguments, string $locale): array
    {
        if (! in_array($name, self::TOOL_NAMES, true)) {
            return ['ok' => false, 'result' => null, 'error' => 'unknown_tool'];
        }

        try {
            $result = match ($name) {
                self::TOOL_FIND_COURSES => $this->findPublishedCourses(
                    $center,
                    $this->stringArgument($arguments, 'query'),
                    $locale,
                    $this->intArgument($arguments, 'limit', 5)
                ),
                self::TOOL_COURSE_DETAILS => $this->getCourseDetails(
                    $center,
                    $this->stringArgument($arguments, 'course'),
                    $locale
                ),
                self::TOOL_COURSE_PRICE => $this->getCoursePrice(
                    $center,
                    $this->stringArgument($arguments, 'course'),
                    $locale
                ),
                self::TOOL_OPEN_SCHEDULES => $this->getOpenSchedules(
                    $center,
                    $this->stringArgument($arguments, 'course'),
                    $locale,
                    $this->intArgument($arguments, 'limit', 3)
                ),
                self::TOOL_CENTER_CONTACT => $this->getCenterContact($center),
                self::TOOL_CENTER_KNOWLEDGE => $this->searchCenterKnowledge(
                    $center,
                    $this->stringArgument($arguments, 'query'),
                    $locale
                ),
                default => null,
            };

            return ['ok' => true, 'result' => $result, 'error' => null];
        } catch (InvalidArgumentException) {
            return ['ok' => false, 'result' => null, 'error' => 'invalid_arguments'];
        } catch (Throwable $exception) {
            Log::warning('Assistant tool call failed.', [
                'tool' => $name,
                'center_id' => $center->id,
                'exception' => $exception::class,
            ]);

            return ['ok' => false, 'result' => null, 'error' => 'tool_error'];
        }
    }

    /**
     * @return array<int, string>
     */
    public static function toolNames(): array
    {
        return self::TOOL_NAMES;
    }

    /**
     * Function declarations for models with native tool calling
     * (Gemini `tools: [{function_declarations: [...]}]`). Kept next to
     * the implementations so schema and behavior cannot drift apart.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function toolSchemas(): array
    {
        $courseReference = [
            'type' => 'STRING',
            'description' => 'Course slug, id, or exact title as returned by find_published_courses.',
        ];

        return [
            [
                'name' => self::TOOL_FIND_COURSES,
                'description' => 'Search this center\'s published courses by topic words such as a language, subject or level. Call this first when you need a course you have not identified yet.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'query' => ['type' => 'STRING', 'description' => 'Topic words, e.g. "English A1 beginner" or "human resources".'],
                        'limit' => ['type' => 'INTEGER', 'description' => 'Maximum number of courses to return (1-10).'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => self::TOOL_COURSE_DETAILS,
                'description' => 'Get the published description, curriculum modules, learning outcomes and pricing summary of one published course.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => ['course' => $courseReference],
                    'required' => ['course'],
                ],
            ],
            [
                'name' => self::TOOL_COURSE_PRICE,
                'description' => 'Get the current published price of one course. Use this for any price question; never estimate a price.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => ['course' => $courseReference],
                    'required' => ['course'],
                ],
            ],
            [
                'name' => self::TOOL_OPEN_SCHEDULES,
                'description' => 'Get the currently open groups and published class times of one course. An empty open_groups list means no group is currently open for enrollment.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'course' => $courseReference,
                        'limit' => ['type' => 'INTEGER', 'description' => 'Maximum number of groups to return (1-5).'],
                    ],
                    'required' => ['course'],
                ],
            ],
            [
                'name' => self::TOOL_CENTER_CONTACT,
                'description' => 'Get this center\'s public contact details (phone, email).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => new \stdClass(),
                ],
            ],
            [
                'name' => self::TOOL_CENTER_KNOWLEDGE,
                'description' => 'Search this center\'s published FAQ answers (registration, certificates, policies, location...).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'query' => ['type' => 'STRING', 'description' => 'The topic to search the center FAQ for.'],
                    ],
                    'required' => ['query'],
                ],
            ],
        ];
    }

    /**
     * @param array<int, string> $locales
     */
    private function publishedCourseQuery(Center $center, array $locales): Builder
    {
        return Course::query()
            ->where('center_id', $center->id)
            ->published()
            ->whereHas('language', fn (Builder $query): Builder => $query->where('is_active', true))
            ->whereHas('level', fn (Builder $query): Builder => $query->where('is_active', true))
            ->with([
                'language:id,center_id,code,name,native_name',
                'level:id,center_id,code,name',
                // NOTE: eager-load constraint closures receive the
                // Relation instance, not an Eloquent Builder — typing
                // this parameter as Builder throws a TypeError.
                'translations' => fn ($query) => $query
                    ->published()
                    ->whereIn('locale', $locales)
                    ->orderBy('locale'),
            ])
            ->orderBy('sort_order')
            ->orderByDesc('published_at');
    }

    /**
     * Rank courses with the resolver's scoring plus its relevance-gap
     * rule (drop anything scoring at most half of the best match).
     *
     * @param Collection<int, Course> $courses
     * @param array<int, string> $topicTokens
     * @param array<int, string> $locales
     * @return Collection<int, array{course: Course, content: mixed, score: int}>
     */
    private function rankCourses(Collection $courses, array $topicTokens, array $locales): Collection
    {
        $ranked = $courses->map(function (Course $course) use ($topicTokens, $locales): array {
            $content = $this->knowledge->preferredContentFor($course, $locales);

            if ($content === null) {
                return ['course' => $course, 'content' => null, 'score' => 0];
            }

            $haystack = implode(' ', [
                $content->title,
                $content->short_description,
                $content->description,
                $course->language?->name,
                $course->language?->native_name,
                $course->level?->name,
                $course->slug,
            ]);

            return [
                'course' => $course,
                'content' => $content,
                'score' => $this->knowledge->scoreAgainst($topicTokens, $haystack),
            ];
        })
            ->filter(fn (array $row): bool => $row['content'] !== null && $row['score'] > 0)
            ->sortByDesc('score')
            ->values();

        $topScore = (int) ($ranked->first()['score'] ?? 0);

        if ($topScore <= 0) {
            return $ranked;
        }

        return $ranked
            ->filter(fn (array $row): bool => (int) $row['score'] * 2 > $topScore)
            ->values();
    }

    /**
     * @param array<int, string> $locales
     * @return array<int, string>
     */
    private function localizedOutcomes(Course $course, array $locales): array
    {
        $outcomes = $course->outcomes()
            ->published()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(24)
            ->get(['locale', 'content']);

        foreach ($locales as $locale) {
            $matching = $outcomes->filter(
                fn ($outcome): bool => strcasecmp((string) $outcome->locale, $locale) === 0
                    || strcasecmp(Str::before((string) $outcome->locale, '-'), Str::before($locale, '-')) === 0
            );

            if ($matching->isNotEmpty()) {
                return $matching
                    ->take(12)
                    ->map(fn ($outcome): string => Str::limit(trim((string) $outcome->content), 200))
                    ->filter(fn (string $content): bool => $content !== '')
                    ->values()
                    ->all();
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function stringArgument(array $arguments, string $key): string
    {
        $value = $arguments[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Tool argument [{$key}] must be a non-empty string.");
        }

        return trim($value);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function intArgument(array $arguments, string $key, int $default): int
    {
        $value = $arguments[$key] ?? null;

        if ($value === null || $value === '') {
            return $default;
        }

        if (! is_int($value) && ! (is_string($value) && ctype_digit(ltrim($value, '-')))) {
            throw new InvalidArgumentException("Tool argument [{$key}] must be an integer.");
        }

        return (int) $value;
    }
}
