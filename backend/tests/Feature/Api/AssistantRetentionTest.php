<?php

namespace Tests\Feature\Api;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Center;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssistantRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_prune_command_deletes_expired_conversations_and_their_messages_only(): void
    {
        $center = Center::factory()->create();

        $expired = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WEBSITE,
            'public_id' => (string) Str::uuid(),
            'status' => AssistantConversation::STATUS_BOT,
            'last_activity_at' => now()->subDays(31),
        ]);

        $recent = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WEBSITE,
            'public_id' => (string) Str::uuid(),
            'status' => AssistantConversation::STATUS_BOT,
            'last_activity_at' => now()->subDays(2),
        ]);

        $inbound = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $expired->id,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'text' => 'old question',
            'status' => AssistantMessage::STATUS_RECEIVED,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
        ]);

        $outbound = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $expired->id,
            'reply_to_message_id' => $inbound->id,
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'message_type' => 'text',
            'text' => 'old answer',
            'status' => AssistantMessage::STATUS_SENT,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
        ]);

        $recentMessage = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $recent->id,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'text' => 'recent question',
            'status' => AssistantMessage::STATUS_RECEIVED,
            'processing_status' => AssistantMessage::PROCESSING_PENDING,
        ]);

        $this->artisan('assistant:prune-conversations')->assertExitCode(0);

        $this->assertDatabaseMissing('assistant_conversations', ['id' => $expired->id]);
        $this->assertDatabaseMissing('assistant_messages', ['id' => $inbound->id]);
        $this->assertDatabaseMissing('assistant_messages', ['id' => $outbound->id]);
        $this->assertDatabaseHas('assistant_conversations', ['id' => $recent->id]);
        $this->assertDatabaseHas('assistant_messages', ['id' => $recentMessage->id]);
    }

    public function test_prune_command_supports_a_safe_pretend_mode(): void
    {
        $center = Center::factory()->create();

        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WEBSITE,
            'public_id' => (string) Str::uuid(),
            'status' => AssistantConversation::STATUS_BOT,
            'last_activity_at' => now()->subDays(40),
        ]);

        $this->artisan('assistant:prune-conversations', ['--pretend' => true])
            ->expectsOutput('Would delete 1 conversations and 0 messages.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('assistant_conversations', ['id' => $conversation->id]);
    }
}
