<?php

namespace Tests\Feature\Assistant;

use App\Models\AssistantConversation;
use App\Models\Center;
use App\Services\Assistant\AssistantConversationMemory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssistantConversationMemoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_keeps_only_structured_public_course_and_locale_state(): void
    {
        $center = Center::factory()->create();
        $conversation = AssistantConversation::query()->create([
            'center_id' => $center->id,
            'channel' => AssistantConversation::CHANNEL_WEBSITE,
            'public_id' => (string) Str::uuid(),
            'status' => AssistantConversation::STATUS_BOT,
        ]);
        $memory = app(AssistantConversationMemory::class);

        $memory->record((int) $conversation->id, 'en', [[
            'type' => 'course', 'id' => 12, 'slug' => 'english-a1', 'label' => 'English A1',
        ]]);
        $memory->record((int) $conversation->id, 'en', [[
            'type' => 'faq', 'id' => 4, 'label' => 'Registration policy',
        ]]);
        $conversation->refresh();
        $history = $memory->withState($conversation, [['direction' => 'inbound', 'text' => 'How much is it?']]);

        $this->assertSame('english-a1', $conversation->structured_state['active_course']['slug']);
        $this->assertSame('en', $conversation->structured_state['locale']);
        $this->assertSame('Recent verified public topics: English A1; Registration policy', $conversation->structured_state['rolling_summary']);
        $this->assertSame('memory', $history[0]['direction']);
        $this->assertStringNotContainsString('How much is it?', json_encode($conversation->structured_state));
    }
}
