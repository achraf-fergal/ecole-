<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Throwable;

class GeminiUsageRecorder
{
    /**
     * Only provider-reported token counts are stored. Missing metadata remains null.
     * Logging failures must not turn a successful assistant response into an error.
     *
     * @param  array{input_tokens?:int|null,output_tokens?:int|null,latency_ms?:int|null,status:string,error_category?:string|null,operation?:string}  $usage
     */
    public function record(string $model, array $usage, ?int $conversationId = null): void
    {
        try {
            DB::table('assistant_ai_usages')->insert([
                'provider' => 'gemini',
                'model' => mb_substr($model, 0, 120),
                'operation' => $usage['operation'] ?? 'generate',
                'conversation_id' => $conversationId,
                'input_tokens' => $usage['input_tokens'] ?? null,
                'output_tokens' => $usage['output_tokens'] ?? null,
                'latency_ms' => $usage['latency_ms'] ?? null,
                'status' => $usage['status'],
                'error_category' => $usage['error_category'] ?? null,
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
