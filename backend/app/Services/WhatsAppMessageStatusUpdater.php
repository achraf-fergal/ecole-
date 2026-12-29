<?php

namespace App\Services;

use App\Models\AssistantMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppMessageStatusUpdater
{
    /**
     * Apply a Meta status update.
     *
     * Returns false only when the provider message id has not been persisted yet,
     * allowing the webhook handler to schedule a short reconciliation retry.
     */
    public function apply(array $status): bool
    {
        $providerMessageId = $status['id'] ?? null;
        $newStatus = $status['status'] ?? null;

        if (! is_string($providerMessageId) || $providerMessageId === '' || ! is_string($newStatus)) {
            return true;
        }

        return DB::transaction(function () use ($providerMessageId, $newStatus, $status): bool {
            $message = AssistantMessage::query()
                ->where('provider_message_id', $providerMessageId)
                ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)
                ->lockForUpdate()
                ->first();

            if (! $message) {
                return false;
            }

            $timestamp = isset($status['timestamp']) && ctype_digit((string) $status['timestamp'])
                ? CarbonImmutable::createFromTimestampUTC((int) $status['timestamp'])
                : CarbonImmutable::now('UTC');

            $rank = [
                AssistantMessage::STATUS_SENT => 1,
                AssistantMessage::STATUS_DELIVERED => 2,
                AssistantMessage::STATUS_READ => 3,
            ];

            if ($newStatus === 'failed') {
                if (in_array($message->status, [
                    AssistantMessage::STATUS_DELIVERED,
                    AssistantMessage::STATUS_READ,
                    AssistantMessage::STATUS_FAILED,
                    AssistantMessage::STATUS_SUPPRESSED,
                ], true)) {
                    return true;
                }

                $error = $status['errors'][0] ?? [];

                $message->update([
                    'status' => AssistantMessage::STATUS_FAILED,
                    'failure_code' => isset($error['code']) ? (string) $error['code'] : null,
                    'failure_reason' => isset($error['title'])
                        ? Str::limit((string) $error['title'], 500)
                        : 'Meta reported a delivery failure.',
                    'failed_at' => $timestamp,
                ]);

                return true;
            }

            if (
                ! isset($rank[$newStatus])
                || in_array($message->status, [
                    AssistantMessage::STATUS_FAILED,
                    AssistantMessage::STATUS_SUPPRESSED,
                ], true)
                || ($rank[$message->status] ?? 0) >= $rank[$newStatus]
            ) {
                return true;
            }

            $updates = ['status' => $newStatus];

            if ($newStatus === AssistantMessage::STATUS_DELIVERED) {
                $updates['delivered_at'] = $message->delivered_at ?? $timestamp;
            } elseif ($newStatus === AssistantMessage::STATUS_READ) {
                $updates['delivered_at'] = $message->delivered_at ?? $timestamp;
                $updates['read_at'] = $message->read_at ?? $timestamp;
            } else {
                $updates['sent_at'] = $message->sent_at ?? $timestamp;
            }

            $message->update($updates);

            return true;
        });
    }
}
