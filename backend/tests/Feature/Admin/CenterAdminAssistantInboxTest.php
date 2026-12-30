<?php

namespace Tests\Feature\Admin;

use App\Jobs\SendWhatsAppMessage;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CenterAdminAssistantInboxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_center_admin_can_list_and_read_only_its_own_handoff_conversations(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        [$centerB, $adminB] = $this->createCenterWithRole('center_admin');

        $conversationA = $this->createHandoffConversation($centerA, '212611111111', 'Please call me about the course.');
        $conversationB = $this->createHandoffConversation($centerB, '212622222222', 'I need to speak to a person.');

        $this->getJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/assistant/conversations"))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $conversationA->id)
            ->assertJsonPath('data.0.contact', '212611111111')
            ->assertJsonPath('data.0.last_message.text', 'Please call me about the course.');

        $this->getJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/assistant/conversations/{$conversationA->id}"))
            ->assertOk()
            ->assertJsonPath('data.id', $conversationA->id);

        $this->getJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/assistant/conversations/{$conversationB->id}"))
            ->assertNotFound();

        $this->getJson($this->asUser($adminB, "/api/centers/{$centerB->slug}/admin/assistant/conversations"))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $conversationB->id)
            ->assertJsonPath('data.0.contact', '212622222222');
    }

    public function test_center_admin_can_resolve_or_close_a_handoff_conversation(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $conversation = $this->createHandoffConversation($center, '212633333333', 'I need an employee.');

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/conversations/{$conversation->id}"), [
            'status' => AssistantConversation::STATUS_BOT,
        ])->assertOk()->assertJsonPath('data.status', AssistantConversation::STATUS_BOT);

        $this->assertDatabaseHas('assistant_conversations', [
            'id' => $conversation->id,
            'center_id' => $center->id,
            'status' => AssistantConversation::STATUS_BOT,
        ]);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/conversations/{$conversation->id}"), [
            'status' => AssistantConversation::STATUS_CLOSED,
        ])->assertOk()->assertJsonPath('data.status', AssistantConversation::STATUS_CLOSED);
    }

    public function test_non_admin_center_members_cannot_access_the_assistant_inbox(): void
    {
        [$center] = $this->createCenterWithRole('center_admin');
        $teacher = $this->createCenterWithRole('teacher', $center)[1];

        $this->getJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/assistant/conversations"))
            ->assertForbidden();
    }

    private function createHandoffConversation(Center $center, string $contact, string $message): AssistantConversation
    {
        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
            'external_user_hash' => hash_hmac('sha256', $contact, (string) config('app.key')),
            'external_user_id' => $contact,
            'status' => AssistantConversation::STATUS_HUMAN_HANDOFF,
            'locale' => 'en',
            'last_user_message_at' => now(),
            'service_window_expires_at' => now()->addHours(24),
            'last_activity_at' => now(),
        ]);

        AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'direction' => AssistantMessage::DIRECTION_INBOUND,
            'message_type' => 'text',
            'text' => $message,
            'status' => AssistantMessage::STATUS_RECEIVED,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
        ]);

        return $conversation;
    }

    /** @return array{Center, User} */
    private function createCenterWithRole(string $roleKey, ?Center $center = null): array
    {
        $center ??= Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', $roleKey)->firstOrFail()->id);

        return [$center, $user];
    }

    private function asUser(User $user, string $url): string
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");

        return $url;
    }
}
