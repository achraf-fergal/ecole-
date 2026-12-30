<?php

namespace Tests\Unit;

use App\Services\Assistant\GeminiRetryPolicy;
use PHPUnit\Framework\TestCase;

class GeminiRetryPolicyTest extends TestCase
{
    public function test_it_retries_transient_overload_but_does_not_repeat_daily_quota_failures(): void
    {
        $policy = new GeminiRetryPolicy;

        self::assertTrue($policy->shouldRetry(503, 'Service unavailable', 1));
        self::assertTrue($policy->shouldRetry(429, 'Rate limit exceeded; retry shortly', 1));
        self::assertFalse($policy->shouldRetry(429, 'Requests per day quota exceeded', 1));
        self::assertFalse($policy->shouldRetry(503, 'Service unavailable', 3));
        self::assertSame(5000, $policy->delayMilliseconds('90', 1));
        self::assertGreaterThanOrEqual(100, $policy->delayMilliseconds(null, 1));
    }
}
