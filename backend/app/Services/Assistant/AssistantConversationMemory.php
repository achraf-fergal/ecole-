<?php

namespace App\Services\Assistant;

use App\Models\AssistantConversation;
use Illuminate\Support\Facades\DB;

/** Stores only small public conversation state; never student records or raw message history. */
class AssistantConversationMemory
{
    /** @param array<int, array{direction:string,text:string|null}> $history */
    public function withState(AssistantConversation $conversation, array $history): array
    {
        $state = $conversation->structured_state ?? [];
        if ($state !== []) {
            array_unshift($history, [
                'direction' => 'memory',
                'text' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ]);
        }

        return $history;
    }

    /** @param array<int, array<string, mixed>> $sources */
    public function record(int $conversationId, string $locale, array $sources): void
    {
        DB::transaction(function () use ($conversationId, $locale, $sources): void {
            $conversation = AssistantConversation::query()->whereKey($conversationId)->lockForUpdate()->first();
            if (! $conversation) {
                return;
            }

            $state = $conversation->structured_state ?? [];
            $state['locale'] = mb_substr($locale, 0, 35);
            foreach ($sources as $source) {
                if (($source['type'] ?? null) === 'course' && is_string($source['slug'] ?? null)) {
                    $state['active_course'] = [
                        'id' => is_numeric($source['id'] ?? null) ? (int) $source['id'] : null,
                        'slug' => mb_substr($source['slug'], 0, 160),
                        'label' => mb_substr((string) ($source['label'] ?? ''), 0, 200),
                    ];
                    break;
                }
            }

            $newTopics = collect($sources)
                ->map(static fn (array $source): mixed => $source['label'] ?? null)
                ->filter(static fn (mixed $label): bool => is_string($label) && trim($label) !== '')
                ->map(static fn (string $label): string => mb_substr(trim($label), 0, 160))
                ->unique()->values();
            $topics = collect($state['recent_public_topics'] ?? [])
                ->filter(static fn (mixed $label): bool => is_string($label) && trim($label) !== '')
                ->merge($newTopics)->unique()->values()->all();
            $topics = array_slice($topics, -5);
            if ($newTopics->isNotEmpty()) {
                $state['recent_public_topics'] = $topics;
                $state['rolling_summary'] = mb_substr('Recent verified public topics: '.implode('; ', $topics), 0, 600);
            }

            $conversation->update(['structured_state' => $state, 'memory_updated_at' => now()]);
        });
    }
}
