<?php

namespace Tests\Feature\Api;

use App\Contracts\AssistantModel;
use App\Jobs\ProcessInboundWhatsAppMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Center;
use App\Models\CenterFaq;
use App\Services\Assistant\AssistantEngine;
use App\Services\Assistant\AssistantHandoffService;
use App\Services\Assistant\AssistantLocaleResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppInboundProcessingTest extends TestCase
{
    use RefreshDatabase;

    public function test_latin_darija_handoff_is_shared_with_the_website_and_never_invokes_the_ai_model(): void
    {
        Queue::fake();
        config()->set('services.assistant.provider', 'gemini');

        $center = Center::factory()->create([
            'default_locale' => 'fr-MA',
            'phone' => '+212600000333',
            'email' => 'team@example.test',
        ]);

        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', '212600000333', (string) config('app.key')),
            'external_user_id' => '212600000333',
            'locale' => 'fr-MA',
            'status' => AssistantConversation::STATUS_BOT,
            'last_user_message_at' => now()->subMinute(),
            'service_window_expires_at' => now()->addHours(23),
            'last_activity_at' => now(),
        ]);

        $message = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'text' => 'Bghit nhder m3a chi wahed 3afak',
            'status' => AssistantMessage::STATUS_RECEIVED,
            'processing_status' => AssistantMessage::PROCESSING_PENDING,
        ]);

        $model = new class implements AssistantModel {
            public int $calls = 0;

            public function generate(string $prompt): array
            {
                $this->calls++;
                return ['answer' => 'Unexpected model response.', 'answered' => true];
            }
        };
        app()->instance(AssistantModel::class, $model);

        $job = new ProcessInboundWhatsAppMessage((int) $message->id);
        $job->handle(
            app(AssistantEngine::class),
            app(AssistantLocaleResolver::class),
            app(AssistantHandoffService::class)
        );

        $conversation->refresh();
        $message->refresh();

        self::assertSame('ar', $conversation->locale);
        self::assertSame(AssistantConversation::STATUS_HUMAN_HANDOFF, $conversation->status);
        self::assertSame(AssistantMessage::PROCESSING_PROCESSED, $message->processing_status);
        self::assertSame(0, $model->calls);

        $outbound = AssistantMessage::query()
            ->where('reply_to_message_id', $message->id)
            ->firstOrFail();

        self::assertSame(AssistantMessage::STATUS_QUEUED, $outbound->status);
        self::assertStringContainsString('+212600000333', $outbound->text);
        Queue::assertPushed(SendWhatsAppMessage::class);
    }

    public function test_arabic_greeting_uses_the_shared_assistant_engine_on_whatsapp(): void
    {
        Queue::fake();
        config()->set('services.assistant.provider', 'disabled');

        $center = Center::factory()->create([
            'name' => 'Casablanca Language Center',
            'default_locale' => 'ar',
        ]);

        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', '212600000999', (string) config('app.key')),
            'external_user_id' => '212600000999',
            'locale' => 'ar',
            'status' => AssistantConversation::STATUS_BOT,
            'last_user_message_at' => now()->subMinute(),
            'service_window_expires_at' => now()->addHours(23),
            'last_activity_at' => now(),
        ]);

        $message = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'text' => 'مرحبا',
            'status' => AssistantMessage::STATUS_RECEIVED,
            'processing_status' => AssistantMessage::PROCESSING_PENDING,
        ]);

        (new ProcessInboundWhatsAppMessage((int) $message->id))->handle(
            app(AssistantEngine::class),
            app(AssistantLocaleResolver::class),
            app(AssistantHandoffService::class)
        );

        $outbound = AssistantMessage::query()
            ->where('reply_to_message_id', $message->id)
            ->firstOrFail();

        self::assertSame(AssistantMessage::STATUS_QUEUED, $outbound->status);
        self::assertSame('answered_greeting', data_get($outbound->metadata, 'answer_status'));
        self::assertStringContainsString('Casablanca Language Center', $outbound->text);
        self::assertSame(AssistantMessage::PROCESSING_PROCESSED, $message->fresh()->processing_status);
        Queue::assertPushed(SendWhatsAppMessage::class);
    }

    public function test_closed_whatsapp_conversation_stays_closed_and_does_not_call_the_model(): void
    {
        Queue::fake();
        config()->set('services.assistant.provider', 'gemini');

        $center = Center::factory()->create([
            'default_locale' => 'en',
            'phone' => '+212600000444',
        ]);

        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', '212600000444', (string) config('app.key')),
            'external_user_id' => '212600000444',
            'locale' => 'en',
            'status' => AssistantConversation::STATUS_CLOSED,
            'last_user_message_at' => now()->subMinute(),
            'service_window_expires_at' => now()->addHours(23),
            'last_activity_at' => now(),
        ]);

        $message = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'text' => 'What are the current English course prices?',
            'status' => AssistantMessage::STATUS_RECEIVED,
            'processing_status' => AssistantMessage::PROCESSING_PENDING,
        ]);

        $model = new class implements AssistantModel {
            public int $calls = 0;

            public function generate(string $prompt): array
            {
                $this->calls++;
                return ['answer' => 'Unexpected model response.', 'answered' => true];
            }
        };
        app()->instance(AssistantModel::class, $model);

        (new ProcessInboundWhatsAppMessage((int) $message->id))->handle(
            app(AssistantEngine::class),
            app(AssistantLocaleResolver::class),
            app(AssistantHandoffService::class)
        );

        self::assertSame(0, $model->calls);
        self::assertSame(AssistantConversation::STATUS_CLOSED, $conversation->fresh()->status);

        $outbound = AssistantMessage::query()
            ->where('reply_to_message_id', $message->id)
            ->firstOrFail();
        self::assertSame(AssistantMessage::STATUS_QUEUED, $outbound->status);
        self::assertStringContainsString('+212600000444', $outbound->text);
    }

    public function test_ai_reply_is_suppressed_when_whatsapp_conversation_enters_handoff_during_generation(): void
    {
        config()->set('services.assistant.provider', 'gemini');
        Queue::fake();

        $center = Center::factory()->create([
            'default_locale' => 'en',
            'phone' => '+212600000777',
        ]);

        CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'What are the current course prices?',
            'answer' => 'Published prices depend on the selected course.',
            'keywords' => ['current', 'course', 'prices'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', '212600000777', (string) config('app.key')),
            'external_user_id' => '212600000777',
            'locale' => 'en',
            'status' => AssistantConversation::STATUS_BOT,
            'last_user_message_at' => now()->subMinute(),
            'service_window_expires_at' => now()->addHours(23),
            'last_activity_at' => now(),
        ]);

        $message = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'text' => 'What are the current course prices?',
            'status' => AssistantMessage::STATUS_RECEIVED,
            'processing_status' => AssistantMessage::PROCESSING_PENDING,
        ]);

        $model = new class((int) $conversation->id) implements AssistantModel {
            public int $calls = 0;

            public function __construct(private readonly int $conversationId) {}

            public function generate(string $prompt): array
            {
                $this->calls++;
                AssistantConversation::query()
                    ->whereKey($this->conversationId)
                    ->update(['status' => AssistantConversation::STATUS_HUMAN_HANDOFF]);

                return [
                    'answer' => 'This generated answer must be suppressed after handoff.',
                    'answered' => true,
                ];
            }
        };
        app()->instance(AssistantModel::class, $model);

        (new ProcessInboundWhatsAppMessage((int) $message->id))->handle(
            app(AssistantEngine::class),
            app(AssistantLocaleResolver::class),
            app(AssistantHandoffService::class)
        );

        self::assertSame(1, $model->calls);
        self::assertSame(AssistantConversation::STATUS_HUMAN_HANDOFF, $conversation->fresh()->status);
        self::assertSame(
            AssistantMessage::PROCESSING_PROCESSED,
            $message->fresh()->processing_status
        );
        self::assertDatabaseMissing('assistant_messages', [
            'reply_to_message_id' => $message->id,
        ]);
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

}
