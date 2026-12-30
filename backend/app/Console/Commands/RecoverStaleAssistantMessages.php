<?php

namespace App\Console\Commands;

use App\Jobs\ProcessInboundWhatsAppMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use Illuminate\Console\Command;

class RecoverStaleAssistantMessages extends Command
{
    protected $signature = 'assistant:recover-stale-messages {--minutes=10 : Minimum age before a message is considered stuck}';

    protected $description = 'Recover stalled inbound assistant processing and classify ambiguous WhatsApp sends.';

    public function handle(): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $cutoff = now()->subMinutes($minutes);
        $requeued = 0;
        $requeuedPending = 0;
        $requeuedOutbound = 0;
        $unknown = 0;

        // Inbound messages a worker claimed but never finished.
        AssistantMessage::query()
            ->where('direction', AssistantMessage::DIRECTION_INBOUND)
            ->where('processing_status', AssistantMessage::PROCESSING)
            ->where(function ($query) use ($cutoff): void {
                $query->where('processing_started_at', '<=', $cutoff)
                    ->orWhere(function ($inner) use ($cutoff): void {
                        $inner->whereNull('processing_started_at')
                            ->where('created_at', '<=', $cutoff);
                    });
            })
            ->orderBy('id')
            ->chunkById(100, function ($messages) use (&$requeued, $cutoff): void {
                foreach ($messages as $message) {
                    $updated = AssistantMessage::query()
                        ->whereKey($message->id)
                        ->where('direction', AssistantMessage::DIRECTION_INBOUND)
                        ->where('processing_status', AssistantMessage::PROCESSING)
                        ->where(function ($query) use ($cutoff): void {
                            $query->where('processing_started_at', '<=', $cutoff)
                                ->orWhere(function ($inner) use ($cutoff): void {
                                    $inner->whereNull('processing_started_at')
                                        ->where('created_at', '<=', $cutoff);
                                });
                        })
                        ->update([
                            'processing_status' => AssistantMessage::PROCESSING_PENDING,
                            'processing_started_at' => null,
                        ]);

                    if ($updated === 1) {
                        ProcessInboundWhatsAppMessage::dispatch((int) $message->id)->onQueue('whatsapp');
                        $requeued++;
                    }
                }
            });

        // Inbound messages whose queue job was lost before a worker ever
        // claimed them: they sit in "pending" with no processing stamp, so
        // the stale-processing sweep above can never see them. Re-dispatch
        // is safe: the job claims under lock and creates at most one reply
        // per inbound message.
        AssistantMessage::query()
            ->where('direction', AssistantMessage::DIRECTION_INBOUND)
            ->where('processing_status', AssistantMessage::PROCESSING_PENDING)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($messages) use (&$requeuedPending): void {
                foreach ($messages as $message) {
                    ProcessInboundWhatsAppMessage::dispatch((int) $message->id)->onQueue('whatsapp');
                    $requeuedPending++;
                }
            });

        // Outbound WhatsApp replies whose send job was lost while queued.
        // The send job re-checks status, conversation state and the
        // 24-hour service window before calling Meta, so re-dispatching a
        // genuinely queued message cannot duplicate a send; messages in
        // "sending" are never retried automatically (outcome unknown).
        AssistantMessage::query()
            ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)
            ->where('status', AssistantMessage::STATUS_QUEUED)
            ->where('created_at', '<=', $cutoff)
            ->where('updated_at', '<=', $cutoff)
            ->whereHas('conversation', fn ($query) => $query
                ->where('channel', AssistantConversation::CHANNEL_WHATSAPP))
            ->orderBy('id')
            ->chunkById(100, function ($messages) use (&$requeuedOutbound): void {
                foreach ($messages as $message) {
                    SendWhatsAppMessage::dispatch((int) $message->id)->onQueue('whatsapp');
                    $requeuedOutbound++;
                }
            });

        AssistantMessage::query()
            ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)
            ->where('status', AssistantMessage::STATUS_SENDING)
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($messages) use (&$unknown, $cutoff): void {
                foreach ($messages as $message) {
                    $unknown += AssistantMessage::query()
                        ->whereKey($message->id)
                        ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)
                        ->where('status', AssistantMessage::STATUS_SENDING)
                        ->where('updated_at', '<=', $cutoff)
                        ->update([
                            'status' => AssistantMessage::STATUS_UNKNOWN,
                            'failure_code' => 'whatsapp_send_outcome_unknown',
                            'failure_reason' => 'The send worker stopped before the result could be stored. Delivery is unknown; automatic retry is disabled to prevent a duplicate.',
                            'failed_at' => now(),
                        ]);
                }
            });

        $this->info("Re-queued {$requeued} stalled inbound messages, {$requeuedPending} lost inbound messages and {$requeuedOutbound} queued outbound messages, and marked {$unknown} outbound sends as unknown.");

        return self::SUCCESS;
    }
}
