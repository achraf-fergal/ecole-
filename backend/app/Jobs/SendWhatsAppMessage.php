<?php

namespace App\Jobs;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\CenterWhatsAppChannel;
use App\Services\Assistant\WhatsAppCloudApiClient;
use App\Services\Assistant\WhatsAppSendOutcomeUnknown;
use Illuminate\Bus\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // An ambiguous network timeout must not cause an automatic duplicate send.
    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(
        public readonly int $messageId,
    ) {}

    public function handle(WhatsAppCloudApiClient $client): void
    {
        $message = AssistantMessage::query()
            ->with(['conversation.center'])
            ->find($this->messageId);

        if (! $message || $message->direction !== AssistantMessage::DIRECTION_OUTBOUND) {
            return;
        }

        $conversation = $message->conversation;
        $center = $conversation?->center;

        if (! $conversation || ! $center) {
            return;
        }

        $channel = CenterWhatsAppChannel::query()
            ->where('center_id', $center->id)
            ->where('status', CenterWhatsAppChannel::STATUS_ACTIVE)
            ->whereNotNull('registered_at')
            ->whereNotNull('verified_at')
            ->whereNotNull('subscribed_at')
            ->whereNotNull('webhook_setup_confirmed_at')
            ->where('subscribed_app_id', (string) config('services.whatsapp.app_id'))
            ->first();

        $canSend = DB::transaction(function () use ($message, $conversation, $channel): bool {
            $locked = AssistantMessage::query()->whereKey($message->id)->lockForUpdate()->first();
            $currentConversation = AssistantConversation::query()
                ->whereKey($conversation->id)
                ->lockForUpdate()
                ->first();

            if (! $locked || $locked->status !== AssistantMessage::STATUS_QUEUED) {
                return false;
            }

            if (! $channel || ! $currentConversation) {
                $locked->update([
                    'status' => AssistantMessage::STATUS_SUPPRESSED,
                    'failure_code' => 'whatsapp_channel_inactive',
                    'failure_reason' => 'The WhatsApp channel or conversation is not available.',
                ]);

                return false;
            }

            $answerStatus = data_get($locked->metadata, 'answer_status');
            $expectedConversationStatus = match ($answerStatus) {
                AssistantConversation::STATUS_HUMAN_HANDOFF => AssistantConversation::STATUS_HUMAN_HANDOFF,
                AssistantConversation::STATUS_CLOSED => AssistantConversation::STATUS_CLOSED,
                default => AssistantConversation::STATUS_BOT,
            };

            if ($currentConversation->status !== $expectedConversationStatus) {
                $locked->update([
                    'status' => AssistantMessage::STATUS_SUPPRESSED,
                    'failure_code' => 'conversation_not_bot_controlled',
                    'failure_reason' => 'The conversation was handed to a human or closed before the queued assistant reply could be sent.',
                ]);

                return false;
            }

            if (! $currentConversation->serviceWindowIsOpen()) {
                $locked->update([
                    'status' => AssistantMessage::STATUS_SUPPRESSED,
                    'failure_code' => 'service_window_closed',
                    'failure_reason' => 'The 24-hour customer service window has expired. A template message is required.',
                ]);

                return false;
            }

            $locked->update(['status' => AssistantMessage::STATUS_SENDING]);

            return true;
        });

        if (! $canSend) {
            return;
        }

        try {
            $recipient = (string) $conversation->external_user_id;
            $result = $client->sendTextMessage($channel, $recipient, (string) $message->text);

            $message->update([
                'provider_message_id' => $result['message_id'],
                'status' => AssistantMessage::STATUS_SENT,
                'sent_at' => now(),
                'failure_code' => null,
                'failure_reason' => null,
            ]);
        } catch (ConnectionException|WhatsAppSendOutcomeUnknown $exception) {
            // The request may have reached Meta before the connection timed out.
            // Keep the outcome unknown and never retry automatically.
            $message->update([
                'status' => AssistantMessage::STATUS_UNKNOWN,
                'failure_code' => 'whatsapp_send_outcome_unknown',
                'failure_reason' => 'The connection ended before Meta delivery could be confirmed. Do not retry automatically because Meta may already have accepted the message.',
                'failed_at' => now(),
            ]);

            Log::warning('WhatsApp assistant message send outcome is unknown.', [
                'center_id' => $center->id,
                'message_id' => $message->id,
                'exception' => $exception::class,
            ]);
        } catch (Throwable $exception) {
            $message->update([
                'status' => AssistantMessage::STATUS_FAILED,
                'failure_code' => 'whatsapp_send_failed',
                'failure_reason' => 'Meta returned an unsuccessful response. The message was not retried automatically.',
                'failed_at' => now(),
            ]);

            Log::warning('WhatsApp assistant message send failed.', [
                'center_id' => $center->id,
                'message_id' => $message->id,
                'exception' => $exception::class,
            ]);
        }
    }
}
