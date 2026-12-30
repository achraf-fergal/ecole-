<?php

namespace Tests\Feature\Api;

use App\Models\AssistantUsageEvent;
use App\Models\Center;
use App\Services\Assistant\AssistantQuotaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The quota manager is the hard budget between this platform and the
 * provider's per-project free-tier limits. These tests pin: limits
 * block acquisition (recording nothing), minute and day windows are
 * independent, the daily window resets at midnight Pacific, and
 * per-center caps isolate one noisy center from the others.
 */
class AssistantQuotaManagerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.assistant.quota.agent_calls_per_minute', 100);
        config()->set('services.assistant.quota.agent_calls_per_day', 5);
        config()->set('services.assistant.quota.agent_calls_per_center_per_day', 0);
        config()->set('services.assistant.quota.embeddings_per_minute', 3);
        config()->set('services.assistant.quota.embeddings_per_day', 1000);
    }

    public function test_try_acquire_records_usage_until_the_day_limit_blocks_it(): void
    {
        $manager = $this->manager();

        for ($i = 1; $i <= 5; $i++) {
            self::assertTrue(
                $manager->tryAcquire(AssistantQuotaManager::KIND_AGENT_CALL, 'gemini-3.5-flash-lite'),
                "acquisition {$i} should succeed"
            );
        }

        self::assertFalse($manager->tryAcquire(AssistantQuotaManager::KIND_AGENT_CALL, 'gemini-3.5-flash-lite'));
        self::assertSame(0, $manager->remaining(AssistantQuotaManager::KIND_AGENT_CALL)['day']);
        // The blocked acquisition must not have recorded a row.
        self::assertSame(5, AssistantUsageEvent::query()->where('kind', 'agent_call')->count());
    }

    public function test_minute_limit_blocks_independently_of_the_day_limit(): void
    {
        config()->set('services.assistant.quota.embeddings_per_minute', 2);

        $manager = $this->manager();

        self::assertTrue($manager->tryAcquire(AssistantQuotaManager::KIND_EMBEDDING, null, null, 1));
        self::assertTrue($manager->tryAcquire(AssistantQuotaManager::KIND_EMBEDDING, null, null, 1));
        self::assertFalse($manager->tryAcquire(AssistantQuotaManager::KIND_EMBEDDING, null, null, 1));

        $remaining = $manager->remaining(AssistantQuotaManager::KIND_EMBEDDING);
        self::assertSame(0, $remaining['minute']);
        self::assertSame(998, $remaining['day']);
    }

    public function test_usage_from_the_previous_quota_day_does_not_count_today(): void
    {
        $manager = $this->manager();

        $this->backdate(new AssistantUsageEvent([
            'kind' => AssistantQuotaManager::KIND_AGENT_CALL,
            'model' => 'gemini-3.5-flash-lite',
            'units' => 5,
        ]), $manager->dayWindowStart()->subDay()->addMinutes(30));

        self::assertSame(5, $manager->remaining(AssistantQuotaManager::KIND_AGENT_CALL)['day']);
        self::assertTrue($manager->tryAcquire(AssistantQuotaManager::KIND_AGENT_CALL, 'gemini-3.5-flash-lite'));
    }

    public function test_units_are_charged_against_the_bucket(): void
    {
        $manager = $this->manager();

        self::assertTrue($manager->tryAcquire(AssistantQuotaManager::KIND_EMBEDDING, null, null, 3));
        self::assertSame(997, $manager->remaining(AssistantQuotaManager::KIND_EMBEDDING)['day']);

        // Asking for more than the remaining minute budget fails whole.
        self::assertFalse($manager->tryAcquire(AssistantQuotaManager::KIND_EMBEDDING, null, null, 1));
    }

    public function test_per_center_cap_isolates_centers(): void
    {
        config()->set('services.assistant.quota.agent_calls_per_center_per_day', 1);

        $manager = $this->manager();
        $centerA = Center::factory()->create();
        $centerB = Center::factory()->create();

        self::assertTrue($manager->tryAcquire(AssistantQuotaManager::KIND_AGENT_CALL, 'gemini-3.5-flash-lite', $centerA->id));
        self::assertFalse($manager->tryAcquire(AssistantQuotaManager::KIND_AGENT_CALL, 'gemini-3.5-flash-lite', $centerA->id));
        self::assertTrue($manager->tryAcquire(AssistantQuotaManager::KIND_AGENT_CALL, 'gemini-3.5-flash-lite', $centerB->id));

        // Global bucket still has room (2 of 5 used).
        self::assertSame(3, $manager->remaining(AssistantQuotaManager::KIND_AGENT_CALL)['day']);
        self::assertSame(0, $manager->remaining(AssistantQuotaManager::KIND_AGENT_CALL, $centerA->id)['center_day']);
    }

    public function test_unknown_kind_is_a_programming_error(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->manager()->tryAcquire('telepathy');
    }

    private function manager(): AssistantQuotaManager
    {
        return $this->app->make(AssistantQuotaManager::class);
    }

    private function backdate(AssistantUsageEvent $event, \Carbon\Carbon $createdAt): void
    {
        $event->forceFill(['created_at' => $createdAt])->save();
    }
}
