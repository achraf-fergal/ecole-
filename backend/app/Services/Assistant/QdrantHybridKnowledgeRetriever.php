<?php

namespace App\Services\Assistant;

use App\Models\Center;
use App\Models\CenterFaq;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Qdrant dense retrieval fused with a multilingual SQL BM25 leg. */
class QdrantHybridKnowledgeRetriever
{
    public function __construct(private GeminiEmbeddingProvider $embeddings, private AssistantTextNormalizer $normalizer) {}

    public function isConfigured(): bool
    {
        return filled(config('services.qdrant.url')) && filled(config('services.gemini.api_key'));
    }

    public function indexFaq(CenterFaq $faq): void
    {
        if (! $faq->isPublished()) {
            $this->removeFaq((int) $faq->center_id, (int) $faq->id);

            return;
        }

        $text = trim(implode("\n", array_filter([$faq->question, $faq->answer, implode(' ', $faq->keywords ?? [])])));
        $vector = $this->embeddings->embed($text, 'RETRIEVAL_DOCUMENT');
        $this->ensureCollection(count($vector));
        $this->request('PUT', $this->collectionPath().'/points?wait=true', [
            'points' => [[
                'id' => (int) $faq->id,
                'vector' => ['dense' => $vector],
                'payload' => [
                    'center_id' => (int) $faq->center_id,
                    'source_type' => 'faq',
                    'source_id' => (int) $faq->id,
                    'locale' => $faq->locale,
                    'published' => true,
                    'question' => $faq->question,
                    'keywords' => $faq->keywords ?? [],
                    'text_hash' => hash('sha256', $text),
                    'embedding_model' => config('services.assistant_embeddings.model'),
                    'source_version' => $faq->updated_at?->toIso8601String(),
                ],
            ]],
        ]);
    }

    public function removeFaq(int $centerId, int $faqId): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        $this->request('POST', $this->collectionPath().'/points/delete?wait=true', [
            'filter' => ['must' => [
                ['key' => 'center_id', 'match' => ['value' => $centerId]],
                ['key' => 'source_id', 'match' => ['value' => $faqId]],
                ['key' => 'source_type', 'match' => ['value' => 'faq']],
            ]],
        ]);
    }

    /** @return array<int, array{id:int,locale:string,question:string,answer:string,score:float}> */
    public function search(Center $center, string $query, string $locale, int $limit = 6): array
    {
        $startedAt = microtime(true);
        $rows = CenterFaq::query()->forCenter((int) $center->id)->published()
            ->whereIn('locale', array_unique([$locale, explode('-', $locale)[0], $center->default_locale]))
            ->get(['id', 'locale', 'question', 'answer', 'keywords']);
        if ($rows->isEmpty()) {
            return [];
        }

        $bm25 = $this->bm25($query, $rows->all());
        $dense = [];
        if ($this->isConfigured()) {
            try {
                $vector = $this->embeddings->embed($query, 'RETRIEVAL_QUERY');
                $result = $this->request('POST', $this->collectionPath().'/points/query', [
                    'query' => $vector,
                    'using' => 'dense',
                    'limit' => 20,
                    'with_payload' => true,
                    'filter' => ['must' => [
                        ['key' => 'center_id', 'match' => ['value' => (int) $center->id]],
                        ['key' => 'source_type', 'match' => ['value' => 'faq']],
                        ['key' => 'published', 'match' => ['value' => true]],
                    ]],
                ]);
                foreach ($result['result']['points'] ?? [] as $point) {
                    if (is_numeric($point['payload']['source_id'] ?? null)) {
                        $dense[] = (int) $point['payload']['source_id'];
                    }
                }
            } catch (Throwable $exception) {
                Log::warning('Public assistant dense retrieval failed; using lexical retrieval.', [
                    'center_id' => $center->id, 'exception' => $exception::class,
                ]);
            }
        }

        $ranks = [];
        foreach ([$dense, array_column($bm25, 'id')] as $rankedIds) {
            foreach ($rankedIds as $rank => $id) {
                $ranks[$id] = ($ranks[$id] ?? 0.0) + 1 / (60 + $rank + 1);
            }
        }
        $verified = $rows->keyBy('id');
        arsort($ranks);

        $results = collect($ranks)->take(max(1, min(20, $limit)))->map(function (float $score, int|string $id) use ($verified): ?array {
            $faq = $verified->get((int) $id);

            return $faq ? [
                'id' => (int) $faq->id, 'locale' => $faq->locale, 'question' => $faq->question,
                'answer' => $faq->answer, 'score' => $score,
            ] : null;
        })->filter()->values()->all();

        Log::info('Public assistant knowledge retrieval completed.', [
            'center_id' => $center->id,
            'published_faq_count' => $rows->count(),
            'dense_candidate_count' => count($dense),
            'lexical_candidate_count' => count($bm25),
            'result_count' => count($results),
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return $results;
    }

    /** @param array<int, CenterFaq> $faqs @return array<int, array{id:int,score:float}> */
    private function bm25(string $query, array $faqs): array
    {
        $queryTerms = array_unique(explode(' ', $this->normalizer->normalize($query)));
        $documents = [];
        foreach ($faqs as $faq) {
            $text = implode(' ', [$faq->question, $faq->answer, implode(' ', $faq->keywords ?? [])]);
            $documents[$faq->id] = array_values(array_filter(explode(' ', $this->normalizer->normalize($text))));
        }
        $count = max(1, count($documents));
        $averageLength = max(1, array_sum(array_map('count', $documents)) / $count);
        $ranked = [];

        foreach ($documents as $id => $terms) {
            $length = count($terms);
            $score = 0.0;
            foreach ($queryTerms as $term) {
                if ($term === '') {
                    continue;
                }
                $frequency = count(array_filter($terms, static fn (string $candidate): bool => $candidate === $term));
                if ($frequency === 0) {
                    continue;
                }
                $documentFrequency = 0;
                foreach ($documents as $otherTerms) {
                    if (in_array($term, $otherTerms, true)) {
                        $documentFrequency++;
                    }
                }
                $inverseFrequency = log(1 + ($count - $documentFrequency + 0.5) / ($documentFrequency + 0.5));
                $score += $inverseFrequency * ($frequency * 2.2) / ($frequency + 1.2 * (0.25 + 0.75 * $length / $averageLength));
            }
            if ($score > 0) {
                $ranked[] = ['id' => (int) $id, 'score' => $score];
            }
        }

        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return $ranked;
    }

    private function ensureCollection(int $dimension): void
    {
        $current = Http::acceptJson()->withHeaders($this->headers())->timeout($this->timeout())
            ->get($this->baseUrl().$this->collectionPath());
        if ($current->successful()) {
            return;
        }

        $created = $this->request('PUT', $this->collectionPath(), [
            'vectors' => ['dense' => ['size' => $dimension, 'distance' => 'Cosine']],
        ]);
        unset($created);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function request(string $method, string $path, array $payload): array
    {
        $response = Http::acceptJson()->withHeaders($this->headers())->timeout($this->timeout())
            ->send($method, $this->baseUrl().$path, ['json' => $payload]);
        if (! $response->successful()) {
            throw new \RuntimeException('Qdrant request failed with status '.$response->status().'.');
        }

        return $response->json() ?? [];
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.qdrant.url'), '/');
    }

    private function collectionPath(): string
    {
        return '/collections/'.rawurlencode((string) config('services.qdrant.collection'));
    }

    private function timeout(): int
    {
        return max(1, min(30, (int) config('services.qdrant.timeout', 8)));
    }

    private function headers(): array
    {
        $key = trim((string) config('services.qdrant.api_key'));

        return $key === '' ? [] : ['api-key' => $key];
    }
}
