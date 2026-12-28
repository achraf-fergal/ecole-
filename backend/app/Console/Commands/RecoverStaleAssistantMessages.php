<?php

namespace App\\Console\\Commands;

use App\\Jobs\\ProcessInboundWhatsAppMessage;
use App\\Models\\AssistantMessage;
use Illuminate\\Console\\Command;

class RecoverStaleAssistantMessages extends Command
{
    protected $signature = 'assistant:recover-stale-messages {--minutes=10 : Minimum age before a message is considered stuck}';

    protected $description = 'Recover stalled inbound assistant processing and classify ambiguous WhatsApp sends.';

    public function handle(): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $cutoff = now()->subMinutes($minutes);
        $requeued = 0;
        $unknown = 0;

        AssistantMessage::query()
            ->where('direction', AssistantMessage::DIRECTION_INBOUND)
            ->where('processing_status', AssistantMessage::PROCESSING)
            ->whereNotNull('processing_started_at')
            ->where('processing_started_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($messages) use (&$requeued): void {
                foreach ($messages as $message) {
                    $updated = AssistantMessage::query()
                        ->whereKey($message->id)
                        ->where('direction', AssistantMessage::DIRECTION_INBOUND)
                        ->where('processing_status', AssistantMessage::PROCESSING)
                        ->where('processing_started_at', '<=', now()->subMinutes(max(1, (int) $this->option('minutes'))))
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

        AssistantMessage::query()
            ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)
            ->where('status', AssistantMessage::STATUS_SENDING)
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($messages) use (&$unknown): void {
                foreach ($messages as $message) {
                    $unknown += AssistantMessage::query()
                        ->whereKey($message->id)
                        ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)
                        ->where('status', AssistantMessage::STATUS_SENDING)
                        ->where('updated_at', '<=', now()->subMinutes(max(1, (int) $this->option('minutes'))))
                        ->update([
                            'status' => AssistantMessage::STATUS_UNKNOWN,
                            'failure_code' => 'whatsapp_send_outcome_unknown',
                            'failure_reason' => 'The send worker stopped before the result could be stored. Delivery is unknown; automatic retry is disabled to prevent a duplicate.',
                            'failed_at' => now(),
                        ]);
                }
            });

        $this->info("Re-queued {$requeued} stalled inbound messages and marked {$unknown} outbound sends as unknown.");

        return self::SUCCESS;
    }
}
