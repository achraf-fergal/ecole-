<?php

namespace Tests\Feature\Api;

use App\Jobs\ProcessInboundWhatsAppMessage;
use App\Jobs\ProcessWhatsAppMessageStatus;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\CenterFaq;
use App\Services\WhatsAppMessageStatusUpdater;
use App\Models\Center;
use App\Models\CenterWhatsAppChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use App\Services\Assistant\AssistantEngine;
use App\Services\Assistant\AssistantHandoffService;
use App\Services\Assistant\AssistantLocaleResolver;
use App\Services\Assistant\WhatsAppCloudApiClient;
use Illuminate\Http\Client\Request as ClientRequest;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.whatsapp.app_id', 'test-whatsapp-app-id');
    }

    public function test_webhook_verification_returns_meta_challenge_for_the_configured_token(): void
    {
        config()->set('services.whatsapp.webhook_verify_token', 'ecole-test-verify-token');

        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=ecole-test-verify-token&hub.challenge=challenge-123')
            ->assertOk()
            ->assertSeeText('challenge-123');
    }

    public function test_webhook_rejects_an_invalid_signature_without_creating_messages(): void
    {
        config()->set('services.whatsapp.app_secret', 'test-app-secret');

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.str_repeat('0', 64),
        ], '{"object":"whatsapp_business_account","entry":[]}')->assertUnauthorized();

        $this->assertDatabaseCount('assistant_messages', 0);
    }

    public function test_late_failed_status_does_not_downgrade_a_read_message(): void
    {
        config()->set('services.whatsapp.app_secret', 'test-app-secret');

        $center = Center::factory()->create();
        $conversation = \App\Models\AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => \App\Models\AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', '212611111111', (string) config('app.key')),
            'external_user_id' => '212611111111',
            'status' => \App\Models\AssistantConversation::STATUS_BOT,
            'last_user_message_at' => now()->subHour(),
            'service_window_expires_at' => now()->addHours(23),
            'last_activity_at' => now(),
        ]);

        $message = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'message_type' => 'text',
            'text' => 'Hello',
            'provider_message_id' => 'wamid.STATUSREAD001',
            'status' => AssistantMessage::STATUS_READ,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
            'sent_at' => now()->subMinutes(5),
            'delivered_at' => now()->subMinutes(4),
            'read_at' => now()->subMinutes(3),
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '123456789',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '987654321'],
                        'statuses' => [[
                            'id' => 'wamid.STATUSREAD001',
                            'status' => 'failed',
                            'timestamp' => (string) now()->timestamp,
                            'errors' => [['code' => 131000, 'title' => 'Temporary failure']],
                        ]],
                    ],
                ]],
            ]],
        ];

        // The channel must be active so the status callback is processed.
        CenterWhatsAppChannel::query()->create([
            'center_id' => $center->id,
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
            'status' => CenterWhatsAppChannel::STATUS_ACTIVE,
            'registered_at' => now()->subMinutes(10),
            'verified_at' => now()->subMinutes(9),
            'subscribed_at' => now()->subMinutes(8),
            'subscribed_app_id' => 'test-whatsapp-app-id',
            'webhook_setup_confirmed_at' => now()->subMinutes(7),
        ]);

        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $rawBody, 'test-app-secret');

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $rawBody)->assertOk();

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $message->id,
            'status' => AssistantMessage::STATUS_READ,
            'failure_code' => null,
        ]);
    }

    public function test_status_callback_is_queued_when_provider_message_id_is_not_persisted_yet(): void
    {
        Queue::fake();
        config()->set('services.whatsapp.app_secret', 'test-app-secret');

        $center = Center::factory()->create();
        $recipientId = '212611111111';
        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', $recipientId, (string) config('app.key')),
            'external_user_id' => $recipientId,
            'status' => AssistantConversation::STATUS_BOT,
            'last_user_message_at' => now()->subMinute(),
            'service_window_expires_at' => now()->addHours(23),
            'last_activity_at' => now(),
        ]);

        AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'message_type' => 'text',
            'text' => 'Pending send',
            'provider_message_id' => null,
            'status' => AssistantMessage::STATUS_SENDING,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
        ]);

        CenterWhatsAppChannel::query()->create([
            'center_id' => $center->id,
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
            'status' => CenterWhatsAppChannel::STATUS_ACTIVE,
            'registered_at' => now(),
            'verified_at' => now(),
            'subscribed_at' => now(),
            'subscribed_app_id' => 'test-whatsapp-app-id',
            'webhook_setup_confirmed_at' => now(),
        ]);

        $providerMessageId = 'wamid.EARLYSTATUS001';
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '123456789',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '987654321'],
                        'statuses' => [
                            [
                                'id' => $providerMessageId,
                                'status' => 'delivered',
                                'timestamp' => (string) now()->timestamp,
                                'message' => ['recipient_id' => $recipientId],
                            ],
                            [
                                'id' => 'wamid.UNRELATED001',
                                'status' => 'delivered',
                                'timestamp' => (string) now()->timestamp,
                                'message' => ['recipient_id' => '212622222222'],
                            ],
                        ],
                    ],
                ]],
            ]],
        ];

        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $rawBody, 'test-app-secret');

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $rawBody)->assertOk();

        Queue::assertPushedTimes(ProcessWhatsAppMessageStatus::class, 1);
        Queue::assertPushed(ProcessWhatsAppMessageStatus::class, fn ($job): bool =>
            $job->status['id'] === $providerMessageId
            && $job->status['status'] === 'delivered'
            && $job->queue === 'whatsapp'
        );
    }


    public function test_status_updater_reconciles_early_delivery_and_keeps_status_monotonic(): void
    {
        $center = Center::factory()->create();
        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', '212611111111', (string) config('app.key')),
            'external_user_id' => '212611111111',
            'status' => AssistantConversation::STATUS_BOT,
            'last_user_message_at' => now()->subHour(),
            'service_window_expires_at' => now()->addHours(23),
            'last_activity_at' => now(),
        ]);

        $message = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'message_type' => 'text',
            'text' => 'Course information',
            'provider_message_id' => null,
            'status' => AssistantMessage::STATUS_SENDING,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
        ]);

        $status = [
            'id' => 'wamid.EARLYSTATUS002',
            'status' => 'delivered',
            'timestamp' => (string) now()->timestamp,
        ];
        $updater = app(WhatsAppMessageStatusUpdater::class);

        $this->assertFalse($updater->apply($status));

        $pendingStatusJob = (new ProcessWhatsAppMessageStatus($status))->withFakeQueueInteractions();
        $pendingStatusJob->handle($updater);
        $pendingStatusJob->assertReleased(2);

        $message->update(['provider_message_id' => $status['id']]);
        (new ProcessWhatsAppMessageStatus($status))->handle($updater);

        $this->assertSame(AssistantMessage::STATUS_DELIVERED, $message->fresh()->status);

        $updater->apply([...$status, 'status' => 'sent']);
        $this->assertSame(AssistantMessage::STATUS_DELIVERED, $message->fresh()->status);

        $updater->apply([...$status, 'status' => 'read']);
        $this->assertSame(AssistantMessage::STATUS_READ, $message->fresh()->status);

        $updater->apply([...$status, 'status' => 'delivered']);
        $updater->apply([...$status, 'status' => 'sent']);
        $updater->apply([...$status, 'status' => 'failed']);
        $this->assertSame(AssistantMessage::STATUS_READ, $message->fresh()->status);
        $this->assertNotNull($message->fresh()->delivered_at);
        $this->assertNotNull($message->fresh()->read_at);
    }

    public function test_out_of_order_inbound_webhook_does_not_reduce_the_service_window(): void
    {
        Queue::fake();
        config()->set('services.whatsapp.app_secret', 'test-app-secret');

        $center = Center::factory()->create();
        CenterWhatsAppChannel::query()->create([
            'center_id' => $center->id,
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
            'status' => CenterWhatsAppChannel::STATUS_ACTIVE,
            'registered_at' => now()->subMinute(),
            'verified_at' => now(),
            'subscribed_at' => now(),
            'subscribed_app_id' => 'test-whatsapp-app-id',
            'webhook_setup_confirmed_at' => now(),
        ]);

        $send = function (string $id, int $timestamp) use ($center): void {
            $payload = [
                'object' => 'whatsapp_business_account',
                'entry' => [[
                    'id' => '123456789',
                    'changes' => [[
                        'field' => 'messages',
                        'value' => [
                            'metadata' => ['phone_number_id' => '987654321'],
                            'messages' => [[
                                'from' => '212611111111',
                                'id' => $id,
                                'timestamp' => (string) $timestamp,
                                'type' => 'text',
                                'text' => ['body' => 'Hello'],
                            ]],
                        ],
                    ]],
                ]],
            ];
            $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
            $signature = 'sha256='.hash_hmac('sha256', $rawBody, 'test-app-secret');

            $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $signature,
            ], $rawBody)->assertOk();
        };

        $latestTimestamp = now()->timestamp;
        $send('wamid.LATEST001', $latestTimestamp);
        $send('wamid.OLDER0001', $latestTimestamp - 3600);

        $conversation = \App\Models\AssistantConversation::query()
            ->where('center_id', $center->id)
            ->firstOrFail();

        $this->assertSame(
            $latestTimestamp + 86400,
            $conversation->service_window_expires_at->timestamp
        );
    }

    public function test_webhook_stores_a_message_once_and_dispatches_one_processing_job(): void
    {
        Queue::fake();
        config()->set('services.whatsapp.app_secret', 'test-app-secret');

        $center = Center::factory()->create();
        CenterWhatsAppChannel::query()->create([
            'center_id' => $center->id,
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
            'status' => CenterWhatsAppChannel::STATUS_ACTIVE,
            'registered_at' => now(),
            'verified_at' => now(),
            'subscribed_at' => now(),
            'subscribed_app_id' => 'test-whatsapp-app-id',
            'webhook_setup_confirmed_at' => now(),
        ]);

        $providerMessageId = 'wamid.TESTMESSAGE001';
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '123456789',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => [
                            'display_phone_number' => '+212600000000',
                            'phone_number_id' => '987654321',
                        ],
                        'contacts' => [[
                            'profile' => ['name' => 'Visitor'],
                            'wa_id' => '212611111111',
                        ]],
                        'messages' => [[
                            'from' => '212611111111',
                            'id' => $providerMessageId,
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => 'What courses do you offer?'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $rawBody, 'test-app-secret');

        for ($i = 0; $i < 2; $i++) {
            $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $signature,
            ], $rawBody)->assertOk();
        }

        $this->assertDatabaseCount('assistant_messages', 1);
        $this->assertDatabaseHas('assistant_messages', [
            'provider_message_id' => $providerMessageId,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'processing_status' => AssistantMessage::PROCESSING_PENDING,
        ]);
        Queue::assertPushed(ProcessInboundWhatsAppMessage::class, 1);
    }

    public function test_signed_webhook_runs_the_whatsapp_assistant_and_sends_its_grounded_reply(): void
    {
        config()->set('services.whatsapp.app_secret', 'test-app-secret');
        config()->set('services.whatsapp.graph_version', 'v27.0');
        config()->set('services.assistant.provider', 'disabled');

        Queue::fake();
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.ASSISTANTE2E001']],
            ], 200),
        ]);

        $center = Center::factory()->create([
            'name' => 'E2E Language Center',
            'default_locale' => 'en',
        ]);

        $faq = CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'What documents are required for registration?',
            'answer' => 'Please provide your identity document and latest school certificate.',
            'keywords' => ['documents', 'required', 'registration'],
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        CenterWhatsAppChannel::query()->create([
            'center_id' => $center->id,
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
            'status' => CenterWhatsAppChannel::STATUS_ACTIVE,
            'registered_at' => now(),
            'verified_at' => now(),
            'subscribed_at' => now(),
            'subscribed_app_id' => 'test-whatsapp-app-id',
            'webhook_setup_confirmed_at' => now(),
        ]);

        $providerMessageId = 'wamid.ASSISTANTINBOUND001';
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '123456789',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => [
                            'display_phone_number' => '+212600000000',
                            'phone_number_id' => '987654321',
                        ],
                        'contacts' => [[
                            'profile' => ['name' => 'E2E Visitor'],
                            'wa_id' => '212611111111',
                        ]],
                        'messages' => [[
                            'from' => '212611111111',
                            'id' => $providerMessageId,
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => 'What documents are required for registration?'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $rawBody, 'test-app-secret');

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $rawBody)->assertOk();

        $inbound = AssistantMessage::query()
            ->where('provider_message_id', $providerMessageId)
            ->firstOrFail();

        self::assertSame(AssistantMessage::DIRECTION_INBOUND, $inbound->direction);
        self::assertSame(AssistantMessage::PROCESSING_PENDING, $inbound->processing_status);
        Queue::assertPushed(ProcessInboundWhatsAppMessage::class, fn ($job): bool =>
            $job->messageId === $inbound->id
        );

        (new ProcessInboundWhatsAppMessage((int) $inbound->id))->handle(
            app(AssistantEngine::class),
            app(AssistantLocaleResolver::class),
            app(AssistantHandoffService::class)
        );

        $outbound = AssistantMessage::query()
            ->where('reply_to_message_id', $inbound->id)
            ->firstOrFail();

        self::assertSame(AssistantMessage::STATUS_QUEUED, $outbound->status);
        self::assertSame(AssistantMessage::PROCESSING_PROCESSED, $inbound->fresh()->processing_status);
        self::assertSame('answered_from_faq', data_get($outbound->metadata, 'answer_status'));
        self::assertSame(
            [['type' => 'faq', 'id' => $faq->id, 'label' => $faq->question]],
            data_get($outbound->metadata, 'sources')
        );
        self::assertSame(
            'Please provide your identity document and latest school certificate.',
            $outbound->text
        );

        Queue::assertPushed(SendWhatsAppMessage::class, fn ($job): bool =>
            $job->messageId === $outbound->id
        );

        (new SendWhatsAppMessage((int) $outbound->id))->handle(app(WhatsAppCloudApiClient::class));

        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->url(), '/v27.0/987654321/messages')
            && $request['messaging_product'] === 'whatsapp'
            && $request['to'] === '212611111111'
            && $request['text']['body'] === 'Please provide your identity document and latest school certificate.'
        );

        self::assertDatabaseHas('assistant_messages', [
            'id' => $outbound->id,
            'status' => AssistantMessage::STATUS_SENT,
            'provider_message_id' => 'wamid.ASSISTANTE2E001',
        ]);
    }

}
