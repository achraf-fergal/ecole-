<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\IndexPublicAssistantFaq;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\CenterUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

    public function metrics(Request $request): JsonResponse
    {
        $center = $this->center($request);
        $since = Carbon::now()->subDays(30);

        $conversations = AssistantConversation::query()->where('center_id', $center->id)->where('created_at', '>=', $since);
        $ai = DB::table('assistant_ai_usages')
            ->join('assistant_conversations', 'assistant_conversations.id', '=', 'assistant_ai_usages.conversation_id')
            ->where('assistant_conversations.center_id', $center->id)
            ->where('assistant_ai_usages.created_at', '>=', $since);
        $toolRows = DB::table('assistant_tool_usages')->where('center_id', $center->id)
            ->where('created_at', '>=', $since)
            ->select('tool')
            ->selectRaw('COUNT(*) as invocations, SUM(CASE WHEN succeeded = 1 THEN 1 ELSE 0 END) as successful, AVG(latency_ms) as average_latency_ms')
            ->groupBy('tool')->orderBy('tool')->get();

        $aiTotals = (clone $ai)
            ->selectRaw('COUNT(*) as requests, SUM(CASE WHEN assistant_ai_usages.status = ? THEN 1 ELSE 0 END) as successful_requests, SUM(CASE WHEN assistant_ai_usages.status != ? THEN 1 ELSE 0 END) as failed_requests, SUM(assistant_ai_usages.input_tokens) as input_tokens, SUM(assistant_ai_usages.output_tokens) as output_tokens, AVG(assistant_ai_usages.latency_ms) as average_latency_ms', ['success', 'success'])
            ->first();

        return response()->json(['data' => [
            'period_days' => 30,
            'conversations' => (clone $conversations)->count(),
            'human_handoffs' => (clone $conversations)->where('status', AssistantConversation::STATUS_HUMAN_HANDOFF)->count(),
            'assistant_messages' => AssistantMessage::query()->where('center_id', $center->id)
                ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)->where('created_at', '>=', $since)->count(),
            'fallback_responses' => AssistantMessage::query()->where('center_id', $center->id)
                ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)->where('created_at', '>=', $since)
                ->where('metadata->answer_status', 'no_verified_match')->count(),
            'gemini' => [
                'requests' => (int) ($aiTotals->requests ?? 0),
                'successful_requests' => (int) ($aiTotals->successful_requests ?? 0),
                'failed_requests' => (int) ($aiTotals->failed_requests ?? 0),
                'input_tokens' => (int) ($aiTotals->input_tokens ?? 0),
                'output_tokens' => (int) ($aiTotals->output_tokens ?? 0),
                'average_latency_ms' => $aiTotals->average_latency_ms === null ? null : (int) round((float) $aiTotals->average_latency_ms),
            ],
            'tools' => $toolRows->map(static fn ($row): array => [
                'tool' => $row->tool,
                'invocations' => (int) $row->invocations,
                'successful' => (int) $row->successful,
                'average_latency_ms' => $row->average_latency_ms === null ? null : (int) round((float) $row->average_latency_ms),
            ])->values(),
            'faq_index' => CenterFaq::query()->forCenter((int) $center->id)->published()
                ->select('index_status')->selectRaw('COUNT(*) as count')->groupBy('index_status')->get()
                ->mapWithKeys(static fn ($row): array => [$row->index_status => (int) $row->count]),
        ]]);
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

    public function publishAllFaqs(Request $request): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $now = now();
        $drafts = CenterFaq::query()
            ->forCenter((int) $center->id)
            ->where('status', CenterFaq::STATUS_DRAFT);
        $faqIds = $drafts->pluck('id');
        $publishedCount = $drafts->update([
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => $now,
            'updated_by_user_id' => $this->membership($request)?->user_id,
            'updated_at' => $now,
        ]);

        foreach ($faqIds as $faqId) {
            IndexPublicAssistantFaq::dispatch((int) $faqId)->afterCommit();
        }

        return response()->json(['data' => ['published_count' => $publishedCount]]);
    }

    public function reindexFaqs(Request $request): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');
        $validated = $request->validate(['failed_only' => ['sometimes', 'boolean']]);

        $query = CenterFaq::query()->forCenter((int) $center->id)->published();
        if (($validated['failed_only'] ?? false) === true || ($validated['failed_only'] ?? null) === '1') {
            $query->where('index_status', 'failed');
        }

        $faqIds = $query->orderBy('id')->pluck('id');
        foreach ($faqIds as $faqId) {
            IndexPublicAssistantFaq::dispatch((int) $faqId)->onQueue('assistant-index')->afterCommit();
        }

        return response()->json(['data' => ['queued_count' => $faqIds->count()]]);
    }

    public function deleteFaq(Request $request, string $centerSlug, string $faq): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        CenterFaq::query()->forCenter((int) $center->id)->whereKey($faq)->firstOrFail()->delete();

        return response()->json(['message' => 'FAQ deleted.']);
    }

    public function updateFaq(Request $request, string $centerSlug, string $faq): JsonResponse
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

    public function publishFaq(Request $request, string $centerSlug, string $faq): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $record = CenterFaq::query()
            ->forCenter((int) $center->id)
            ->whereKey($faq)
            ->firstOrFail();

        $record->update([
            'status' => CenterFaq::STATUS_PUBLISHED,
            'published_at' => now(),
            'updated_by_user_id' => $this->membership($request)?->user_id,
        ]);

        return response()->json(['data' => $record->fresh()]);
    }

    public function unpublishFaq(Request $request, string $centerSlug, string $faq): JsonResponse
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
