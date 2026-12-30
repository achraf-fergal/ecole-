<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Center;
use App\Services\Assistant\AssistantEngine;
use App\Services\Assistant\AssistantHandoffService;
use App\Services\Assistant\AssistantLocaleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PublicAssistantController extends Controller
{
    public function store(
        Request $request,
        Center $center,
        AssistantEngine $engine,
        AssistantLocaleResolver $locales,
        AssistantHandoffService $handoff
    ): JsonResponse {
        abort_unless($center->isActive(), 404);

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:1500'],
            'locale' => ['sometimes', 'string', 'max:35', 'regex:/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/'],
            'conversation_id' => ['nullable', 'uuid'],
        ]);

        $conversation = null;
        $conversationToken = null;
        $cookiePath = "/api/public/centers/{$center->slug}/assistant/messages";

        if (! empty($validated['conversation_id'])) {
            $conversation = AssistantConversation::query()
                ->where('center_id', $center->id)
                ->where('channel', AssistantConversation::CHANNEL_WEBSITE)
                ->where('public_id', $validated['conversation_id'])
                ->first();

            $cookieName = 'ecole_assistant_'.$validated['conversation_id'];
            $providedToken = $request->cookie($cookieName);

            if (
                ! $conversation
                || ! is_string($providedToken)
                || ! is_string($conversation->public_token_hash)
                || ! hash_equals($conversation->public_token_hash, hash('sha256', $providedToken))
            ) {
                return response()->json(['message' => 'Conversation not found.'], 404)
                    ->header('Cache-Control', 'no-store, private');
            }

            $conversationToken = $providedToken;
        } else {
            $conversationToken = bin2hex(random_bytes(32));

            $conversation = AssistantConversation::query()->create([
                'center_id' => $center->id,
                'channel' => AssistantConversation::CHANNEL_WEBSITE,
                'public_id' => (string) Str::uuid(),
                'public_token_hash' => hash('sha256', $conversationToken),
                'locale' => $validated['locale'] ?? $center->default_locale,
                'status' => AssistantConversation::STATUS_BOT,
                'last_activity_at' => now(),
            ]);

            $cookieName = 'ecole_assistant_'.$conversation->public_id;
        }

        $publicId = $conversation->public_id;

        $submission = DB::transaction(function () use ($center, $publicId, $validated, $locales, $handoff): array {
            $conversation = AssistantConversation::query()
                ->where('center_id', $center->id)
                ->where('channel', AssistantConversation::CHANNEL_WEBSITE)
                ->where('public_id', $publicId)
                ->lockForUpdate()
                ->firstOrFail();

            $history = AssistantMessage::query()
                ->where('center_id', $center->id)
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

            $locale = $locales->resolve(
                trim($validated['message']),
                $conversation->locale ?: ($validated['locale'] ?? $center->default_locale)
            );

            $status = $conversation->status;
            $becameHandoff = false;
            if (
                $status === AssistantConversation::STATUS_BOT
                && $handoff->isHandoffRequest(trim($validated['message']))
            ) {
                $status = AssistantConversation::STATUS_HUMAN_HANDOFF;
                $becameHandoff = true;
            }

            $inbound = AssistantMessage::query()->create([
                'center_id' => $center->id,
                'conversation_id' => $conversation->id,
                'direction' => AssistantMessage::DIRECTION_INBOUND,
                'message_type' => 'text',
                'text' => trim($validated['message']),
                'status' => AssistantMessage::STATUS_RECEIVED,
                'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
            ]);

            $conversation->update([
                'locale' => $locale,
                'status' => $status,
                'last_user_message_at' => now(),
                'last_activity_at' => now(),
            ]);

            return [
                'conversation' => $conversation->fresh(),
                'inbound' => $inbound,
                'history' => $history,
                'locale' => $locale,
                'status' => $status,
                'became_handoff' => $becameHandoff,
            ];
        });

        if ($submission['became_handoff']) {
            $handoff->notifyCenterAdmins($center, AssistantConversation::CHANNEL_WEBSITE);
        }

        $conversation = $submission['conversation'];
        $inbound = $submission['inbound'];
        $locale = $submission['locale'];
        $status = $submission['status'];
        $answer = '';
        $answerStatus = $status;
        $sources = [];

        if ($status === AssistantConversation::STATUS_CLOSED) {
            $answer = $handoff->answer($center, $locale, true);
        } elseif ($status === AssistantConversation::STATUS_HUMAN_HANDOFF) {
            $answer = $handoff->answer($center, $locale);
        } else {
            $generated = $engine->answer($center, trim($validated['message']), $locale, $submission['history']);
            $answer = $generated['answer'];
            $answerStatus = $generated['status'];
            $sources = $generated['sources'];
        }

        // Re-check status after generation so a concurrent handoff/close cannot be followed by an AI reply.
        [$outbound, $finalStatus, $finalAnswer, $finalSources] = DB::transaction(function () use (
            $center,
            $conversation,
            $inbound,
            $locale,
            $handoff,
            $answer,
            $answerStatus,
            $sources
        ): array {
            $locked = AssistantConversation::query()
                ->where('center_id', $center->id)
                ->whereKey($conversation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $finalAnswer = $answer;
            $finalStatus = $answerStatus;
            $finalSources = $sources;

            if ($locked->status === AssistantConversation::STATUS_CLOSED) {
                $finalAnswer = $handoff->answer($center, $locale, true);
                $finalStatus = AssistantConversation::STATUS_CLOSED;
                $finalSources = [];
            } elseif ($locked->status === AssistantConversation::STATUS_HUMAN_HANDOFF) {
                $finalAnswer = $handoff->answer($center, $locale);
                $finalStatus = AssistantConversation::STATUS_HUMAN_HANDOFF;
                $finalSources = [];
            }

            $outbound = AssistantMessage::query()->create([
                'center_id' => $center->id,
                'conversation_id' => $locked->id,
                'reply_to_message_id' => $inbound->id,
                'direction' => AssistantMessage::DIRECTION_OUTBOUND,
                'message_type' => 'text',
                'text' => $finalAnswer,
                'status' => AssistantMessage::STATUS_SENT,
                'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
                'metadata' => [
                    'answer_status' => $finalStatus,
                    'sources' => $finalSources,
                ],
                'sent_at' => now(),
            ]);

            $locked->update(['last_activity_at' => now()]);

            return [$outbound, $finalStatus, $finalAnswer, $finalSources];
        });

        return response()->json([
            'data' => [
                'conversation_id' => $conversation->public_id,
                'message_id' => $outbound->id,
                'answer' => $finalAnswer,
                'status' => $finalStatus,
                'sources' => $finalSources,
            ],
        ])->header('Cache-Control', 'no-store, private')
            ->cookie(
                $cookieName,
                $conversationToken,
                60 * 24,
                $cookiePath,
                null,
                app()->environment('production'),
                true,
                false,
                'lax'
            );
    }

    /**
     * Staff replies for the website widget. Ownership uses the same
     * HttpOnly conversation cookie as store(); only messages a staff
     * member sent from the admin inbox are returned, never bot answers
     * the widget already received synchronously.
     */
    public function history(Request $request, Center $center): JsonResponse
    {
        abort_unless($center->isActive(), 404);

        $validated = $request->validate([
            'conversation_id' => ['required', 'uuid'],
            'after' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $conversation = AssistantConversation::query()
            ->where('center_id', $center->id)
            ->where('channel', AssistantConversation::CHANNEL_WEBSITE)
            ->where('public_id', $validated['conversation_id'])
            ->first();

        $providedToken = $request->cookie('ecole_assistant_'.$validated['conversation_id']);

        if (
            ! $conversation
            || ! is_string($providedToken)
            || ! is_string($conversation->public_token_hash)
            || ! hash_equals($conversation->public_token_hash, hash('sha256', $providedToken))
        ) {
            return response()->json(['message' => 'Conversation not found.'], 404)
                ->header('Cache-Control', 'no-store, private');
        }

        $messages = AssistantMessage::query()
            ->where('center_id', $center->id)
            ->where('conversation_id', $conversation->id)
            ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)
            ->where('metadata->source', 'staff_reply')
            ->where('id', '>', (int) ($validated['after'] ?? 0))
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'text', 'created_at'])
            ->map(fn (AssistantMessage $message): array => [
                'id' => (int) $message->id,
                'text' => $message->text,
                'created_at' => $message->created_at,
            ]);

        return response()->json([
            'data' => [
                'conversation_id' => $conversation->public_id,
                'status' => $conversation->status,
                'messages' => $messages,
            ],
        ])->header('Cache-Control', 'no-store, private');
    }
}
