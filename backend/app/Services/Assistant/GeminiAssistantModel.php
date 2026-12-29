<?php

namespace App\Services\Assistant;

use App\Contracts\AssistantModel;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiAssistantModel implements AssistantModel
{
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
}
