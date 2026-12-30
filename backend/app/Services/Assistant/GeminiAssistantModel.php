<?php

namespace App\Services\Assistant;

use App\Contracts\AgenticAssistantModel;
use App\Models\Center;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GeminiAssistantModel implements AgenticAssistantModel
{
    public function __construct(
        private GeminiQuotaManager $quota,
        private GeminiUsageRecorder $usage,
        private GeminiRetryPolicy $retryPolicy,
        private AssistantToolUsageRecorder $toolUsage,
    ) {}

    public function generate(string $prompt): array
    {
        $apiKey = (string) config('services.gemini.api_key');
        $model = (string) config('services.gemini.model', 'gemini-3.5-flash-lite');
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'), '/');

        if ($apiKey === '') {
            throw new RuntimeException('The assistant model is not configured.');
        }

        $response = Http::acceptJson()
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->connectTimeout(5)
            ->timeout(25)
            ->post("{$baseUrl}/v1beta/models/{$model}:generateContent", [
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [['text' => $prompt]],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => 0.2,
                    'maxOutputTokens' => 500,
                    'responseMimeType' => 'application/json',
                    'responseSchema' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'answer' => ['type' => 'STRING'],
                            'answered' => ['type' => 'BOOLEAN'],
                        ],
                        'required' => ['answer', 'answered'],
                    ],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('The assistant model request failed with status '.$response->status().'.');
        }

        $text = $response->json('candidates.0.content.parts.0.text');

        if (! is_string($text) || trim($text) === '') {
            throw new RuntimeException('The assistant model returned an empty response.');
        }

        $decoded = json_decode($text, true);

        if (
            ! is_array($decoded)
            || ! is_string($decoded['answer'] ?? null)
            || ! is_bool($decoded['answered'] ?? null)
        ) {
            throw new RuntimeException('The assistant model returned an invalid structured response.');
        }

        return [
            'answer' => trim($decoded['answer']),
            'answered' => $decoded['answered'],
        ];
    }

    public function generateWithTools(string $prompt, Center $center, array $tools, callable $executeTool, ?int $conversationId = null): array
    {
        $apiKey = (string) config('services.gemini.api_key');
        $model = (string) config('services.gemini.model', 'gemini-3.5-flash-lite');
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com'), '/');
        $maxRounds = max(1, min(8, (int) config('services.gemini.max_tool_rounds', 4)));
        $maxCalls = max(1, min(16, (int) config('services.gemini.max_tool_calls', 8)));
        $timeout = max(5, min(60, (int) config('services.gemini.timeout', 25)));
        $deadline = microtime(true) + max(5, min(180, (int) config('services.gemini.max_execution_seconds', 45)));
        $declarations = [];

        if ($apiKey === '') {
            throw new RuntimeException('The assistant model is not configured.');
        }

        foreach ($tools as $name => $tool) {
            $declarations[] = [
                'name' => $name,
                'description' => $tool['description'],
                'parameters' => $tool['parameters'],
            ];
        }

        $contents = [['role' => 'user', 'parts' => [['text' => $prompt]]]];
        $sources = [];
        $seenCalls = [];
        $callsMade = 0;
        $handoffRequired = false;

        for ($round = 0; $round < $maxRounds; $round++) {
            $remainingSeconds = (int) floor($deadline - microtime(true));
            if ($remainingSeconds < 1) {
                return ['answer' => '', 'answered' => false, 'sources' => array_values($sources), 'handoff_required' => $handoffRequired];
            }
            $requestTimeout = max(1, min($timeout, $remainingSeconds));

            $inputTokens = null;
            if (config('services.gemini.quota_enabled', true)) {
                $inputTokens = $this->countTokens($apiKey, $baseUrl, $model, $contents, [['functionDeclarations' => $declarations]], $requestTimeout);
                if ($inputTokens > max(256, (int) config('services.gemini.max_input_tokens', 12000))) {
                    $this->usage->record($model, [
                        'operation' => 'generate_with_tools', 'input_tokens' => $inputTokens,
                        'status' => 'blocked', 'error_category' => 'input_budget_exceeded',
                    ], $conversationId);
                    throw new RuntimeException('The assistant request exceeded its configured input budget.');
                }
                if (! $this->quota->reserve($model, $inputTokens, 2)) {
                    $this->usage->record($model, [
                        'operation' => 'generate_with_tools', 'input_tokens' => $inputTokens,
                        'status' => 'blocked', 'error_category' => 'internal_quota',
                    ], $conversationId);
                    throw new RuntimeException('The assistant has reached its configured usage limit.');
                }
            }

            $remainingSeconds = (int) floor($deadline - microtime(true));
            if ($remainingSeconds < 1) {
                return ['answer' => '', 'answered' => false, 'sources' => array_values($sources), 'handoff_required' => $handoffRequired];
            }
            $requestTimeout = max(1, min($timeout, $remainingSeconds));

            $startedAt = microtime(true);
            $response = $this->generateContentWithRetry(
                "{$baseUrl}/v1beta/models/{$model}:generateContent",
                $apiKey,
                $model,
                $requestTimeout,
                $deadline,
                [
                    'contents' => $contents,
                    'tools' => [['functionDeclarations' => $declarations]],
                    'toolConfig' => ['functionCallingConfig' => ['mode' => 'AUTO']],
                    'generationConfig' => [
                        'temperature' => 0.2,
                        'maxOutputTokens' => max(64, min(4096, (int) config('services.gemini.max_output_tokens', 700))),
                    ],
                ]
            );

            if (! $response->successful()) {
                $this->usage->record($model, [
                    'operation' => 'generate_with_tools',
                    'status' => 'error',
                    'error_category' => $this->classifyHttpError($response->status()),
                    'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ], $conversationId);
                throw new RuntimeException('The assistant model request failed with status '.$response->status().'.');
            }

            $this->usage->record($model, [
                'operation' => 'generate_with_tools',
                'input_tokens' => $this->nullableInt($response->json('usageMetadata.promptTokenCount')) ?? $inputTokens,
                'output_tokens' => $this->nullableInt($response->json('usageMetadata.candidatesTokenCount')),
                'status' => 'success',
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ], $conversationId);

            $candidate = $response->json('candidates.0.content');
            $parts = is_array($candidate['parts'] ?? null) ? $candidate['parts'] : [];
            $functionCalls = array_values(array_filter($parts, static fn ($part): bool => is_array($part) && is_array($part['functionCall'] ?? null)));
            $answer = trim(implode("\n", array_filter(array_map(
                static fn ($part): ?string => is_string($part['text'] ?? null) ? trim($part['text']) : null,
                $parts
            ))));

            if ($functionCalls === []) {
                return [
                    'answer' => $answer,
                    'answered' => $answer !== '',
                    'sources' => array_values($sources),
                    'handoff_required' => $handoffRequired,
                ];
            }

            $contents[] = $candidate;
            $functionResponses = [];

            foreach ($functionCalls as $part) {
                $call = $part['functionCall'];
                $name = is_string($call['name'] ?? null) ? $call['name'] : '';
                $arguments = is_array($call['args'] ?? null) ? $call['args'] : [];
                $signature = $name.':'.hash('sha256', json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
                $callsMade++;

                if ($callsMade > $maxCalls || isset($seenCalls[$signature])) {
                    $result = ['ok' => false, 'error' => 'Tool execution limit reached.'];
                } else {
                    $seenCalls[$signature] = true;
                    $toolStartedAt = microtime(true);
                    try {
                        $result = $executeTool($name, $arguments);
                        $handoffRequired = $handoffRequired || ($name === 'request_human_handoff' && ($result['handoff_required'] ?? false) === true);
                        foreach ($result['sources'] ?? [] as $source) {
                            if (is_array($source)) {
                                $sources[json_encode($source) ?: uniqid('src', true)] = $source;
                            }
                        }
                    } catch (\Throwable $exception) {
                        Log::warning('Assistant domain tool failed.', ['tool' => $name, 'exception' => $exception::class]);
                        $result = ['ok' => false, 'error' => 'Tool temporarily unavailable.'];
                    }
                    $toolLatencyMs = (int) round((microtime(true) - $toolStartedAt) * 1000);
                    $toolSucceeded = ($result['ok'] ?? false) === true;
                    $this->toolUsage->record((int) $center->id, $conversationId, $name, $toolSucceeded, $toolLatencyMs);
                    Log::info('Assistant domain tool completed.', [
                        'tool' => $name,
                        'center_id' => $center->id,
                        'ok' => $toolSucceeded,
                        'latency_ms' => $toolLatencyMs,
                    ]);
                }

                $functionResponses[] = ['functionResponse' => ['name' => $name, 'response' => $result]];
            }

            $contents[] = ['role' => 'user', 'parts' => $functionResponses];
        }

        return [
            'answer' => '',
            'answered' => false,
            'sources' => array_values($sources),
            'handoff_required' => $handoffRequired,
        ];
    }

    /** @param array<int, array<string, mixed>> $contents @param array<int, array<string, mixed>> $tools */
    private function countTokens(string $apiKey, string $baseUrl, string $model, array $contents, array $tools, int $timeout): int
    {
        $response = Http::acceptJson()
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->connectTimeout(5)
            ->timeout($timeout)
            ->post("{$baseUrl}/v1beta/models/{$model}:countTokens", [
                'contents' => $contents,
                'tools' => $tools,
            ]);

        $tokens = $response->json('totalTokens');
        if (! $response->successful() || ! is_int($tokens) || $tokens < 0) {
            throw new RuntimeException('The assistant could not verify request token usage.');
        }

        return $tokens;
    }

    private function classifyHttpError(int $status): string
    {
        return match ($status) {
            401, 403 => 'invalid_credentials_or_access',
            404 => 'model_unavailable',
            408, 504 => 'timeout',
            429 => 'rate_limited',
            503 => 'provider_overloaded',
            default => 'provider_error',
        };
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    /** @param array<string, mixed> $payload */
    private function generateContentWithRetry(string $url, string $apiKey, string $model, int $timeout, float $deadline, array $payload): Response
    {
        $response = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $remaining = (int) floor($deadline - microtime(true));
            if ($remaining < 1) {
                break;
            }
            $attemptTimeout = max(1, min($timeout, $remaining));
            $response = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->connectTimeout(min(5, $attemptTimeout))
                ->timeout($attemptTimeout)
                ->post($url, $payload);

            if ($response->successful() || ! $this->retryPolicy->shouldRetry($response->status(), $response->body(), $attempt)) {
                return $response;
            }

            if (config('services.gemini.quota_enabled', true) && ! $this->quota->reserve($model, 0, 1)) {
                return $response;
            }

            $delay = $this->retryPolicy->delayMilliseconds($response->header('Retry-After'), $attempt);
            if ($delay >= (int) (($deadline - microtime(true)) * 1000)) {
                break;
            }
            usleep($delay * 1000);
        }

        return $response;
    }
}
