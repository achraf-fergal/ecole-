<?php

namespace App\Jobs;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\CenterWhatsAppChannel;
use App\Services\Assistant\WhatsAppCloudApiClient;
use Illuminate\Bus\Queueable;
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

            if (! $channel || ! $currentConversation || ! $currentConversation->serviceWindowIsOpen()) {
                $locked->update([
                    'status' => AssistantMessage::STATUS_SUPPRESSED,
                    'failure_code' => ! $channel ? 'whatsapp_channel_inactive' : 'service_window_closed',
                    'failure_reason' => ! $channel
                        ? 'The WhatsApp channel is not active.'
                        : 'The 24-hour customer service window has expired. A template message is required.',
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
        } catch (Throwable $exception) {
            $message->update([
                'status' => AssistantMessage::STATUS_FAILED,
                'failure_code' => 'whatsapp_send_failed',
                'failure_reason' => 'The message could not be confirmed as sent. It was not retried automatically to avoid duplicates.',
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
