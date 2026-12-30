<?php

namespace Tests\Unit;

use App\Services\Assistant\GeminiQuotaManager;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class GeminiQuotaManagerTest extends TestCase
{
    public function test_it_applies_shared_per_model_minute_and_daily_budgets(): void
    {
        config()->set('cache.default', 'array');
        config()->set('services.gemini.quota_cache_store', 'array');
        config()->set('services.gemini.rpm_safety_limit', 3);
        config()->set('services.gemini.tpm_safety_limit', 100);
        config()->set('services.gemini.daily_internal_budget', 1);
        Cache::store('array')->flush();

        $quota = app(GeminiQuotaManager::class);

        $this->assertTrue($quota->reserve('test-model', 60, 2));
        $this->assertFalse($quota->reserve('test-model', 10, 1));
        $this->assertFalse($quota->reserve('different-model', 60, 2));
    }

    public function test_it_rejects_requests_over_the_token_per_minute_safety_limit(): void
    {
        config()->set('cache.default', 'array');
        config()->set('services.gemini.quota_cache_store', 'array');
        config()->set('services.gemini.rpm_safety_limit', 10);
        config()->set('services.gemini.tpm_safety_limit', 100);
        config()->set('services.gemini.daily_internal_budget', 10);
        Cache::store('array')->flush();

        $quota = app(GeminiQuotaManager::class);

        $this->assertTrue($quota->reserve('test-model', 70, 2));
        $this->assertFalse($quota->reserve('test-model', 40, 2));
    }
}
