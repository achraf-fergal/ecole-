<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Center;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\CenterFaq;
use App\Models\CenterUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CenterAdminAssistantController extends Controller
{
    public function faqs(Request $request): JsonResponse
    {
        $center = $this->center($request);

        return response()->json([
            'data' => CenterFaq::query()
                ->forCenter((int) $center->id)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $center = $this->center($request);
        $validated = $request->validate([
            'status' => ['sometimes', 'string', Rule::in([
                AssistantConversation::STATUS_HUMAN_HANDOFF,
                AssistantConversation::STATUS_BOT,
                AssistantConversation::STATUS_CLOSED,
                'all',
            ])],
        ]);

        $status = $validated['status'] ?? AssistantConversation::STATUS_HUMAN_HANDOFF;
        $query = AssistantConversation::query()
            ->where('center_id', $center->id)
            ->withCount('messages');

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $conversations = $query
            ->orderByDesc('last_activity_at')
            ->orderByDesc('id')
            ->paginate(20);

        $latestMessages = AssistantMessage::query()
            ->whereIn('conversation_id', $conversations->getCollection()->pluck('id'))
            ->orderByDesc('id')
            ->get()
            ->unique('conversation_id')
            ->keyBy('conversation_id');

        $data = $conversations->getCollection()->map(function (AssistantConversation $conversation) use ($latestMessages): array {
            $message = $latestMessages->get($conversation->id);

            return [
                'id' => (int) $conversation->id,
                'channel' => $conversation->channel,
                'status' => $conversation->status,
                'locale' => $conversation->locale,
                'contact' => $conversation->external_user_id,
                'last_activity_at' => $conversation->last_activity_at,
                'messages_count' => (int) $conversation->messages_count,
                'last_message' => $message ? [
                    'direction' => $message->direction,
                    'message_type' => $message->message_type,
                    'text' => $message->text,
                    'status' => $message->status,
                    'created_at' => $message->created_at,
                ] : null,
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $conversations->currentPage(),
                'last_page' => $conversations->lastPage(),
                'per_page' => $conversations->perPage(),
                'total' => $conversations->total(),
                'status' => $status,
            ],
        ]);
    }

    public function showConversation(Request $request): JsonResponse
    {
        $center = $this->center($request);
        $conversationId = (string) $request->route('conversation');

        $conversation = AssistantConversation::query()
            ->where('center_id', $center->id)
            ->whereKey($conversationId)
            ->firstOrFail();

        $messages = AssistantMessage::query()
            ->where('center_id', $center->id)
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (AssistantMessage $message): array => [
                'id' => (int) $message->id,
                'direction' => $message->direction,
                'message_type' => $message->message_type,
                'text' => $message->text,
                'status' => $message->status,
                'processing_status' => $message->processing_status,
                'failure_code' => $message->failure_code,
                'created_at' => $message->created_at,
            ]);

        return response()->json([
            'data' => [
                'id' => (int) $conversation->id,
                'channel' => $conversation->channel,
                'status' => $conversation->status,
                'locale' => $conversation->locale,
                'contact' => $conversation->external_user_id,
                'last_activity_at' => $conversation->last_activity_at,
                'service_window_expires_at' => $conversation->service_window_expires_at,
                'messages' => $messages,
            ],
        ]);
    }

    public function updateConversation(Request $request): JsonResponse
    {
        $center = $this->center($request);
        $conversationId = (string) $request->route('conversation');
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([
                AssistantConversation::STATUS_BOT,
                AssistantConversation::STATUS_CLOSED,
            ])],
        ]);

        $conversation = DB::transaction(function () use ($center, $conversationId, $validated): AssistantConversation {
            $record = AssistantConversation::query()
                ->where('center_id', $center->id)
                ->whereKey($conversationId)
                ->lockForUpdate()
                ->firstOrFail();

            $record->update([
                'status' => $validated['status'],
                'last_activity_at' => now(),
            ]);

            return $record->fresh();
        });

        return response()->json([
            'data' => [
                'id' => (int) $conversation->id,
                'status' => $conversation->status,
                'last_activity_at' => $conversation->last_activity_at,
            ],
        ]);
    }

    /**
     * Staff reply from the handoff inbox. WhatsApp replies go through the
     * existing SendWhatsAppMessage job (service-window and conversation
     * state are re-checked there); website replies are stored as sent and
     * delivered to the widget through the polling history endpoint.
     * Replying from bot control takes the conversation over (human_handoff).
     */
    public function storeConversationMessage(Request $request): JsonResponse
    {
        $center = $this->center($request);
        $conversationId = (string) $request->route('conversation');
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $validated = $request->validate([
            'text' => ['required', 'string', 'min:1', 'max:4096'],
        ]);
        $text = trim($validated['text']);

        $result = DB::transaction(function () use ($center, $conversationId, $request, $text): array {
            $conversation = AssistantConversation::query()
                ->where('center_id', $center->id)
                ->whereKey($conversationId)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                $conversation->status === AssistantConversation::STATUS_CLOSED,
                409,
                'This conversation is closed. Reopen it before replying.'
            );

            if ($conversation->status === AssistantConversation::STATUS_BOT) {
                $conversation->update(['status' => AssistantConversation::STATUS_HUMAN_HANDOFF]);
            }

            $isWhatsApp = $conversation->channel === AssistantConversation::CHANNEL_WHATSAPP;

            $message = AssistantMessage::query()->create([
                'center_id' => $center->id,
                'conversation_id' => $conversation->id,
                'direction' => AssistantMessage::DIRECTION_OUTBOUND,
                'message_type' => 'text',
                'text' => $text,
                'status' => $isWhatsApp ? AssistantMessage::STATUS_QUEUED : AssistantMessage::STATUS_SENT,
                'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
                'metadata' => [
                    'answer_status' => AssistantConversation::STATUS_HUMAN_HANDOFF,
                    'source' => 'staff_reply',
                    'sent_by_user_id' => $this->membership($request)?->user_id,
                ],
                'sent_at' => $isWhatsApp ? null : now(),
            ]);

            $conversation->update(['last_activity_at' => now()]);

            return [$conversation->fresh(), $message];
        });

        [$conversation, $message] = $result;

        if ($message->status === AssistantMessage::STATUS_QUEUED) {
            SendWhatsAppMessage::dispatch($message->id)->onQueue('whatsapp')->afterCommit();
        }

        return response()->json([
            'data' => [
                'id' => (int) $message->id,
                'conversation_id' => (int) $conversation->id,
                'conversation_status' => $conversation->status,
                'direction' => $message->direction,
                'message_type' => $message->message_type,
                'text' => $message->text,
                'status' => $message->status,
                'processing_status' => $message->processing_status,
                'failure_code' => $message->failure_code,
                'created_at' => $message->created_at,
            ],
        ], 201);
    }

    public function storeFaq(Request $request): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $validated = $request->validate([
            'locale' => ['required', 'string', 'max:35', 'regex:/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/'],
            'category' => ['nullable', 'string', 'max:80'],
            'question' => ['required', 'string', 'min:5', 'max:500'],
            'answer' => ['required', 'string', 'min:5', 'max:5000'],
            'keywords' => ['nullable', 'array', 'max:20'],
            'keywords.*' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        $faq = CenterFaq::query()->create([
            ...$validated,
            'center_id' => $center->id,
            'keywords' => array_values(array_unique($validated['keywords'] ?? [])),
            'status' => CenterFaq::STATUS_DRAFT,
            'published_at' => null,
            'created_by_user_id' => $this->membership($request)?->user_id,
            'updated_by_user_id' => $this->membership($request)?->user_id,
        ]);

        return response()->json(['data' => $faq], 201);
    }

    public function updateFaq(Request $request, string $faq): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $validated = $request->validate([
            'locale' => ['sometimes', 'required', 'string', 'max:35', 'regex:/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/'],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'question' => ['sometimes', 'required', 'string', 'min:5', 'max:500'],
            'answer' => ['sometimes', 'required', 'string', 'min:5', 'max:5000'],
            'keywords' => ['sometimes', 'nullable', 'array', 'max:20'],
            'keywords.*' => ['required', 'string', 'min:2', 'max:80'],
        ]);

        $record = CenterFaq::query()
            ->forCenter((int) $center->id)
            ->whereKey($faq)
            ->firstOrFail();

        $record->fill($validated);
        if (array_key_exists('keywords', $validated)) {
            $record->keywords = array_values(array_unique($validated['keywords'] ?? []));
        }

        // Any content edit returns a published answer to draft until it is reviewed again.
        $record->status = CenterFaq::STATUS_DRAFT;
        $record->published_at = null;
        $record->updated_by_user_id = $this->membership($request)?->user_id;
        $record->save();

        return response()->json(['data' => $record->fresh()]);
    }

    public function publishFaq(Request $request, string $faq): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        // TEMPORARY PROBE (reverted after diagnosis): report query state.
        try {
            $record = CenterFaq::query()
                ->forCenter((int) $center->id)
                ->whereKey($faq)
                ->firstOrFail();
        } catch (\Throwable) {
            abort(response()->json(['probe' => [
                'faq_param' => $faq,
                'center_id' => $center->id,
                'center_slug' => $center->slug,
                'count_all' => CenterFaq::count(),
                'count_for_center' => CenterFaq::query()->forCenter((int) $center->id)->count(),
                'exists_fc_wherekey' => CenterFaq::query()->forCenter((int) $center->id)->whereKey($faq)->exists(),
                'exists_wherekey' => CenterFaq::query()->whereKey($faq)->exists(),
                'exists_where_id' => CenterFaq::query()->where('id', $faq)->exists(),
            ]], 404));
        }

        $record->update([
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
            'updated_by_user_id' => $this->membership($request)?->user_id,
        ]);

        return response()->json(['data' => $record->fresh()]);
    }

    public function unpublishFaq(Request $request, string $faq): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $record = CenterFaq::query()
            ->forCenter((int) $center->id)
            ->whereKey($faq)
            ->firstOrFail();

        $record->update([
            'status' => CenterFaq::STATUS_DRAFT,
            'published_at' => null,
            'updated_by_user_id' => $this->membership($request)?->user_id,
        ]);

        return response()->json(['data' => $record->fresh()]);
    }

    private function center(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        return $center;
    }

    private function membership(Request $request): ?CenterUser
    {
        $membership = $request->attributes->get('current_membership');

        return $membership instanceof CenterUser ? $membership : null;
    }
}
