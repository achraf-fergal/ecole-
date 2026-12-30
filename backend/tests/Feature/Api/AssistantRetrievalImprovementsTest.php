<?php

namespace Tests\Feature\Api;

use App\Contracts\AssistantModel;
use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression tests for the retrieval ordering / phrase-list unification
 * fixes: course-vs-FAQ arbitration, Latin accent folding, schedule
 * phrasing coverage, follow-up recent context, and Darija catalogue
 * requests. All run with the provider disabled on purpose: these paths
 * must be answered deterministically from published data.
 */
class AssistantRetrievalImprovementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.assistant.provider', 'disabled');

        app()->instance(AssistantModel::class, new class implements AssistantModel
        {
            public function generate(string $prompt): array
            {
                throw new \RuntimeException('The model must not be called when the provider is disabled.');
            }
        });
    }

    public function test_course_match_wins_over_generic_faq_when_course_retrieval_is_stronger(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);

        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'Do you offer online courses?',
            'answer' => 'Yes, selected courses are available online.',
            'keywords' => ['online', 'remote'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $course = $this->publishedCourse($center, [
            'title' => 'Human Resources Management',
            'slug' => 'human-resources-management',
            'short_description' => 'A professional course about hiring and people management.',
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Do you offer a human resources course please?',
            'locale' => 'en',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.id', $course->id);
        self::assertStringContainsString('Human Resources Management', $response->json('data.answer'));
    }

    public function test_french_accented_price_question_matches_english_course(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);

        $course = $this->publishedCourse($center, [
            'title' => 'General English A1',
            'slug' => 'general-english-a1',
            'short_description' => 'A beginner English course.',
            'price' => '1200.00',
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => "Quels sont les tarifs pour le cours d'anglais général ?",
            'locale' => 'fr',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.id', $course->id);
        self::assertStringContainsString('1200.00 MAD', $response->json('data.answer'));
    }

    public function test_next_group_starting_question_answers_from_the_schedule(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);

        $course = $this->publishedCourse($center, [
            'title' => 'General English A1',
            'slug' => 'general-english-a1',
            'short_description' => 'A beginner English course.',
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'When is the next English A1 group starting?',
            'locale' => 'en',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.id', $course->id);
        self::assertStringContainsString('No currently published open-group schedule', $response->json('data.answer'));
    }

    public function test_followup_when_does_it_start_uses_the_recent_course_context(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);

        $course = $this->publishedCourse($center, [
            'title' => 'General English A1',
            'slug' => 'general-english-a1',
            'short_description' => 'A beginner English course.',
        ]);

        $first = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Tell me about the General English A1 course.',
            'locale' => 'en',
        ])->assertOk();

        $cookie = $this->assistantConversationCookie($first, $first->json('data.conversation_id'));

        $second = $this->postJsonWithAssistantCookie($cookie, "/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'And when does it start?',
            'locale' => 'en',
            'conversation_id' => $first->json('data.conversation_id'),
        ])->assertOk();

        $second->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.id', $course->id);
    }

    public function test_darija_catalogue_question_lists_published_courses(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);

        $course = $this->publishedCourse($center, [
            'title' => 'General English A1',
            'slug' => 'general-english-a1',
            'short_description' => 'A beginner English course.',
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'شنو هي الدورات لي كاينة؟',
            'locale' => 'ar',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.id', $course->id);
    }

    private function publishedCourse(Center $center, array $attributes): Course
    {
        $language = Language::factory()->for($center)->create(['name' => 'English']);
        $level = Level::factory()->for($center)->create(['name' => 'A1 Beginner']);

        return Course::factory()->create(array_merge([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => 'en',
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => '1000.00',
            'currency' => 'MAD',
        ], $attributes));
    }

    private function assistantConversationCookie($response, string $conversationId)
    {
        $cookieName = 'ecole_assistant_'.$conversationId;

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $cookieName) {
                return $cookie;
            }
        }

        $this->fail('Assistant conversation cookie was not set.');
    }

    private function postJsonWithAssistantCookie($cookie, string $uri, array $payload)
    {
        return $this->call(
            'POST',
            $uri,
            [],
            [$cookie->getName() => $cookie->getValue()],
            [],
            [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode($payload)
        );
    }
}
