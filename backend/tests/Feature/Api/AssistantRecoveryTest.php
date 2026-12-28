<?php

namespace Tests\Feature\Api;

use App\Jobs\ProcessInboundWhatsAppMessage;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Center;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AssistantRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_requeues_stale_inbound_and_marks_ambiguous_sends_unknown_without_retrying_them(): void
    {
        Queue::fake();

        $center = Center::factory()->create();
        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', '212611111111', (string) config('app.key')),
            'external_user_id' => '212611111111',
            'status' => AssistantConversation::STATUS_BOT,
            'last_user_message_at' => now()->subMinutes(20),
            'service_window_expires_at' => now()->addHours(23),
            'last_activity_at' => now()->subMinutes(20),
        ]);

        $staleInbound = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'text' => 'What are the opening hours?',
            'status' => AssistantMessage::STATUS_RECEIVED,
            'processing_status' => AssistantMessage::PROCESSING,
            'processing_started_at' => now()->subMinutes(20),
        ]);

        $recentInbound = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'text' => 'A recent message',
            'status' => AssistantMessage::STATUS_RECEIVED,
            'processing_status' => AssistantMessage::PROCESSING,
            'processing_started_at' => now()->subMinute(),
        ]);

        $staleOutbound = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'message_type' => 'text',
            'text' => 'Our opening hours are...',
            'status' => AssistantMessage::STATUS_SENDING,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
            'updated_at' => now()->subMinutes(20),
        ]);

        DB::table('assistant_messages')->where('id', $staleOutbound->id)->update([
            'updated_at' => now()->subMinutes(20),
        ]);

        $recentOutbound = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'message_type' => 'text',
            'text' => 'A recent send',
            'status' => AssistantMessage::STATUS_SENDING,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
            'updated_at' => now()->subMinute(),
        ]);

        DB::table('assistant_messages')->where('id', $recentOutbound->id)->update([
            'updated_at' => now()->subMinute(),
        ]);

        $this->artisan('assistant:recover-stale-messages', ['--minutes' => 10])
            ->expectsOutput('Re-queued 1 stalled inbound messages and marked 1 outbound sends as unknown.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('assistant_messages', [
            'id' => $staleInbound->id,
            'processing_status' => AssistantMessage::PROCESSING_PENDING,
            'processing_started_at' => null,
        ]);
        $this->assertDatabaseHas('assistant_messages', [
            'id' => $recentInbound->id,
            'processing_status' => AssistantMessage::PROCESSING,
        ]);
        $this->assertDatabaseHas('assistant_messages', [
            'id' => $staleOutbound->id,
            'status' => AssistantMessage::STATUS_UNKNOWN,
            'failure_code' => 'whatsapp_send_outcome_unknown',
        ]);
        $this->assertDatabaseHas('assistant_messages', [
            'id' => $recentOutbound->id,
            'status' => AssistantMessage::STATUS_SENDING,
        ]);

        Queue::assertPushed(ProcessInboundWhatsAppMessage::class, fn (ProcessInboundWhatsAppMessage $job): bool => $job->messageId === $staleInbound->id);
    }
}
