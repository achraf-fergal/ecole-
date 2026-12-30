<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiEmbeddingProvider
{
    public function __construct(private GeminiQuotaManager $quota, private GeminiUsageRecorder $usage) {}

    /** @return array<int, float> */
    public function embed(string $text, string $taskType): array
    {
        $apiKey = (string) config('services.gemini.api_key');
        $model = (string) config('services.assistant_embeddings.model', 'gemini-embedding-2');
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'), '/');
        if ($apiKey === '') {
            throw new RuntimeException('Gemini embeddings are not configured.');
        }

        $input = match ($taskType) {
            'RETRIEVAL_QUERY' => 'task: search result | query: '.$text,
            'RETRIEVAL_DOCUMENT' => 'title: none | text: '.$text,
            default => throw new RuntimeException('Unsupported embedding task.'),
        };

        if (config('services.gemini.quota_enabled', true) && ! $this->quota->reserve($model, 0, 1)) {
            $this->usage->record($model, ['operation' => 'embed', 'status' => 'blocked', 'error_category' => 'internal_quota']);
            throw new RuntimeException('The assistant has reached its configured usage limit.');
        }

        $startedAt = microtime(true);
        $response = Http::acceptJson()->withHeaders(['x-goog-api-key' => $apiKey])
            ->connectTimeout(5)->timeout((int) config('services.gemini.timeout', 25))
            ->post("{$baseUrl}/v1beta/models/{$model}:embedContent", [
                'model' => 'models/'.$model,
                'content' => ['parts' => [['text' => $input]]],
                'outputDimensionality' => (int) config('services.qdrant.vector_size', 3072),
            ]);

        $values = $response->json('embedding.values');
        if (! $response->successful() || ! is_array($values) || $values === []) {
            $category = match ($response->status()) {
                401, 403 => 'invalid_credentials_or_access',
                404 => 'model_unavailable',
                408, 504 => 'timeout',
                429 => 'rate_limited',
                503 => 'provider_overloaded',
                default => 'provider_error',
            };
            $this->usage->record($model, [
                'operation' => 'embed', 'status' => 'error', 'error_category' => $category,
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);
            throw new RuntimeException('Gemini embedding request failed with status '.$response->status().'.');
        }

        foreach ($values as $value) {
            if (! is_numeric($value)) {
                throw new RuntimeException('Gemini returned an invalid embedding vector.');
            }
        }

        $this->usage->record($model, [
            'operation' => 'embed', 'status' => 'success',
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return array_map(static fn ($value): float => (float) $value, $values);
    }
}
