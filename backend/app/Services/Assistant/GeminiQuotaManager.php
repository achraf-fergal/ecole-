<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Cache;

/** Shared atomic project-level pacing and internal daily call budget. */
class GeminiQuotaManager
{
    public function reserve(string $model, int $inputTokens, int $requestCount = 2): bool
    {
        $rpmLimit = max(1, (int) config('services.gemini.rpm_safety_limit', 10));
        $tpmLimit = max(1, (int) config('services.gemini.tpm_safety_limit', 30000));
        $dailyLimit = max(1, (int) config('services.gemini.daily_internal_budget', 500));
        $timezone = (string) config('services.gemini.quota_timezone', 'America/Los_Angeles');
        $now = now($timezone);
        $modelKey = hash('sha256', $model);
        $minute = $now->format('YmdHi');
        $day = $now->toDateString();
        $prefix = 'assistant:gemini:'.$modelKey.':';
        $dailyKey = 'assistant:gemini:daily:'.$day;
        $cache = Cache::store(config('services.gemini.quota_cache_store') ?: config('cache.default'));
        $lock = $cache->lock('assistant:gemini:quota:lock', 5);

        return $lock->block(3, function () use ($cache, $prefix, $minute, $dailyKey, $rpmLimit, $tpmLimit, $dailyLimit, $inputTokens, $requestCount, $now): bool {
            $minuteRequestsKey = $prefix.'rpm:'.$minute;
            $minuteTokensKey = $prefix.'tpm:'.$minute;
            $requests = (int) $cache->get($minuteRequestsKey, 0);
            $tokens = (int) $cache->get($minuteTokensKey, 0);
            $daily = (int) $cache->get($dailyKey, 0);

            if ($requests + $requestCount > $rpmLimit || $tokens + $inputTokens > $tpmLimit || $daily + 1 > $dailyLimit) {
                return false;
            }

            $minuteTtl = max(1, $now->diffInSeconds($now->copy()->startOfMinute()->addMinute()));
            $dayTtl = max(1, $now->diffInSeconds($now->copy()->endOfDay()->addSecond()));
            $cache->put($minuteRequestsKey, $requests + $requestCount, $minuteTtl);
            $cache->put($minuteTokensKey, $tokens + $inputTokens, $minuteTtl);
            $cache->put($dailyKey, $daily + 1, $dayTtl);

            return true;
        });
    }
}
