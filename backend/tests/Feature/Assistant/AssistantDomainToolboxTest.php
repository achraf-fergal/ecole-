<?php

namespace Tests\Feature\Assistant;

use App\Contracts\AgenticAssistantModel;
use App\Contracts\AssistantModel;
use App\Models\AssistantConversation;
use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use App\Services\Assistant\AssistantDomainToolbox;
use App\Services\Assistant\AssistantEngine;
use App\Services\Assistant\QdrantHybridKnowledgeRetriever;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AssistantDomainToolboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_course_tools_only_return_published_courses_owned_by_the_trusted_center(): void
    {
        $center = Center::factory()->create(['phone' => '+212600000000']);
        $foreignCenter = Center::factory()->create();
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $course = Course::factory()->forCenter($center)->withLanguage($language)->withLevel($level)->published()->create([
            'title' => 'Beginner English', 'slug' => 'beginner-english', 'price' => 1200, 'pricing_mode' => Course::PRICING_FIXED,
        ]);
        Course::factory()->forCenter($foreignCenter)->published()->create([
            'title' => 'Beginner English Foreign', 'slug' => 'beginner-english',
        ]);
        Course::factory()->forCenter($center)->withLanguage($language)->withLevel($level)->create(['title' => 'Hidden draft', 'slug' => 'hidden-draft']);
        $tools = app(AssistantDomainToolbox::class);

        $found = $tools->execute($center, 'find_published_courses', ['query' => 'Beginner English', 'locale' => 'en']);
        $details = $tools->execute($center, 'get_course_details', ['slug' => $course->slug, 'locale' => 'en']);
        $price = $tools->execute($center, 'get_course_price', ['slug' => $course->slug]);
        $schedules = $tools->execute($center, 'get_open_schedules', ['slug' => $course->slug]);

        $this->assertCount(1, $found['courses']);
        $this->assertSame('beginner-english', $found['courses'][0]['slug']);
        $this->assertSame('Beginner English', $details['course']['title']);
        $this->assertSame(Course::PRICING_FIXED, $price['price']['mode']);
        $this->assertSame([], $schedules['groups']);
    }

    public function test_public_knowledge_and_center_contact_are_scoped_and_handoff_is_a_signal(): void
    {
        $center = Center::factory()->create(['name' => 'Current Center', 'email' => 'hello@example.test']);
        $foreign = Center::factory()->create();
        CenterFaq::query()->create([
            'center_id' => $center->id, 'locale' => 'en', 'question' => 'How do I register?',
            'answer' => 'Send the public registration request.', 'status' => CenterFaq::STATUS_PUBLISHED, 'published_at' => now(),
        ]);
        CenterFaq::query()->create([
            'center_id' => $foreign->id, 'locale' => 'en', 'question' => 'How do I register?',
            'answer' => 'Foreign center secret answer.', 'status' => CenterFaq::STATUS_PUBLISHED, 'published_at' => now(),
        ]);
        $tools = app(AssistantDomainToolbox::class);

        $knowledge = $tools->execute($center, 'search_center_knowledge', ['query' => 'How do I register?', 'locale' => 'en']);
        $contact = $tools->execute($center, 'get_center_contact', []);
        $handoff = $tools->execute($center, 'request_human_handoff', ['reason' => 'Visitor requested staff.']);
        $invalid = $tools->execute($center, 'get_center_contact', ['center_id' => $foreign->id]);

        $this->assertSame('Send the public registration request.', $knowledge['faqs'][0]['answer']);
        $this->assertStringNotContainsString('Foreign center secret', json_encode($knowledge));
        $this->assertSame('hello@example.test', $contact['contact']['email']);
        $this->assertTrue($handoff['handoff_required']);
        $this->assertFalse($invalid['ok']);
    }

    public function test_agent_can_answer_general_education_without_center_facts_and_signal_handoff(): void
    {
        config()->set('services.assistant.provider', 'gemini');
        $center = Center::factory()->create(['name' => 'Current Center']);
        $model = new class implements AgenticAssistantModel
        {
            public bool $handoff = false;

            public function generate(string $prompt): array
            {
                return ['answer' => 'A1 is beginner level; A2 builds on it.', 'answered' => true];
            }

            public function generateWithTools(string $prompt, Center $center, array $tools, callable $executeTool, ?int $conversationId = null): array
            {
                return [
                    'answer' => 'A1 is beginner level; A2 builds on it.',
                    'answered' => true,
                    'sources' => [],
                    'handoff_required' => $this->handoff,
                ];
            }
        };
        $this->instance(AssistantModel::class, $model);

        $answer = app(AssistantEngine::class)->answer($center, 'What is the difference between A1 and A2?', 'en');
        $this->assertSame('A1 is beginner level; A2 builds on it.', $answer['answer']);

        $model->handoff = true;
        $handoff = app(AssistantEngine::class)->answer($center, 'Please help me', 'en');
        $this->assertSame(AssistantConversation::STATUS_HUMAN_HANDOFF, $handoff['status']);
    }

    public function test_dense_retrieval_is_center_filtered_and_revalidated_against_mysql(): void
    {
        Queue::fake();
        config()->set('services.gemini.api_key', 'test-key');
        config()->set('services.qdrant.url', 'http://qdrant.test');
        config()->set('services.qdrant.api_key', 'qdrant-test-key');

        $center = Center::factory()->create();
        $foreign = Center::factory()->create();
        $faq = CenterFaq::query()->create([
            'center_id' => $center->id, 'locale' => 'en', 'question' => 'How do I register?',
            'answer' => 'Use the public registration form.', 'status' => CenterFaq::STATUS_PUBLISHED, 'published_at' => now(),
        ]);
        $foreignFaq = CenterFaq::query()->create([
            'center_id' => $foreign->id, 'locale' => 'en', 'question' => 'Foreign registration',
            'answer' => 'Do not expose this answer.', 'status' => CenterFaq::STATUS_PUBLISHED, 'published_at' => now(),
        ]);

        Http::fake(static function (Request $request) use ($faq, $foreignFaq) {
            if (str_contains($request->url(), ':embedContent')) {
                return Http::response(['embedding' => ['values' => [0.1, 0.2, 0.3]]], 200);
            }
            if (str_contains($request->url(), '/points/query')) {
                return Http::response(['result' => ['points' => [
                    ['payload' => ['source_id' => $faq->id]],
                    ['payload' => ['source_id' => $foreignFaq->id]],
                ]]], 200);
            }

            return Http::response([], 404);
        });

        $results = app(QdrantHybridKnowledgeRetriever::class)
            ->search($center, 'How do I register?', 'en');

        $this->assertCount(1, $results);
        $this->assertSame((int) $faq->id, $results[0]['id']);
        $this->assertSame('Use the public registration form.', $results[0]['answer']);
    }
}
