<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Center;
use App\Services\Assistant\AssistantEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PublicAssistantController extends Controller
{
    public function store(Request $request, Center $center, AssistantEngine $engine): JsonResponse
    {
        abort_unless($center->isActive(), 404);

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:1500'],
            'locale' => ['sometimes', 'string', 'max:35', 'regex:/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/'],
            'conversation_id' => ['nullable', 'uuid'],
        ]);

        $conversation = null;

        if (! empty($validated['conversation_id'])) {
            $conversation = AssistantConversation::query()
                ->where('center_id', $center->id)
                ->where('channel', AssistantConversation::CHANNEL_WEBSITE)
                ->where('public_id', $validated['conversation_id'])
                ->first();
        }

        if (! $conversation) {
            $conversation = AssistantConversation::query()->create([
                'center_id' => $center->id,
                'channel' => AssistantConversation::CHANNEL_WEBSITE,
                'public_id' => (string) Str::uuid(),
                'locale' => $validated['locale'] ?? $center->default_locale,
                'status' => AssistantConversation::STATUS_BOT,
                'last_activity_at' => now(),
            ]);
        }

        $history = AssistantMessage::query()
            ->where('conversation_id', $conversation->id)
            ->latest('id')
            ->limit(6)
            ->get(['direction', 'text'])
            ->reverse()
            ->map(fn (AssistantMessage $message): array => [
                'direction' => $message->direction,
                'text' => $message->text,
            ])
            ->values()
            ->all();

        $inbound = DB::transaction(function () use ($center, $conversation, $validated): AssistantMessage {
            $message = AssistantMessage::query()->create([
                'center_id' => $center->id,
                'conversation_id' => $conversation->id,
                'direction' => AssistantMessage::DIRECTION_INBOUND,
                'message_type' => 'text',
                'text' => trim($validated['message']),
                'status' => AssistantMessage::STATUS_RECEIVED,
                'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
            ]);

            $conversation->update([
                'locale' => $validated['locale'] ?? $conversation->locale ?? $center->default_locale,
                'last_user_message_at' => now(),
                'last_activity_at' => now(),
            ]);

            return $message;
        });

        $locale = $validated['locale'] ?? $conversation->locale ?? $center->default_locale;
        $answer = $engine->answer($center, trim($validated['message']), $locale, $history);

        $outbound = AssistantMessage::query()->create([
            'center_id' => $center->id,
            'conversation_id' => $conversation->id,
            'reply_to_message_id' => $inbound->id,
            'direction' => AssistantMessage::DIRECTION_OUTBOUND,
            'message_type' => 'text',
            'text' => $answer['answer'],
            'status' => AssistantMessage::STATUS_SENT,
            'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
            'metadata' => [
                'answer_status' => $answer['status'],
                'sources' => $answer['sources'],
            ],
            'sent_at' => now(),
        ]);

        $conversation->update(['last_activity_at' => now()]);

        return response()->json([
            'data' => [
                'conversation_id' => $conversation->public_id,
                'message_id' => $outbound->id,
                'answer' => $answer['answer'],
                'status' => $answer['status'],
                'sources' => $answer['sources'],
            ],
        ]);
    }
}
