<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Throwable;

class AssistantToolUsageRecorder
{
    public function record(int $centerId, ?int $conversationId, string $tool, bool $succeeded, int $latencyMs): void
    {
        try {
            DB::table('assistant_tool_usages')->insert([
                'center_id' => $centerId,
                'conversation_id' => $conversationId,
                'tool' => mb_substr($tool, 0, 64),
                'succeeded' => $succeeded,
                'latency_ms' => max(0, $latencyMs),
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
