<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInboundWhatsAppMessage;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\CenterWhatsAppChannel;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $verifyToken = (string) config('services.whatsapp.webhook_verify_token');

        abort_unless($verifyToken !== '', 503, 'WhatsApp webhook verification is not configured.');

        // PHP normalizes dots in query parameter names to underscores.
        // Meta sends hub.mode, hub.verify_token and hub.challenge.
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        abort_unless(
            $mode === 'subscribe'
                && is_string($token)
                && hash_equals($verifyToken, $token)
                && is_string($challenge),
            403,
            'WhatsApp webhook verification failed.'
        );

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request): JsonResponse
    {
        $appSecret = (string) config('services.whatsapp.app_secret');
        abort_unless($appSecret !== '', 503, 'WhatsApp webhook signature verification is not configured.');

        $signature = $request->header('X-Hub-Signature-256');
        abort_unless($this->hasValidSignature($signature, $request->getContent(), $appSecret), 401, 'Invalid webhook signature.');

        try {
            $payload = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return response()->json(['message' => 'Invalid JSON payload.'], 400);
        }

        if (! is_array($payload) || ($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return response()->json(['message' => 'Webhook received.']);
        }

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;

                if (! is_string($phoneNumberId) || $phoneNumberId === '') {
                    continue;
                }

                $wabaId = $entry['id'] ?? null;
                if (! is_string($wabaId) || $wabaId === '') {
                    continue;
                }

                $channel = CenterWhatsAppChannel::query()
                    ->where('waba_id', $wabaId)
                    ->where('phone_number_id', $phoneNumberId)
                    ->where('status', CenterWhatsAppChannel::STATUS_ACTIVE)
                    ->whereNotNull('registered_at')
                    ->whereNotNull('verified_at')
                    ->whereNotNull('subscribed_at')
                    ->whereNotNull('webhook_setup_confirmed_at')
                    ->where('subscribed_app_id', (string) config('services.whatsapp.app_id'))
                    ->first();

                if (! $channel) {
                    continue;
                }

                foreach ($value['messages'] ?? [] as $message) {
                    $this->storeInboundMessage($channel, $message, $value['contacts'] ?? []);
                }

                foreach ($value['statuses'] ?? [] as $status) {
                    $this->updateOutboundStatus($status);
                }
            }
        }

        return response()->json(['message' => 'Webhook received.']);
    }

    private function hasValidSignature(?string $signature, string $rawBody, string $secret): bool
    {
        if (! is_string($signature) || preg_match('/^sha256=([a-f0-9]{64})$/iD', $signature, $matches) !== 1) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, strtolower($matches[1]));
    }

    private function storeInboundMessage(CenterWhatsAppChannel $channel, array $message, array $contacts): void
    {
        $providerMessageId = $message['id'] ?? null;
        $externalUserId = $message['from']
            ?? $message['user_id']
            ?? $message['from_user_id']
            ?? ($contacts[0]['wa_id'] ?? null);

        if (! is_string($providerMessageId) || $providerMessageId === ''
            || ! is_string($externalUserId) || $externalUserId === '') {
            return;
        }

        $timestamp = isset($message['timestamp']) && ctype_digit((string) $message['timestamp'])
            ? CarbonImmutable::createFromTimestampUTC((int) $message['timestamp'])
            : now('UTC');

        try {
            DB::transaction(function () use ($channel, $message, $providerMessageId, $externalUserId, $timestamp): void {
                $externalHash = hash_hmac('sha256', $externalUserId, (string) config('app.key'));
                $conversation = AssistantConversation::query()
                    ->where('center_id', $channel->center_id)
                    ->where('channel', AssistantConversation::CHANNEL_WHATSAPP)
                    ->where('external_user_hash', $externalHash)
                    ->lockForUpdate()
                    ->first();

                if (! $conversation) {
                    try {
                        $conversation = AssistantConversation::query()->create([
                            'center_id' => $channel->center_id,
                            'channel' => AssistantConversation::CHANNEL_WHATSAPP,
                            'external_user_hash' => $externalHash,
                            'external_user_id' => $externalUserId,
                            'status' => AssistantConversation::STATUS_BOT,
                            'last_activity_at' => $timestamp,
                        ]);
                    } catch (QueryException) {
                        $conversation = AssistantConversation::query()
                            ->where('center_id', $channel->center_id)
                            ->where('channel', AssistantConversation::CHANNEL_WHATSAPP)
                            ->where('external_user_hash', $externalHash)
                            ->lockForUpdate()
                            ->firstOrFail();
                    }
                }

                $existing = AssistantMessage::query()
                    ->where('provider_message_id', $providerMessageId)
                    ->exists();

                if ($existing) {
                    return;
                }

                $type = is_string($message['type'] ?? null) ? $message['type'] : 'unknown';
                $text = $type === 'text' && is_string($message['text']['body'] ?? null)
                    ? trim($message['text']['body'])
                    : null;

                $inbound = AssistantMessage::query()->create([
                    'center_id' => $channel->center_id,
                    'conversation_id' => $conversation->id,
                    'direction' => AssistantMessage::DIRECTION_INBOUND,
                    'message_type' => substr($type, 0, 24),
                    'text' => $text,
                    'provider_message_id' => $providerMessageId,
                    'status' => AssistantMessage::STATUS_RECEIVED,
                    'processing_status' => AssistantMessage::PROCESSING_PENDING,
                ]);

                $conversationUpdates = [];

                if (
                    $conversation->last_user_message_at === null
                    || $timestamp->greaterThan($conversation->last_user_message_at)
                ) {
                    $conversationUpdates['last_user_message_at'] = $timestamp;
                    $conversationUpdates['service_window_expires_at'] = $timestamp->addHours(24);
                }

                if (
                    $conversation->last_activity_at === null
                    || $timestamp->greaterThan($conversation->last_activity_at)
                ) {
                    $conversationUpdates['last_activity_at'] = $timestamp;
                }

                if ($conversationUpdates !== []) {
                    $conversation->update($conversationUpdates);
                }

                ProcessInboundWhatsAppMessage::dispatch($inbound->id)->onQueue('whatsapp')->afterCommit();
            });
        } catch (QueryException $exception) {
            // A concurrent delivery may have inserted the same provider message ID.
            if (! AssistantMessage::query()->where('provider_message_id', $providerMessageId)->exists()) {
                throw $exception;
            }
        }
    }

    private function updateOutboundStatus(array $status): void
    {
        $providerMessageId = $status['id'] ?? null;
        $newStatus = $status['status'] ?? null;

        if (! is_string($providerMessageId) || ! is_string($newStatus)) {
            return;
        }

        $timestamp = isset($status['timestamp']) && ctype_digit((string) $status['timestamp'])
            ? CarbonImmutable::createFromTimestampUTC((int) $status['timestamp'])
            : now('UTC');

        DB::transaction(function () use ($providerMessageId, $newStatus, $status, $timestamp): void {
            // Serialize delivery callbacks so a delayed "sent" event cannot overwrite "read".
            $message = AssistantMessage::query()
                ->where('provider_message_id', $providerMessageId)
                ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)
                ->lockForUpdate()
                ->first();

            if (! $message) {
                return;
            }

            $rank = [
                AssistantMessage::STATUS_SENT => 1,
                AssistantMessage::STATUS_DELIVERED => 2,
                AssistantMessage::STATUS_READ => 3,
            ];

            if ($newStatus === 'failed') {
                if (in_array($message->status, [
                    AssistantMessage::STATUS_DELIVERED,
                    AssistantMessage::STATUS_READ,
                ], true)) {
                    return;
                }

                $error = $status['errors'][0] ?? [];

                $message->update([
                    'status' => AssistantMessage::STATUS_FAILED,
                    'failure_code' => isset($error['code']) ? (string) $error['code'] : null,
                    'failure_reason' => isset($error['title']) ? Str::limit((string) $error['title'], 500) : 'Meta reported a delivery failure.',
                    'failed_at' => $timestamp,
                ]);

                return;
            }

            if (
                ! isset($rank[$newStatus])
                || in_array($message->status, [AssistantMessage::STATUS_FAILED, AssistantMessage::STATUS_SUPPRESSED], true)
                || ($rank[$message->status] ?? 0) >= $rank[$newStatus]
            ) {
                return;
            }

            $updates = ['status' => $newStatus];

            if ($newStatus === AssistantMessage::STATUS_DELIVERED) {
                $updates['delivered_at'] = $timestamp;
            } elseif ($newStatus === AssistantMessage::STATUS_READ) {
                $updates['delivered_at'] = $message->delivered_at ?? $timestamp;
                $updates['read_at'] = $timestamp;
            } else {
                $updates['sent_at'] = $message->sent_at ?? $timestamp;
            }

            $message->update($updates);
        });
    }
}
