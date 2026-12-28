<?php

namespace Tests\Feature\Api;

use App\Contracts\AssistantModel;
use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use App\Models\AssistantMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicAssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_faq_endpoint_returns_only_published_faqs_for_the_requested_center_and_locale(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);
        $otherCenter = Center::factory()->create();

        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'What is the registration process?',
            'answer' => 'Submit the registration request and wait for the center team.',
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'fr',
            'question' => 'Comment s’inscrire ?',
            'answer' => 'Contactez le centre.',
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'Draft FAQ',
            'answer' => 'This must remain private.',
            'status' => CenterFaq::STATUS_DRAFT,
            'published_at' => null,
        ]);

        CenterFaq::query()->create([
            'center_id' => $otherCenter->id,
            'locale' => 'en',
            'question' => 'Foreign center FAQ',
            'answer' => 'This must not leak.',
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $response = $this->getJson("/api/public/centers/{$center->slug}/faqs?locale=en");
        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.question', 'What is the registration process?')
            ->assertJsonPath('data.0.locale', 'en');

        $this->assertStringNotContainsString('Foreign center FAQ', $response->getContent());
        $this->assertStringNotContainsString('Draft FAQ', $response->getContent());
    }

    public function test_public_faq_endpoint_does_not_expose_inactive_centers(): void
    {
        $center = Center::factory()->inactive()->create();

        $this->getJson("/api/public/centers/{$center->slug}/faqs")
            ->assertNotFound();
    }

    public function test_public_assistant_answers_from_published_faq_and_returns_its_source(): void
    {
        config()->set('services.assistant.provider', 'gemini');

        $center = Center::factory()->create(['default_locale' => 'en']);

        $faq = CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'category' => 'registration',
            'question' => 'Does pre-registration guarantee my place?',
            'answer' => 'No. The center team confirms availability and the next steps.',
            'keywords' => ['pre-registration', 'place', 'availability'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                return [
                    'answer' => 'No. Pre-registration is a request; the center confirms availability.',
                    'answered' => true,
                ];
            }
        });

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Does pre-registration guarantee my place?',
            'locale' => 'en',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'answered')
            ->assertJsonPath('data.answer', 'No. Pre-registration is a request; the center confirms availability.')
            ->assertJsonPath('data.sources.0.type', 'faq')
            ->assertJsonPath('data.sources.0.id', $faq->id);

        $this->assertDatabaseCount('assistant_messages', 2);
        $this->assertDatabaseHas('assistant_messages', [
            'conversation_id' => AssistantMessage::query()->where('direction', AssistantMessage::DIRECTION_INBOUND)->value('conversation_id'),
            'direction' => AssistantMessage::DIRECTION_INBOUND,
        ]);
        $this->assertDatabaseHas('assistant_messages', [
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'reply_to_message_id' => AssistantMessage::query()->where('direction', AssistantMessage::DIRECTION_INBOUND)->value('id'),
        ]);
    }

    public function test_disabled_provider_answers_a_high_confidence_published_faq_verbatim(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);
        $faq = CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'What documents are required for registration?',
            'answer' => 'Please provide your identity document and the latest school certificate.',
            'keywords' => ['documents', 'required', 'registration', 'school certificate'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                throw new \RuntimeException('The model must not be called when the provider is disabled.');
            }
        });

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What documents are required for registration?',
            'locale' => 'en',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'answered_from_faq')
            ->assertJsonPath('data.answer', 'Please provide your identity document and the latest school certificate.')
            ->assertJsonPath('data.sources.0.type', 'faq')
            ->assertJsonPath('data.sources.0.id', $faq->id);
    }

    public function test_course_follow_up_uses_the_recent_conversation_to_resolve_the_course(): void
    {
        config()->set('services.assistant.provider', 'gemini');

        $center = Center::factory()->create(['default_locale' => 'en']);
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();

        $course = Course::factory()->create([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => 'en',
            'title' => 'General English A1',
            'slug' => 'general-english-a1',
            'short_description' => 'A beginner English course.',
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => '1200.00',
            'currency' => 'MAD',
        ]);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                return [
                    'answer' => 'The course price is 1200 MAD.',
                    'answered' => true,
                ];
            }
        });

        $first = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Tell me about the course General English A1.',
            'locale' => 'en',
        ])->assertOk();

        $conversationId = $first->json('data.conversation_id');

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What is its price?',
            'locale' => 'en',
            'conversation_id' => $conversationId,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'answered')
            ->assertJsonPath('data.sources.0.type', 'course')
            ->assertJsonPath('data.sources.0.id', $course->id);
    }

    public function test_disabled_provider_answers_course_price_from_live_published_course_data(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();

        $course = Course::factory()->create([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => 'en',
            'title' => 'General English A1',
            'slug' => 'general-english-a1',
            'short_description' => 'A beginner English course.',
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => '1200.00',
            'currency' => 'MAD',
        ]);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                throw new \RuntimeException('The model must not be called when the provider is disabled.');
            }
        });

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What is the price of General English A1?',
            'locale' => 'en',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.type', 'course')
            ->assertJsonPath('data.sources.0.id', $course->id);

        $this->assertStringContainsString('Price: 1200.00 MAD', $response->json('data.answer'));
    }

    public function test_disabled_provider_uses_the_current_intent_for_course_follow_ups(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();

        Course::factory()->create([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => 'en',
            'title' => 'General English A1',
            'slug' => 'general-english-a1',
            'short_description' => 'A beginner English course.',
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => '1200.00',
            'currency' => 'MAD',
        ]);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                throw new \RuntimeException('The model must not be called when the provider is disabled.');
            }
        });

        $first = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What is the price of General English A1?',
            'locale' => 'en',
        ])->assertOk();

        $this->assertStringContainsString('1200.00 MAD', $first->json('data.answer'));
        $conversationId = $first->json('data.conversation_id');

        $second = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'When are classes scheduled?',
            'locale' => 'en',
            'conversation_id' => $conversationId,
        ])->assertOk();

        $this->assertStringContainsString(
            'No currently published open-group schedule is listed.',
            $second->json('data.answer')
        );
        $this->assertStringNotContainsString('1200.00 MAD', $second->json('data.answer'));
    }

    public function test_disabled_provider_resolves_darija_price_and_schedule_follow_ups(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();

        Course::factory()->create([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => 'en',
            'title' => 'General English A1',
            'slug' => 'general-english-a1',
            'short_description' => 'A beginner English course.',
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => '1200.00',
            'currency' => 'MAD',
        ]);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                throw new \RuntimeException('The model must not be called when the provider is disabled.');
            }
        });

        $first = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Tell me about General English A1.',
            'locale' => 'en',
        ])->assertOk();

        $conversationId = $first->json('data.conversation_id');

        $price = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'شحال؟',
            'locale' => 'ar',
            'conversation_id' => $conversationId,
        ])->assertOk();

        $price->assertJsonPath('data.status', 'answered_from_catalogue');
        $this->assertStringContainsString('1200.00 MAD', $price->json('data.answer'));

        $schedule = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'وقتاش؟',
            'locale' => 'ar',
            'conversation_id' => $conversationId,
        ])->assertOk();

        $schedule->assertJsonPath('data.status', 'answered_from_catalogue');
        $this->assertStringContainsString(
            'لا يوجد حالياً جدول منشور لمجموعة مفتوحة.',
            $schedule->json('data.answer')
        );
        $this->assertStringNotContainsString('1200.00 MAD', $schedule->json('data.answer'));
    }

    public function test_disabled_provider_does_not_return_an_faq_answer_in_a_different_language(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);
        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'What documents are required for registration?',
            'answer' => 'Please provide your identity document.',
            'keywords' => ['documents', 'registration'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                throw new \RuntimeException('The model must not be called when the provider is disabled.');
            }
        });

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Quels documents sont nécessaires pour l’inscription ?',
            'locale' => 'fr',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'no_verified_answer')
            ->assertJsonPath('data.sources', []);
    }

    public function test_public_assistant_abstains_when_no_verified_information_matches(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                throw new \RuntimeException('The model must not be called without verified context.');
            }
        });

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Can you guarantee me a job after this course?',
            'locale' => 'en',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'no_verified_match')
            ->assertJsonPath('data.sources', []);
    }
}
