<?php

namespace Tests\Feature\Api;

use App\Contracts\AssistantModel;
use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use App\Models\AssistantMessage;
use App\Models\AssistantConversation;
use App\Models\CenterUser;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AssistantHandoffNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PublicAssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_website_conversation_requires_its_httponly_cookie(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);
        $otherCenter = Center::factory()->create(['default_locale' => 'en']);

        $first = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Hello, I need course information.',
            'locale' => 'en',
        ])->assertOk();

        $conversationId = $first->json('data.conversation_id');
        $cookie = $this->assistantConversationCookie($first, $conversationId);
        $cookieName = 'ecole_assistant_'.$conversationId;

        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame("/api/public/centers/{$center->slug}/assistant/messages", $cookie->getPath());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
        $this->assertArrayNotHasKey('conversation_token', $first->json('data'));

        $conversation = AssistantConversation::query()
            ->where('public_id', $conversationId)
            ->firstOrFail();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $conversation->public_token_hash);
        $this->assertSame(2, AssistantMessage::query()->where('conversation_id', $conversation->id)->count());

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What about the price?',
            'locale' => 'en',
            'conversation_id' => $conversationId,
        ])->assertNotFound();

        $this->withCredentials()->withUnencryptedCookie($cookieName, str_repeat('0', 64))
            ->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
                'message' => 'What about the price?',
                'locale' => 'en',
                'conversation_id' => $conversationId,
            ])->assertNotFound();

        $this->postJsonWithAssistantCookie($cookie, "/api/public/centers/{$otherCenter->slug}/assistant/messages", [
                'message' => 'What about the price?',
                'locale' => 'en',
                'conversation_id' => $conversationId,
            ])->assertNotFound();

        $this->assertSame(2, AssistantMessage::query()->where('conversation_id', $conversation->id)->count());

        $followUp = $this->postJsonWithAssistantCookie($cookie, "/api/public/centers/{$center->slug}/assistant/messages", [
                'message' => 'What about the price?',
                'locale' => 'en',
                'conversation_id' => $conversationId,
            ])->assertOk();

        $followUp->assertJsonPath('data.conversation_id', $conversationId);
    }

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
        $conversationCookie = $this->assistantConversationCookie($first, $conversationId);

        $this->postJsonWithAssistantCookie($conversationCookie, "/api/public/centers/{$center->slug}/assistant/messages", [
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
        $conversationCookie = $this->assistantConversationCookie($first, $conversationId);

        $second = $this->postJsonWithAssistantCookie($conversationCookie, "/api/public/centers/{$center->slug}/assistant/messages", [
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
            'message' => 'Tell me about the General English A1 course.',
            'locale' => 'en',
        ])->assertOk();

        $conversationId = $first->json('data.conversation_id');
        $conversationCookie = $this->assistantConversationCookie($first, $conversationId);

        $price = $this->postJsonWithAssistantCookie($conversationCookie, "/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'شحال؟',
            'locale' => 'ar',
            'conversation_id' => $conversationId,
                    ])->assertOk();

        $price->assertJsonPath('data.status', 'answered_from_catalogue');
        $this->assertStringContainsString('1200.00 MAD', $price->json('data.answer'));

        $schedule = $this->postJsonWithAssistantCookie($conversationCookie, "/api/public/centers/{$center->slug}/assistant/messages", [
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

    public function test_latin_darija_price_and_schedule_followups_use_the_previous_course(): void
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

        $first = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Tell me about the General English A1 course.',
            'locale' => 'en',
        ])->assertOk();

        $conversationId = $first->json('data.conversation_id');
        $conversationCookie = $this->assistantConversationCookie($first, $conversationId);

        $price = $this->postJsonWithAssistantCookie($conversationCookie, "/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'ch7al?',
            'locale' => 'en',
            'conversation_id' => $conversationId,
                    ])->assertOk();

        $price->assertJsonPath('data.status', 'answered_from_catalogue');
        $this->assertStringContainsString('1200.00 MAD', $price->json('data.answer'));

        $schedule = $this->postJsonWithAssistantCookie($conversationCookie, "/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'wa9tach?',
            'locale' => 'en',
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

    public function test_public_assistant_detects_arabic_even_when_the_page_locale_is_french(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'fr-MA']);
        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'ar',
            'question' => 'كيف يمكن التسجيل في المركز؟',
            'answer' => 'يمكنك التسجيل عبر التواصل مع فريق المركز.',
            'keywords' => ['التسجيل', 'المركز'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'كيف يمكن التسجيل في المركز؟',
            'locale' => 'fr',
        ])->assertOk();

        $conversationId = $response->json('data.conversation_id');

        $response->assertJsonPath('data.status', 'answered_from_faq')
            ->assertJsonPath('data.answer', 'يمكنك التسجيل عبر التواصل مع فريق المركز.');

        $this->assertDatabaseHas('assistant_conversations', [
            'center_id' => $center->id,
            'public_id' => $conversationId,
            'locale' => 'ar',
        ]);
    }

    public function test_public_website_handoff_pauses_ai_and_preserves_the_conversation_for_staff(): void
    {
        config()->set('services.assistant.provider', 'gemini');

        $center = Center::factory()->create([
            'default_locale' => 'en',
            'phone' => '+212600000111',
            'email' => 'contact@example.test',
        ]);

        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'I want to speak to a human agent about registration.',
            'answer' => 'The center team handles registration requests.',
            'keywords' => ['human', 'agent', 'registration'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $model = new class implements AssistantModel {
            public int $calls = 0;

            public function generate(string $prompt): array
            {
                $this->calls++;

                return [
                    'answer' => 'This AI answer must not be sent after handoff.',
                    'answered' => true,
                ];
            }
        };
        app()->instance(AssistantModel::class, $model);

        $first = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'I want to speak to a human agent about registration.',
            'locale' => 'en',
        ])->assertOk();

        $conversationId = $first->json('data.conversation_id');
        $conversationCookie = $this->assistantConversationCookie($first, $conversationId);

        $first->assertJsonPath('data.status', 'human_handoff');
        $this->assertStringContainsString('+212600000111', $first->json('data.answer'));
        $this->assertStringContainsString('contact@example.test', $first->json('data.answer'));
        $this->assertSame(0, $model->calls);

        $this->assertDatabaseHas('assistant_conversations', [
            'center_id' => $center->id,
            'public_id' => $conversationId,
            'status' => AssistantConversation::STATUS_HUMAN_HANDOFF,
        ]);

        $followUp = $this->postJsonWithAssistantCookie($conversationCookie, "/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'I still need help with registration.',
            'locale' => 'en',
            'conversation_id' => $conversationId,
                    ])->assertOk();

        $followUp->assertJsonPath('data.status', 'human_handoff');
        $this->assertSame(0, $model->calls);
    }

    public function test_closed_website_conversation_never_resumes_ai_automatically(): void
    {
        config()->set('services.assistant.provider', 'gemini');

        $center = Center::factory()->create([
            'default_locale' => 'en',
            'phone' => '+212600000222',
        ]);
        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'What are the prices for English courses?',
            'answer' => 'Please ask the center team for current course prices.',
            'keywords' => ['prices', 'English', 'courses'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $conversationToken = bin2hex(random_bytes(32));
        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WEBSITE,
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'public_token_hash' => hash('sha256', $conversationToken),
            'locale' => 'en',
            'status' => AssistantConversation::STATUS_CLOSED,
            'last_activity_at' => now(),
        ]);

        $model = new class implements AssistantModel {
            public int $calls = 0;

            public function generate(string $prompt): array
            {
                $this->calls++;

                return [
                    'answer' => 'This AI answer must not be sent to a closed conversation.',
                    'answered' => true,
                ];
            }
        };
        app()->instance(AssistantModel::class, $model);

        $response = $this->withCredentials()->withUnencryptedCookie('ecole_assistant_'.$conversation->public_id, $conversationToken)
            ->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What are the prices for English courses?',
            'locale' => 'en',
            'conversation_id' => $conversation->public_id,
                    ])->assertOk();

        $response->assertJsonPath('data.status', 'closed');
        $this->assertStringContainsString('+212600000222', $response->json('data.answer'));
        $this->assertSame(0, $model->calls);
        $this->assertDatabaseHas('assistant_conversations', [
            'id' => $conversation->id,
            'status' => AssistantConversation::STATUS_CLOSED,
        ]);
    }


    public function test_faq_retrieval_does_not_match_a_short_query_token_inside_an_unrelated_word(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);
        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'What is the starting time for the evening course?',
            'answer' => 'The evening course starts at 18:00.',
            'keywords' => ['starting', 'evening course'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Is art required?',
            'locale' => 'en',
        ])->assertOk();

        self::assertNotSame('answered_from_faq', $response->json('data.status'));
        self::assertSame([], $response->json('data.sources'));
        self::assertStringNotContainsString('18:00', $response->json('data.answer'));
    }

    public function test_specific_new_course_question_does_not_inherit_the_previous_course_context(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();

        $english = Course::factory()->create([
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

        $coffee = Course::factory()->create([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => 'en',
            'title' => 'Coffee Barista',
            'slug' => 'coffee-barista',
            'short_description' => 'A practical barista course.',
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => '850.00',
            'currency' => 'MAD',
        ]);

        $first = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Tell me about the General English A1 course.',
            'locale' => 'en',
        ])->assertOk();

        $first->assertJsonPath('data.sources.0.id', $english->id);
        $conversationCookie = $this->assistantConversationCookie($first, $first->json('data.conversation_id'));

        $second = $this->postJsonWithAssistantCookie($conversationCookie, "/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Tell me about Coffee Barista course.',
            'locale' => 'en',
            'conversation_id' => $first->json('data.conversation_id'),
                    ])->assertOk();

        $second->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.id', $coffee->id);

        $this->assertStringContainsString('Coffee Barista', $second->json('data.answer'));
        $this->assertStringNotContainsString('General English A1', $second->json('data.answer'));
        $this->assertNotSame($english->id, $second->json('data.sources.0.id'));
    }

    public function test_generic_price_question_does_not_return_arbitrary_course_prices(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();

        foreach ([
            ['title' => 'General English A1', 'slug' => 'general-english-a1', 'price' => '1200.00'],
            ['title' => 'Coffee Barista', 'slug' => 'coffee-barista', 'price' => '850.00'],
        ] as $courseData) {
            Course::factory()->create([
                'center_id' => $center->id,
                'language_id' => $language->id,
                'level_id' => $level->id,
                'source_locale' => 'en',
                'title' => $courseData['title'],
                'slug' => $courseData['slug'],
                'short_description' => 'A published course.',
                'status' => 'published',
                'published_at' => now(),
                'pricing_mode' => Course::PRICING_FIXED,
                'price' => $courseData['price'],
                'currency' => 'MAD',
            ]);
        }

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What are the current course prices?',
            'locale' => 'en',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'no_verified_match')
            ->assertJsonPath('data.sources', []);
    }

    public function test_tell_me_about_coffee_does_not_get_misclassified_as_a_price_question(): void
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
            'title' => 'Coffee Barista',
            'slug' => 'coffee-barista',
            'short_description' => 'A practical course in espresso preparation and cafe service.',
            'description' => 'Students learn coffee extraction, milk steaming, and safe cafe operations.',
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => '850.00',
            'currency' => 'MAD',
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Tell me about the Coffee Barista course.',
            'locale' => 'en',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.type', 'course')
            ->assertJsonPath('data.sources.0.id', $course->id);

        self::assertStringContainsString('A practical course in espresso preparation', $response->json('data.answer'));
    }

    public function test_ai_result_is_replaced_when_website_conversation_is_handed_off_during_generation(): void
    {
        config()->set('services.assistant.provider', 'gemini');

        $center = Center::factory()->create([
            'default_locale' => 'en',
            'phone' => '+212600000555',
        ]);

        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'Tell me about the registration process.',
            'answer' => 'The registration team reviews each application.',
            'keywords' => ['registration', 'process', 'application'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $model = new class((int) $center->id) implements AssistantModel {
            public int $calls = 0;

            public function __construct(private readonly int $centerId) {}

            public function generate(string $prompt): array
            {
                $this->calls++;
                AssistantConversation::query()
                    ->where('center_id', $this->centerId)
                    ->where('channel', AssistantConversation::CHANNEL_WEBSITE)
                    ->latest('id')
                    ->firstOrFail()
                    ->update(['status' => AssistantConversation::STATUS_HUMAN_HANDOFF]);

                return [
                    'answer' => 'This generated answer must be discarded after handoff.',
                    'answered' => true,
                ];
            }
        };
        app()->instance(AssistantModel::class, $model);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Tell me about the registration process.',
            'locale' => 'en',
        ])->assertOk();

        $response->assertJsonPath('data.status', AssistantConversation::STATUS_HUMAN_HANDOFF)
            ->assertJsonPath('data.sources', []);

        self::assertSame(1, $model->calls);
        self::assertStringContainsString('+212600000555', $response->json('data.answer'));
        self::assertStringNotContainsString('This generated answer must be discarded', $response->json('data.answer'));
    }

    public function test_arabic_greeting_is_answered_without_published_knowledge_or_an_ai_provider(): void
    {
        config()->set('services.assistant.provider', 'gemini');

        $center = Center::factory()->create([
            'name' => 'Casablanca Language Center',
            'default_locale' => 'ar',
        ]);

        $model = new class implements AssistantModel {
            public int $calls = 0;

            public function generate(string $prompt): array
            {
                $this->calls++;
                throw new \RuntimeException('A greeting must not require the AI provider.');
            }
        };
        app()->instance(AssistantModel::class, $model);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'مرحبا',
            'locale' => 'ar',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_greeting');
        self::assertStringContainsString('Casablanca Language Center', $response->json('data.answer'));
        self::assertSame(0, $model->calls);
    }

    public function test_arabic_identity_question_is_answered_without_published_knowledge_or_an_ai_provider(): void
    {
        config()->set('services.assistant.provider', 'gemini');

        $center = Center::factory()->create([
            'name' => 'Casablanca Language Center',
            'default_locale' => 'ar',
        ]);

        $model = new class implements AssistantModel {
            public int $calls = 0;

            public function generate(string $prompt): array
            {
                $this->calls++;
                throw new \RuntimeException('An identity question must not require the AI provider.');
            }
        };
        app()->instance(AssistantModel::class, $model);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'من انت؟',
            'locale' => 'ar',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_identity');
        self::assertStringContainsString('Casablanca Language Center', $response->json('data.answer'));
        self::assertSame(0, $model->calls);
    }

    public function test_arabic_faq_retrieval_normalizes_alef_hamza_variants(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'ar']);
        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'ar',
            'question' => 'إجراءات التسجيل',
            'answer' => 'يمكنك التسجيل لدى إدارة المركز.',
            'keywords' => [],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'اجراءات',
            'locale' => 'ar',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_from_faq')
            ->assertJsonPath('data.answer', 'يمكنك التسجيل لدى إدارة المركز.');
    }

    public function test_arabic_identity_question_accepts_the_common_typo_from_the_chat_example(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create([
            'name' => 'Casablanca Language Center',
            'default_locale' => 'ar',
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'من انة؟',
            'locale' => 'ar',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_identity');
        self::assertStringContainsString('Casablanca Language Center', $response->json('data.answer'));
    }

    public function test_arabic_fallback_localizes_the_center_email_label_without_guessing(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create([
            'default_locale' => 'ar',
            'email' => 'demo@example.test',
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'هل تضمنون وظيفة بعد الدورة؟',
            'locale' => 'ar',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'no_verified_match');

        self::assertStringContainsString(
            'لا تتوفر لدي حالياً معلومة موثوقة',
            $response->json('data.answer')
        );
        self::assertStringContainsString(
            'البريد الإلكتروني: demo@example.test',
            $response->json('data.answer')
        );
    }

    public function test_reported_human_resources_course_question_does_not_trigger_handoff(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Do you offer a human resources course please?',
            'locale' => 'en',
        ])->assertOk();

        $this->assertNotSame(
            AssistantConversation::STATUS_HUMAN_HANDOFF,
            $response->json('data.status')
        );
        $this->assertDatabaseHas('assistant_conversations', [
            'center_id' => $center->id,
            'public_id' => $response->json('data.conversation_id'),
            'status' => AssistantConversation::STATUS_BOT,
        ]);
    }

    public function test_assistant_throttle_limits_each_visitor_behind_the_proxy_not_the_shared_proxy_ip(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);

        // Every visitor arrives from the same proxy address. The
        // limiter separates visitors by their per-conversation cookie
        // (and by forwarded IP when the proxy chain is trusted). The
        // test client does not persist response cookies, so send the
        // visitor cookie explicitly; the second visitor reuses the
        // cookie name with a different token value.
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9']);
        $this->withHeaders(['X-Forwarded-For' => '198.51.100.10']);
        $this->withUnencryptedCookies(['ecole_assistant_visitor' => 'visitor-one-token']);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
                'message' => 'Hello, I need course information.',
                'locale' => 'en',
            ])->assertOk();
        }

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Hello, I need course information.',
            'locale' => 'en',
        ])->assertStatus(429);

        // A different visitor behind the same proxy keeps their own budget.
        $this->withHeaders(['X-Forwarded-For' => '198.51.100.11']);
        $this->withUnencryptedCookies(['ecole_assistant_visitor' => 'visitor-two-token']);
        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Hello, I need course information.',
            'locale' => 'en',
        ])->assertOk();
    }

    public function test_handoff_notifies_active_center_admins(): void
    {
        Notification::fake();
        $this->seed(RoleSeeder::class);

        $center = Center::factory()->create(['default_locale' => 'en']);
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $admin->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', 'center_admin')->firstOrFail()->id);

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'I want to speak to a human agent.',
            'locale' => 'en',
        ])->assertOk()->assertJsonPath('data.status', AssistantConversation::STATUS_HUMAN_HANDOFF);

        Notification::assertSentTo($admin, AssistantHandoffNotification::class);
    }

    public function test_website_history_returns_only_staff_replies_to_the_conversation_owner(): void
    {
        $center = Center::factory()->create(['default_locale' => 'en']);

        $first = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'I want to speak to a human agent.',
            'locale' => 'en',
        ])->assertOk();

        $conversationId = $first->json('data.conversation_id');
        $cookie = $this->assistantConversationCookie($first, $conversationId);
        $conversation = AssistantConversation::query()->where('public_id', $conversationId)->firstOrFail();

        AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'message_type' => 'text',
            'text' => 'Hello, a staff member is replying here.',
            'status' => AssistantMessage::STATUS_SENT,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
            'metadata' => ['answer_status' => AssistantConversation::STATUS_HUMAN_HANDOFF, 'source' => 'staff_reply'],
        ]);

        $uri = "/api/public/centers/{$center->slug}/assistant/messages?conversation_id={$conversationId}&after=0";

        $this->getJson($uri)->assertNotFound();

        $response = $this->call(
            'GET',
            $uri,
            [],
            [$cookie->getName() => $cookie->getValue()],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );

        $response->assertOk()
            ->assertJsonPath('data.conversation_id', $conversationId)
            ->assertJsonCount(1, 'data.messages')
            ->assertJsonPath('data.messages.0.text', 'Hello, a staff member is replying here.');
    }

    public function test_thanks_is_answered_without_published_knowledge_or_a_provider(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                throw new \RuntimeException('A thanks message must not require the AI provider.');
            }
        });

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'Thank you!',
            'locale' => 'en',
        ])->assertOk()->assertJsonPath('data.status', 'answered_thanks');

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'How are you?',
            'locale' => 'en',
        ])->assertOk()->assertJsonPath('data.status', 'answered_how_are_you');
    }

    public function test_gemini_answers_general_questions_without_verified_center_information(): void
    {
        config()->set('services.assistant.provider', 'gemini');
        config()->set('services.assistant.general_answers', true);

        $center = Center::factory()->create(['default_locale' => 'en']);

        $model = new class implements AssistantModel {
            public int $calls = 0;

            public string $lastPrompt = '';

            public function generate(string $prompt): array
            {
                $this->calls++;
                $this->lastPrompt = $prompt;

                return [
                    'answer' => '"Thank you" in Spanish is "gracias".',
                    'answered' => true,
                ];
            }
        };
        app()->instance(AssistantModel::class, $model);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => "How do you say 'thank you' in Spanish?",
            'locale' => 'en',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_general')
            ->assertJsonPath('data.sources', []);
        self::assertStringContainsString('gracias', $response->json('data.answer'));
        self::assertSame(1, $model->calls);
        self::assertStringContainsString('general knowledge', $model->lastPrompt);
    }

    public function test_gemini_general_answers_can_be_disabled_by_configuration(): void
    {
        config()->set('services.assistant.provider', 'gemini');
        config()->set('services.assistant.general_answers', false);

        $center = Center::factory()->create(['default_locale' => 'en']);

        $model = new class implements AssistantModel {
            public int $calls = 0;

            public function generate(string $prompt): array
            {
                $this->calls++;

                return ['answer' => 'This must not be used.', 'answered' => true];
            }
        };
        app()->instance(AssistantModel::class, $model);

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => "How do you say 'thank you' in Spanish?",
            'locale' => 'en',
        ])->assertOk()->assertJsonPath('data.status', 'no_verified_match');

        self::assertSame(0, $model->calls);
    }

    public function test_gemini_never_answers_center_specific_questions_without_verified_information(): void
    {
        config()->set('services.assistant.provider', 'gemini');
        config()->set('services.assistant.general_answers', true);

        $center = Center::factory()->create(['default_locale' => 'en']);

        $model = new class implements AssistantModel {
            public int $calls = 0;

            public function generate(string $prompt): array
            {
                $this->calls++;

                return ['answer' => 'An invented price must never be sent.', 'answered' => true];
            }
        };
        app()->instance(AssistantModel::class, $model);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What is the price of the underwater basket-weaving course?',
            'locale' => 'en',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'no_verified_match');
        self::assertStringNotContainsString('invented price', $response->json('data.answer'));
        self::assertSame(0, $model->calls);
    }

    public function test_disabled_provider_still_abstains_on_general_questions(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);

        app()->instance(AssistantModel::class, new class implements AssistantModel {
            public function generate(string $prompt): array
            {
                throw new \RuntimeException('The model must not be called when the provider is disabled.');
            }
        });

        $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => "How do you say 'thank you' in Spanish?",
            'locale' => 'en',
        ])->assertOk()->assertJsonPath('data.status', 'no_verified_match');
    }

    public function test_tuition_synonym_matches_the_published_course_price(): void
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

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What is the tuition fee for General English?',
            'locale' => 'en',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.id', $course->id);
        self::assertStringContainsString('Price: 1200.00 MAD', $response->json('data.answer'));
    }

    public function test_one_typo_in_the_course_name_still_matches_the_published_course(): void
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

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'What is the price of the Englsh course?',
            'locale' => 'en',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_from_catalogue')
            ->assertJsonPath('data.sources.0.id', $course->id);
        self::assertStringContainsString('Price: 1200.00 MAD', $response->json('data.answer'));
    }

    public function test_enrol_synonym_matches_the_registration_faq(): void
    {
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create(['default_locale' => 'en']);

        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'How do I register for a course?',
            'answer' => 'Visit the reception desk with your ID to complete registration.',
            'keywords' => ['registration'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/assistant/messages", [
            'message' => 'How do I enrol for a course?',
            'locale' => 'en',
        ])->assertOk();

        $response->assertJsonPath('data.status', 'answered_from_faq');
        self::assertStringContainsString('reception desk', $response->json('data.answer'));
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
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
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

}
