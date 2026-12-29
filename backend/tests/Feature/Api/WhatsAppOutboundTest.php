<?php

namespace Tests\Feature\Api;

use App\Jobs\SendWhatsAppMessage;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Center;
use App\Models\CenterWhatsAppChannel;
use App\Services\Assistant\WhatsAppCloudApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppOutboundTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.whatsapp.app_id', 'test-whatsapp-app-id');
    }

    private function queuedOutboundMessage(Center $center, string $serviceWindowExpiry): AssistantMessage
    {
        $recipient = '212611111111';

        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', $recipient, (string) config('app.key')),
            'external_user_id' => $recipient,
            'status' => AssistantConversation::STATUS_BOT,
            'last_user_message_at' => now()->subHours(1),
            'service_window_expires_at' => $serviceWindowExpiry,
            'last_activity_at' => now(),
        ]);

        return AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'message_type' => 'text',
            'text' => 'The course costs 1200 MAD.',
            'status' => AssistantMessage::STATUS_QUEUED,
            'processing_status' => AssistantMessage::PROCESSING_PENDING,
        ]);
    }

    private function createActiveChannel(Center $center): CenterWhatsAppChannel
    {
        return CenterWhatsAppChannel::query()->create([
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
    }

    public function test_phone_number_registration_uses_the_meta_register_endpoint_and_pin(): void
    {
        $center = Center::factory()->create();
        $channel = $this->createActiveChannel($center);

        config()->set('services.whatsapp.graph_version', 'v27.0');

        Http::fake([
            'graph.facebook.com/*' => Http::response(['success' => 'true'], 200),
        ]);

        $result = app(WhatsAppCloudApiClient::class)->registerPhoneNumber($channel, '123456');

        $this->assertTrue($result['success']);

        Http::assertSent(function (ClientRequest $request): bool {
            return str_contains($request->url(), '/v27.0/987654321/register')
                && $request->hasHeader('Authorization', 'Bearer test-access-token-1234567890')
                && $request['messaging_product'] === 'whatsapp'
                && $request['pin'] === '123456';
        });
    }

    public function test_phone_registration_requires_meta_success_true_even_when_http_status_is_successful(): void
    {
        $center = Center::factory()->create();
        $channel = $this->createActiveChannel($center);

        Http::fake([
            'graph.facebook.com/*' => Http::response(['success' => false], 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Meta did not confirm WhatsApp phone-number registration.');

        app(WhatsAppCloudApiClient::class)->registerPhoneNumber($channel, '123456');
    }

    public function test_queued_text_message_is_sent_inside_the_24_hour_service_window(): void
    {
        $center = Center::factory()->create();
        $this->createActiveChannel($center);
        $message = $this->queuedOutboundMessage($center, now()->addHours(2)->toIso8601String());

        config()->set('services.whatsapp.graph_version', 'v27.0');

        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'contacts' => [['input' => '212611111111', 'wa_id' => '212611111111']],
                'messages' => [['id' => 'wamid.OUTBOUNDTEST001']],
            ], 200),
        ]);

        (new SendWhatsAppMessage((int) $message->id))->handle(app(WhatsAppCloudApiClient::class));

        Http::assertSent(function (ClientRequest $request): bool {
            return str_contains($request->url(), '/v27.0/987654321/messages')
                && $request->hasHeader('Authorization', 'Bearer test-access-token-1234567890')
                && $request['to'] === '212611111111'
                && $request['text']['body'] === 'The course costs 1200 MAD.';
        });

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $message->id,
            'status' => AssistantMessage::STATUS_SENT,
            'provider_message_id' => 'wamid.OUTBOUNDTEST001',
        ]);
    }

    public function test_connection_timeout_marks_the_send_outcome_unknown_without_retrying(): void
    {
        $center = Center::factory()->create();
        $this->createActiveChannel($center);
        $message = $this->queuedOutboundMessage($center, now()->addHours(2)->toIso8601String());

        Http::fake([
            'graph.facebook.com/*' => function () {
                throw new ConnectionException('Connection timed out.');
            },
        ]);

        (new SendWhatsAppMessage((int) $message->id))->handle(app(WhatsAppCloudApiClient::class));

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $message->id,
            'status' => AssistantMessage::STATUS_UNKNOWN,
            'failure_code' => 'whatsapp_send_outcome_unknown',
        ]);
    }

    public function test_meta_success_without_a_message_id_marks_the_send_outcome_unknown(): void
    {
        $center = Center::factory()->create();
        $this->createActiveChannel($center);
        $message = $this->queuedOutboundMessage($center, now()->addHours(2)->toIso8601String());

        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [],
            ], 200),
        ]);

        (new SendWhatsAppMessage((int) $message->id))->handle(app(WhatsAppCloudApiClient::class));

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $message->id,
            'status' => AssistantMessage::STATUS_UNKNOWN,
            'failure_code' => 'whatsapp_send_outcome_unknown',
        ]);
    }

    public function test_meta_server_error_marks_the_send_outcome_unknown(): void
    {
        $center = Center::factory()->create();
        $this->createActiveChannel($center);
        $message = $this->queuedOutboundMessage($center, now()->addHours(2)->toIso8601String());

        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Temporary server error']], 500),
        ]);

        (new SendWhatsAppMessage((int) $message->id))->handle(app(WhatsAppCloudApiClient::class));

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $message->id,
            'status' => AssistantMessage::STATUS_UNKNOWN,
            'failure_code' => 'whatsapp_send_outcome_unknown',
        ]);
    }

    public function test_queued_ai_reply_is_suppressed_if_the_conversation_is_handed_to_a_human_before_sending(): void
    {
        $center = Center::factory()->create();
        $this->createActiveChannel($center);
        $message = $this->queuedOutboundMessage($center, now()->addHours(2)->toIso8601String());
        $message->conversation->update(['status' => AssistantConversation::STATUS_HUMAN_HANDOFF]);

        Http::fake();

        (new SendWhatsAppMessage((int) $message->id))->handle(app(WhatsAppCloudApiClient::class));

        Http::assertNothingSent();

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $message->id,
            'status' => AssistantMessage::STATUS_SUPPRESSED,
            'failure_code' => 'conversation_not_bot_controlled',
        ]);
    }

    public function test_handoff_notice_is_suppressed_if_the_conversation_is_resumed_before_sending(): void
    {
        $center = Center::factory()->create();
        $this->createActiveChannel($center);
        $message = $this->queuedOutboundMessage($center, now()->addHours(2)->toIso8601String());
        $message->update([
            'metadata' => ['answer_status' => AssistantConversation::STATUS_HUMAN_HANDOFF],
        ]);
        $message->conversation->update(['status' => AssistantConversation::STATUS_BOT]);

        Http::fake();

        (new SendWhatsAppMessage((int) $message->id))->handle(app(WhatsAppCloudApiClient::class));

        Http::assertNothingSent();

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $message->id,
            'status' => AssistantMessage::STATUS_SUPPRESSED,
            'failure_code' => 'conversation_not_bot_controlled',
        ]);
    }

    public function test_handoff_notice_can_be_sent_after_the_conversation_leaves_bot_control(): void
    {
        $center = Center::factory()->create();
        $this->createActiveChannel($center);
        $message = $this->queuedOutboundMessage($center, now()->addHours(2)->toIso8601String());
        $message->conversation->update(['status' => AssistantConversation::STATUS_HUMAN_HANDOFF]);
        $message->update([
            'text' => 'This conversation has been handed to the center team.',
            'metadata' => ['answer_status' => AssistantConversation::STATUS_HUMAN_HANDOFF],
        ]);

        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.HANDOFFNOTICE001']],
            ], 200),
        ]);

        (new SendWhatsAppMessage((int) $message->id))->handle(app(WhatsAppCloudApiClient::class));

        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->url(), '/v27.0/987654321/messages')
                && $request['text']['body'] === 'This conversation has been handed to the center team.'
        );

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $message->id,
            'status' => AssistantMessage::STATUS_SENT,
            'provider_message_id' => 'wamid.HANDOFFNOTICE001',
        ]);
    }

    public function test_outbound_message_is_suppressed_after_the_service_window_closes(): void
    {
        $center = Center::factory()->create();
        $this->createActiveChannel($center);
        $message = $this->queuedOutboundMessage($center, now()->subMinute()->toIso8601String());

        Http::fake();

        (new SendWhatsAppMessage((int) $message->id))->handle(app(WhatsAppCloudApiClient::class));

        Http::assertNothingSent();

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $message->id,
            'status' => AssistantMessage::STATUS_SUPPRESSED,
            'failure_code' => 'service_window_closed',
        ]);
    }
}
