<?php

namespace Tests\Feature\Api;

use App\Models\Center;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseOutcome;
use App\Models\Language;
use App\Models\Level;
use App\Services\Assistant\AssistantCourseTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The typed course tools are the agent's only database access: every
 * tool must stay inside the injected center, see published data only,
 * and return bounded results. These tests pin that security contract
 * before the agent (which consumes the tools) is enabled.
 */
class AssistantCourseToolsTest extends TestCase
{
    use RefreshDatabase;

    private Center $center;

    private Course $english;

    private Course $spanish;

    protected function setUp(): void
    {
        parent::setUp();

        $this->center = Center::factory()->create([
            'default_locale' => 'en',
            'phone' => '+212600000000',
            'email' => 'hello@example-center.ma',
        ]);

        $this->english = $this->publishedCourse([
            'title' => 'General English A1',
            'slug' => 'general-english-a1',
            'short_description' => 'A beginner English course.',
            'description' => 'A complete beginner English course with speaking practice.',
            'price' => '1200.00',
            'language_name' => 'English',
        ]);

        $this->spanish = $this->publishedCourse([
            'title' => 'Spanish A2',
            'slug' => 'spanish-a2',
            'short_description' => 'An intermediate Spanish course.',
            'description' => 'Spanish for continuing learners.',
            'price' => '1500.00',
            'language_name' => 'Spanish',
            'level_name' => 'A2 Intermediate',
        ]);

        $this->publishedCourse([
            'title' => 'Draft French Course',
            'slug' => 'draft-french-course',
            'short_description' => 'Not yet published.',
            'published' => false,
        ]);
    }

    public function test_find_returns_only_matching_published_courses_of_this_center(): void
    {
        $tools = $this->tools();

        $results = $tools->findPublishedCourses($this->center, 'English A1 beginner course', 'en');

        self::assertCount(1, $results);
        self::assertSame($this->english->id, $results[0]['course_id']);
        self::assertSame('general-english-a1', $results[0]['slug']);
    }

    public function test_find_ignores_intent_words_and_unpublished_courses(): void
    {
        $tools = $this->tools();

        $results = $tools->findPublishedCourses($this->center, 'What is the price of the French course?', 'en');

        // The draft French course must never surface, and intent words
        // ("price", "course") must not be required topic tokens.
        self::assertSame([], $results);

        $spanish = $tools->findPublishedCourses($this->center, 'price Spanish course', 'en');
        self::assertCount(1, $spanish);
        self::assertSame($this->spanish->id, $spanish[0]['course_id']);
    }

    public function test_details_include_published_modules_and_localized_outcomes_only(): void
    {
        CourseModule::query()->create([
            'center_id' => $this->center->id,
            'course_id' => $this->english->id,
            'title' => 'Speaking basics',
            'description' => 'Everyday conversation.',
            'sort_order' => 1,
            'status' => CourseModule::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        CourseModule::query()->create([
            'center_id' => $this->center->id,
            'course_id' => $this->english->id,
            'title' => 'Hidden draft module',
            'description' => 'Must not leak.',
            'sort_order' => 2,
            'status' => CourseModule::STATUS_DRAFT,
            'published_at' => null,
        ]);

        CourseOutcome::query()->create([
            'center_id' => $this->center->id,
            'course_id' => $this->english->id,
            'locale' => 'en',
            'content' => 'Introduce yourself confidently.',
            'sort_order' => 1,
            'is_highlight' => true,
            'status' => 'published',
            'published_at' => now(),
        ]);

        $details = $this->tools()->getCourseDetails($this->center, 'general-english-a1', 'en');

        self::assertNotNull($details);
        self::assertSame('General English A1', $details['title']);
        self::assertSame('Speaking basics', $details['modules'][0]['title']);
        self::assertCount(1, $details['modules']);
        self::assertSame(['Introduce yourself confidently.'], $details['outcomes']);
    }

    public function test_price_tool_uses_the_public_pricing_resolver(): void
    {
        $price = $this->tools()->getCoursePrice($this->center, 'general-english-a1', 'en');

        self::assertNotNull($price);
        self::assertSame(Course::PRICING_FIXED, $price['pricing']['mode']);
        self::assertEquals(1200.0, (float) $price['pricing']['amount']);
        self::assertSame('MAD', $price['pricing']['currency']);
    }

    public function test_schedules_tool_distinguishes_missing_course_from_no_open_groups(): void
    {
        $tools = $this->tools();

        $schedules = $tools->getOpenSchedules($this->center, 'general-english-a1', 'en');

        self::assertNotNull($schedules);
        self::assertSame([], $schedules['open_groups']);

        self::assertNull($tools->getOpenSchedules($this->center, 'no-such-course', 'en'));
    }

    public function test_course_references_never_cross_center_or_publication_boundaries(): void
    {
        $otherCenter = Center::factory()->create(['default_locale' => 'en']);
        $foreign = $this->publishedCourse([
            'title' => 'Foreign English Course',
            'slug' => 'foreign-english-course',
            'short_description' => 'Belongs to another center.',
        ], $otherCenter);

        $tools = $this->tools();

        self::assertNull($tools->resolveCourseReference($this->center, 'foreign-english-course', 'en'));
        self::assertNull($tools->resolveCourseReference($this->center, 'draft-french-course', 'en'));
        self::assertSame($foreign->id, $tools->resolveCourseReference($otherCenter, 'foreign-english-course', 'en')->id);
    }

    public function test_ambiguous_title_reference_resolves_to_null_instead_of_guessing(): void
    {
        $this->publishedCourse([
            'title' => 'English Conversation Club',
            'slug' => 'english-conversation-club',
            'short_description' => 'Speaking practice group.',
        ]);

        $this->publishedCourse([
            'title' => 'English Exam Preparation',
            'slug' => 'english-exam-preparation',
            'short_description' => 'IELTS-oriented training.',
        ]);

        // "english" alone ties both new courses (and General English)
        // — the tool must refuse rather than pick one arbitrarily.
        self::assertNull($this->tools()->resolveCourseReference($this->center, 'english', 'en'));
        self::assertSame(
            'english-conversation-club',
            $this->tools()->resolveCourseReference($this->center, 'English Conversation Club', 'en')?->slug
        );
    }

    public function test_contact_tool_returns_public_center_contact(): void
    {
        $contact = $this->tools()->getCenterContact($this->center);

        self::assertSame('+212600000000', $contact['phone']);
        self::assertSame('hello@example-center.ma', $contact['email']);
    }

    public function test_dispatch_validates_tools_and_arguments(): void
    {
        $tools = $this->tools();

        $unknown = $tools->call('run_raw_sql', $this->center, ['query' => 'select 1'], 'en');
        self::assertFalse($unknown['ok']);
        self::assertSame('unknown_tool', $unknown['error']);

        $invalid = $tools->call(AssistantCourseTools::TOOL_COURSE_PRICE, $this->center, [], 'en');
        self::assertFalse($invalid['ok']);
        self::assertSame('invalid_arguments', $invalid['error']);

        $ok = $tools->call(
            AssistantCourseTools::TOOL_COURSE_PRICE,
            $this->center,
            ['course' => 'general-english-a1'],
            'en'
        );
        self::assertTrue($ok['ok']);
        self::assertSame('general-english-a1', $ok['result']['slug']);
    }

    public function test_tool_schemas_match_the_dispatchable_tool_names(): void
    {
        $schemaNames = array_column(AssistantCourseTools::toolSchemas(), 'name');

        self::assertSame(AssistantCourseTools::toolNames(), $schemaNames);
        // No handoff tool by design: handoff stays deterministic.
        self::assertNotContains('request_human_handoff', $schemaNames);
    }

    private function tools(): AssistantCourseTools
    {
        return $this->app->make(AssistantCourseTools::class);
    }

    private function publishedCourse(array $attributes, ?Center $center = null): Course
    {
        $center ??= $this->center;
        $published = $attributes['published'] ?? true;
        unset($attributes['published']);
        $languageName = $attributes['language_name'] ?? 'English';
        unset($attributes['language_name']);

        // Language codes are unique per center and the factory always
        // defaults to 'en', so derive a stable code from the name and
        // reuse the language when the center already has it.
        $languageCodes = ['english' => 'en', 'spanish' => 'es', 'french' => 'fr', 'german' => 'de', 'arabic' => 'ar'];
        $languageCode = $languageCodes[strtolower($languageName)] ?? \Illuminate\Support\Str::slug($languageName);

        $language = Language::query()
            ->where('center_id', $center->id)
            ->where('code', $languageCode)
            ->first()
            ?? Language::factory()->for($center)->create([
                'name' => $languageName,
                'code' => $languageCode,
                'native_name' => $languageName,
            ]);

        $levelName = $attributes['level_name'] ?? 'A1 Beginner';
        unset($attributes['level_name']);
        $level = Level::factory()->for($center)->create(['name' => $levelName]);

        $course = Course::factory()->create(array_merge([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => 'en',
            'status' => $published ? 'published' : 'draft',
            'published_at' => $published ? now() : null,
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => '1000.00',
            'currency' => 'MAD',
            'title' => 'Untitled course',
            'slug' => 'untitled-course',
            'short_description' => null,
            'description' => null,
        ], $attributes));

        // Title/description live on the translation (the public course
        // page reads localized content); source-locale courses also
        // carry them on the course row. Set both so resolution works
        // regardless of the requested locale.
        $course->forceFill([
            'title' => $attributes['title'] ?? 'Untitled course',
            'short_description' => $attributes['short_description'] ?? null,
            'description' => $attributes['description'] ?? null,
        ])->save();

        return $course;
    }
}
