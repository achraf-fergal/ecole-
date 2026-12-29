<?php

namespace App\Jobs;

use App\Services\WhatsAppMessageStatusUpdater;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessWhatsAppMessageStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public int $timeout = 15;

    public array $backoff = [2, 5, 10, 20, 30];

    public function __construct(public array $status)
    {
        $this->onQueue('whatsapp');
    }

    public function handle(WhatsAppMessageStatusUpdater $updater): void
    {
        if ($updater->apply($this->status)) {
            return;
        }

        // A synchronous queue cannot wait for the send job to persist its provider id.
        // Fail the webhook request so Meta can retry instead of silently losing status.
        if ($this->job === null) {
            throw new \RuntimeException('Unmatched WhatsApp status requires an asynchronous queue.');
        }

        if ($this->attempts() >= $this->tries) {
            Log::warning('WhatsApp status could not be matched after reconciliation retries.', [
                'provider_message_id' => $this->status['id'] ?? null,
                'status' => $this->status['status'] ?? null,
            ]);

            return;
        }

        $backoffIndex = min(max($this->attempts() - 1, 0), count($this->backoff) - 1);
        $this->release($this->backoff[$backoffIndex]);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('WhatsApp status reconciliation job failed.', [
            'provider_message_id' => $this->status['id'] ?? null,
            'status' => $this->status['status'] ?? null,
            'exception' => $exception::class,
        ]);
    }
}
