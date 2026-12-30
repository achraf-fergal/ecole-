<?php

namespace Tests\Feature\Admin;

use App\Jobs\IndexPublicAssistantFaq;
use App\Jobs\RemovePublicAssistantFaqFromIndex;
use App\Models\AssistantConversation;
use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\CenterUser;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class CenterAdminAssistantKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_center_admin_can_publish_all_center_drafts_reindex_and_delete_with_queued_index_lifecycle(): void
    {
        $this->seed(RoleSeeder::class);
        Queue::fake();
        [$center, $admin] = $this->createCenterAdmin();
        $foreign = Center::factory()->create();
        $draft = $this->createFaq($center, 'Draft FAQ', CenterFaq::STATUS_DRAFT);
        $foreignDraft = $this->createFaq($foreign, 'Foreign draft', CenterFaq::STATUS_DRAFT);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/faqs/publish-all"))
            ->assertOk()->assertJsonPath('data.published_count', 1);

        $this->assertDatabaseHas('center_faqs', ['id' => $draft->id, 'status' => CenterFaq::STATUS_PUBLISHED]);
        $this->assertDatabaseHas('center_faqs', ['id' => $foreignDraft->id, 'status' => CenterFaq::STATUS_DRAFT]);
        Queue::assertPushed(IndexPublicAssistantFaq::class, static fn (IndexPublicAssistantFaq $job): bool => $job->faqId === $draft->id);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/faqs/reindex"), [])
            ->assertOk()->assertJsonPath('data.queued_count', 1);

        $this->deleteJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/faqs/{$draft->id}"))
            ->assertOk();
        $this->assertDatabaseMissing('center_faqs', ['id' => $draft->id]);
        Queue::assertPushed(RemovePublicAssistantFaqFromIndex::class);
    }

    public function test_metrics_are_scoped_to_the_current_center_and_include_tool_and_model_usage(): void
    {
        $this->seed(RoleSeeder::class);
        [$center, $admin] = $this->createCenterAdmin();
        $foreign = Center::factory()->create();
        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WEBSITE,
            'public_id' => (string) Str::uuid(),
            'status' => AssistantConversation::STATUS_HUMAN_HANDOFF,
        ]);

        DB::table('assistant_ai_usages')->insert([
            'provider' => 'gemini', 'model' => 'gemini-test', 'operation' => 'generate_with_tools',
            'conversation_id' => $conversation->id, 'input_tokens' => 30, 'output_tokens' => 12,
            'latency_ms' => 250, 'status' => 'success', 'created_at' => now(),
        ]);
        DB::table('assistant_tool_usages')->insert([
            'center_id' => $center->id, 'conversation_id' => $conversation->id, 'tool' => 'get_course_price',
            'succeeded' => true, 'latency_ms' => 8, 'created_at' => now(),
        ]);
        DB::table('assistant_tool_usages')->insert([
            'center_id' => $foreign->id, 'conversation_id' => null, 'tool' => 'search_center_knowledge',
            'succeeded' => false, 'latency_ms' => 20, 'created_at' => now(),
        ]);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/metrics"))
            ->assertOk()
            ->assertJsonPath('data.human_handoffs', 1)
            ->assertJsonPath('data.gemini.requests', 1)
            ->assertJsonPath('data.gemini.input_tokens', 30)
            ->assertJsonPath('data.tools.0.tool', 'get_course_price')
            ->assertJsonPath('data.tools.0.invocations', 1)
            ->assertJsonCount(1, 'data.tools');
    }

    private function createFaq(Center $center, string $question, string $status): CenterFaq
    {
        return CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => $question,
            'answer' => 'This is a public answer.',
            'status' => $status,
            'published_at' => $status === CenterFaq::STATUS_PUBLISHED ? now() : null,
        ]);
    }

    private function createCenterAdmin(): array
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active']);
        $membership->roles()->attach(Role::query()->where('key', 'center_admin')->valueOrFail('id'));

        return [$center, $user];
    }

    private function asUser(User $user, string $url): string
    {
        $this->withHeader('Authorization', 'Bearer '.auth('api')->login($user));

        return $url;
    }
}
