<?php

namespace App\Jobs;

use App\Models\CenterFaq;
use App\Services\Assistant\QdrantHybridKnowledgeRetriever;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class IndexPublicAssistantFaq implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 90, 180];

    public function __construct(public int $faqId) {}

    public function handle(QdrantHybridKnowledgeRetriever $index): void
    {
        $faq = CenterFaq::query()->find($this->faqId);
        if (! $faq) {
            return;
        }

        if (! $faq->isPublished()) {
            $index->removeFaq((int) $faq->center_id, (int) $faq->id);
            CenterFaq::query()->whereKey($faq->id)->update([
                'index_status' => 'not_indexed', 'indexed_at' => null, 'indexing_error' => null,
            ]);

            return;
        }

        if (! $index->isConfigured()) {
            CenterFaq::query()->whereKey($faq->id)->update(['index_status' => 'pending', 'indexing_error' => null]);

            return;
        }

        $text = trim(implode("\n", array_filter([$faq->question, $faq->answer, implode(' ', $faq->keywords ?? [])])));
        $hash = hash('sha256', $text);
        if ($faq->index_status === 'indexed'
            && hash_equals((string) $faq->content_hash, $hash)
            && $faq->embedding_model === config('services.assistant_embeddings.model')) {
            return;
        }

        try {
            $index->indexFaq($faq);
            CenterFaq::query()->whereKey($faq->id)->update([
                'index_status' => 'indexed',
                'content_hash' => $hash,
                'embedding_model' => config('services.assistant_embeddings.model'),
                'embedding_dimension' => (int) config('services.qdrant.vector_size', 3072),
                'indexed_at' => now(),
                'indexing_error' => null,
            ]);
        } catch (Throwable $exception) {
            CenterFaq::query()->whereKey($faq->id)->update([
                'index_status' => 'failed',
                'indexing_error' => $exception instanceof \RuntimeException ? 'provider_or_index_error' : 'unexpected_error',
            ]);
            Log::warning('Public assistant FAQ indexing failed.', [
                'center_id' => $faq->center_id, 'faq_id' => $faq->id, 'exception' => $exception::class,
            ]);
            throw $exception;
        }
    }
}
