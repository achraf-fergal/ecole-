<?php

namespace App\Services\Assistant;

class GeminiRetryPolicy
{
    public function shouldRetry(int $status, string $body, int $attempt): bool
    {
        if ($status === 429) {
            $message = mb_strtolower($body);
            if (str_contains($message, 'per day') || str_contains($message, 'daily quota') || str_contains($message, 'requests/day')) {
                return false;
            }

            return $attempt < 2;
        }

        return $status === 503 && $attempt < 3;
    }

    public function delayMilliseconds(?string $retryAfter, int $attempt): int
    {
        if ($retryAfter !== null && is_numeric($retryAfter)) {
            return (int) max(100, min(5000, (float) $retryAfter * 1000));
        }

        $base = min(2000, 250 * (2 ** max(0, $attempt - 1)));

        return $base + random_int(0, 200);
    }
}
