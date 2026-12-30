<?php

namespace App\Jobs;

use App\Services\Assistant\QdrantHybridKnowledgeRetriever;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RemovePublicAssistantFaqFromIndex implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public array $backoff = [10, 30, 90, 180];

    public function __construct(public int $centerId, public int $faqId) {}

    public function handle(QdrantHybridKnowledgeRetriever $index): void
    {
        $index->removeFaq($this->centerId, $this->faqId);
    }
}
